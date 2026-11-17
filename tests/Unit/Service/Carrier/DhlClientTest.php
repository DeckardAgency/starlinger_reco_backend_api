<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Carrier;

use App\Enum\TrackingStatus;
use App\Service\Carrier\CarrierException;
use App\Service\Carrier\DhlClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class DhlClientTest extends TestCase
{
    public function testRequestCarriesTheKeyTheTrackingNumberAndTimeouts(): void
    {
        $seen = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $seen = ['method' => $method, 'url' => $url, 'options' => $options];

            return new MockResponse('{"shipments":[]}', ['response_headers' => ['content-type' => 'application/json']]);
        });

        // The trailing slash of the base URL must not double up.
        $client = new DhlClient($http, new NullLogger(), 'secret-key', 'https://dhl.example.test/');
        self::assertSame([], $client->fetchTrackingEvents('00 34/04&x=1'));

        self::assertSame('GET', $seen['method']);
        self::assertSame('https://dhl.example.test/track/shipments?trackingNumber=00%2034/04%26x%3D1', $seen['url']);
        self::assertContains('DHL-API-Key: secret-key', $seen['options']['headers']);
        self::assertContains('Accept: application/json', $seen['options']['headers']);
        self::assertSame(8.0, (float) $seen['options']['timeout']);
        self::assertSame(12.0, (float) $seen['options']['max_duration']);
    }

    public function testEventsAreMappedAndReturnedOldestFirst(): void
    {
        $client = $this->client(new MockResponse(json_encode([
            'shipments' => [[
                'id' => '0034',
                'events' => [
                    [
                        'timestamp' => '2026-03-03T14:30:00+00:00',
                        'statusCode' => 'delivered',
                        'description' => 'Delivered to recipient',
                        'location' => ['address' => ['addressLocality' => 'Vienna']],
                    ],
                    [
                        'timestamp' => '2026-03-02T08:00:00+00:00',
                        'statusCode' => 'transit',
                        'status' => 'On the road',
                    ],
                    [
                        'timestamp' => '2026-03-01T06:15:00+00:00',
                        'status' => 'pre-transit',
                    ],
                ],
            ]],
        ], JSON_THROW_ON_ERROR)));

        $events = $client->fetchTrackingEvents('0034');

        self::assertCount(3, $events);
        self::assertSame(
            [TrackingStatus::CREATED, TrackingStatus::IN_TRANSIT, TrackingStatus::DELIVERED],
            array_column($events, 'status')
        );
        self::assertSame('2026-03-01T06:15:00+00:00', $events[0]->occurredAt->format(DATE_ATOM));
        self::assertSame('pre-transit', $events[0]->description, 'status text is the fallback description');
        self::assertNull($events[0]->location);
        self::assertSame('On the road', $events[1]->description);
        self::assertSame('Delivered to recipient', $events[2]->description);
        self::assertSame('Vienna', $events[2]->location);
        self::assertSame('2026-03-03T14:30:00+00:00', $events[2]->occurredAt->format(DATE_ATOM));
    }

    public function testEventWithoutTimestampOrStatusStillMaps(): void
    {
        $before = new \DateTimeImmutable('-2 seconds');
        $events = $this->client(new MockResponse('{"shipments":[{"events":[{}]}]}'))->fetchTrackingEvents('0034');

        self::assertCount(1, $events);
        self::assertSame(TrackingStatus::IN_TRANSIT, $events[0]->status, 'unknown status defaults to in transit');
        self::assertNull($events[0]->description);
        self::assertGreaterThanOrEqual($before, $events[0]->occurredAt, 'missing timestamp means now');
    }

    public function testMissingApiKeySkipsTheRequest(): void
    {
        $http = new MockHttpClient(static function (): MockResponse {
            self::fail('no request may be sent without an API key');
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');

        self::assertSame([], (new DhlClient($http, $logger, '', 'https://dhl.example.test'))->fetchTrackingEvents('0034'));
        self::assertSame(0, $http->getRequestsCount());
    }

    /** @return iterable<string, array{int, string}> */
    public static function errorResponses(): iterable
    {
        yield 'not found' => [404, '{"title":"No result found","status":404}'];
        yield 'unauthorized' => [401, '{"title":"Unauthorized","status":401}'];
        yield 'rate limited' => [429, '{"title":"Too many requests","status":429}'];
        yield 'server error' => [500, '{"title":"Internal error","status":500}'];
        yield 'bad gateway' => [503, '{"detail":"upstream"}'];
    }

    #[DataProvider('errorResponses')]
    public function testErrorResponsesYieldNoEvents(int $status, string $body): void
    {
        $client = $this->client(new MockResponse($body, ['http_code' => $status]));

        self::assertSame([], $client->fetchTrackingEvents('0034'));
    }

    public function testEmptyShipmentListAndShipmentWithoutEventsYieldNoEvents(): void
    {
        self::assertSame([], $this->client(new MockResponse('{"shipments":[]}'))->fetchTrackingEvents('0034'));
        self::assertSame([], $this->client(new MockResponse('{}'))->fetchTrackingEvents('0034'));
        self::assertSame([], $this->client(new MockResponse('{"shipments":[{"id":"0034"}]}'))->fetchTrackingEvents('0034'));
    }

    public function testTransportFailureIsLoggedAndYieldsNoEvents(): void
    {
        $http = new MockHttpClient(static function (): MockResponse {
            throw new TransportException('Connection refused');
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')
            ->with('DHL tracking request failed', self::callback(
                static fn (array $context): bool => $context['tracking_number'] === '0034'
                    && str_contains($context['error'], 'Connection refused')
            ));

        self::assertSame([], (new DhlClient($http, $logger, 'key', 'https://dhl.example.test'))->fetchTrackingEvents('0034'));
    }

    public function testTimeoutYieldsNoEvents(): void
    {
        // A body made of an empty chunk makes the mock client report an idle timeout.
        $client = $this->client(new MockResponse(['']));

        self::assertSame([], $client->fetchTrackingEvents('0034'));
    }

    /** @return iterable<string, array{int, string}> */
    public static function malformedBodies(): iterable
    {
        yield 'html error page from a proxy' => [502, '<html><body>Bad Gateway</body></html>'];
        yield 'truncated json' => [200, '{"shipments":[{"events":['];
        yield 'empty body' => [200, ''];
    }

    #[DataProvider('malformedBodies')]
    public function testMalformedBodyYieldsNoEvents(int $status, string $body): void
    {
        $client = $this->client(new MockResponse($body, ['http_code' => $status]));

        self::assertSame([], $client->fetchTrackingEvents('0034'));
    }

    #[DataProvider('malformedBodies')]
    public function testMalformedBodyIsACarrierFailureForTheStrictCaller(int $status, string $body): void
    {
        $client = $this->client(new MockResponse($body, ['http_code' => $status]));

        $this->expectException(CarrierException::class);
        $client->fetchTrackingEventsOrFail('0034');
    }

    public function testUnparsableTimestampDoesNotBreakTheRefresh(): void
    {
        $client = $this->client(new MockResponse(
            '{"shipments":[{"events":[{"timestamp":"not a date","statusCode":"transit"},{"timestamp":"2026-03-03T14:30:00+00:00","statusCode":"delivered"}]}]}'
        ));

        $events = $client->fetchTrackingEvents('0034');

        // The unreadable event is skipped, the readable one is kept.
        self::assertCount(1, $events);
        self::assertSame(TrackingStatus::DELIVERED, $events[0]->status);
    }

    public function testEventTimesAreNormalisedToUtc(): void
    {
        $client = $this->client(new MockResponse(
            '{"shipments":[{"events":[{"timestamp":"2026-03-02T09:00:00+01:00","statusCode":"transit"}]}]}'
        ));

        $events = $client->fetchTrackingEvents('0034');

        self::assertSame('2026-03-02 08:00:00 UTC', $events[0]->occurredAt->format('Y-m-d H:i:s T'));
    }

    private function client(MockResponse $response): DhlClient
    {
        return new DhlClient(new MockHttpClient($response), new NullLogger(), 'key', 'https://dhl.example.test');
    }
}
