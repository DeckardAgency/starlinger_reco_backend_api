<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Order;
use App\Service\Carrier\DhlClient;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The manual tracking refresh against a carrier that answers, answers with
 * garbage, or repeats itself.
 */
final class OrderTrackingRefreshApiTest extends IsolationTestCase
{
    protected static function prefix(): string
    {
        return 'trk';
    }

    public function testCarrierGarbageIsABadGatewayNotAServerError(): void
    {
        $order = $this->trackedOrder();
        $this->carrierAnswers(new MockResponse('<html><body>Bad Gateway</body></html>', ['http_code' => 502]));

        $response = $this->request('POST', '/api/v1/orders/' . $order->getId() . '/tracking/refresh', $this->admin);

        self::assertSame(502, $response['status'], $response['raw']);
        self::assertSame(['error' => 'The carrier did not return tracking data. Please try again later.'], $response['body']);
        self::assertSame(0, (int) $this->dbValue('SELECT COUNT(*) FROM tracking_event WHERE order_ref_id = :id', ['id' => $order->getId()]));
    }

    public function testEventsAreStoredOnceHoweverOftenTheCarrierRepeatsThem(): void
    {
        $order = $this->trackedOrder();
        $body = '{"shipments":[{"events":[{"timestamp":"2026-03-02T09:00:00+01:00","statusCode":"transit","description":"On the road"}]}]}';
        $this->carrierAnswers(new MockResponse($body), new MockResponse($body));
        $url = '/api/v1/orders/' . $order->getId() . '/tracking/refresh';

        $first = $this->request('POST', $url, $this->admin);
        self::assertSame(200, $first['status'], $first['raw']);
        self::assertSame(1, $first['body']['created']);
        self::assertSame(Order::STATUS_SHIPPED, $first['body']['orderStatus']);

        $second = $this->request('POST', $url, $this->admin);
        self::assertSame(200, $second['status'], $second['raw']);
        self::assertSame(0, $second['body']['created']);
        self::assertCount(1, $second['body']['events']);
        self::assertSame(
            '2026-03-02 08:00:00',
            $this->dbValue('SELECT occurred_at FROM tracking_event WHERE order_ref_id = :id', ['id' => $order->getId()]),
            'stored in UTC'
        );
    }

    private function trackedOrder(): Order
    {
        $order = $this->makeOrder($this->userA)
            ->setStatus(Order::STATUS_SHIPPED)
            ->setTrackingCarrier('dhl')
            ->setTrackingNumber('TRK' . $this->key);
        $this->em->flush();

        return $order;
    }

    private function carrierAnswers(MockResponse ...$responses): void
    {
        self::getContainer()->set(
            DhlClient::class,
            new DhlClient(new MockHttpClient($responses), new NullLogger(), 'key', 'https://dhl.example.test')
        );
    }
}
