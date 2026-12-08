<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventSubscriber;

use App\EventSubscriber\CsrfOriginSubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

final class CsrfOriginSubscriberTest extends TestCase
{
    private const REGEX = '^https?://(localhost|127\.0\.0\.1)(:[0-9]+)?$';

    public function testListensOnKernelRequestAfterTheFirewall(): void
    {
        self::assertSame(
            [KernelEvents::REQUEST => ['onKernelRequest', 9]],
            CsrfOriginSubscriber::getSubscribedEvents()
        );
    }

    /** @return iterable<string, array{string, bool, ?string}> */
    public static function passing(): iterable
    {
        // method, has BEARER cookie, Origin
        foreach (['GET', 'HEAD', 'OPTIONS'] as $safe) {
            yield "$safe from a foreign origin" => [$safe, true, 'https://evil.example'];
        }
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $unsafe) {
            yield "$unsafe without the auth cookie" => [$unsafe, false, 'https://evil.example'];
            yield "$unsafe without an Origin header" => [$unsafe, true, null];
            yield "$unsafe with an empty Origin header" => [$unsafe, true, ''];
            yield "$unsafe from localhost" => [$unsafe, true, 'http://localhost'];
            yield "$unsafe from localhost with a port" => [$unsafe, true, 'http://localhost:4200'];
            yield "$unsafe from the loopback address over https" => [$unsafe, true, 'https://127.0.0.1:8443'];
            yield "$unsafe with an upper case origin" => [$unsafe, true, 'HTTP://LOCALHOST:4200'];
        }
    }

    #[DataProvider('passing')]
    public function testRequestPasses(string $method, bool $cookie, ?string $origin): void
    {
        (new CsrfOriginSubscriber(self::REGEX))->onKernelRequest($this->event($method, $cookie, $origin));

        $this->expectNotToPerformAssertions();
    }

    /** @return iterable<string, array{string, string}> */
    public static function rejected(): iterable
    {
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $unsafe) {
            yield "$unsafe from a foreign origin" => [$unsafe, 'https://evil.example'];
            yield "$unsafe from a look-alike host" => [$unsafe, 'http://localhost.evil.example'];
            yield "$unsafe from a host that only contains the allowed one" => [$unsafe, 'http://evil.example/?http://localhost'];
            yield "$unsafe from the null origin" => [$unsafe, 'null'];
        }
    }

    #[DataProvider('rejected')]
    public function testCookieAuthenticatedWriteFromAForeignOriginIsRejected(string $method, string $origin): void
    {
        $this->expectException(AccessDeniedHttpException::class);
        $this->expectExceptionMessage('Cross-origin state-changing request rejected.');

        (new CsrfOriginSubscriber(self::REGEX))->onKernelRequest($this->event($method, true, $origin));
    }

    public function testWithoutAnOriginACrossSiteFetchMetadataIsRejectedAndSameSiteIsNot(): void
    {
        foreach (['same-origin', 'same-site', 'none'] as $site) {
            $request = $this->event('POST', true, null)->getRequest();
            $request->headers->set('Sec-Fetch-Site', $site);
            (new CsrfOriginSubscriber(self::REGEX))->onKernelRequest(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));
        }

        $request = $this->event('POST', true, null)->getRequest();
        $request->headers->set('Sec-Fetch-Site', 'cross-site');
        $this->expectException(AccessDeniedHttpException::class);
        (new CsrfOriginSubscriber(self::REGEX))->onKernelRequest(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));
    }

    public function testEmptyAllowListRejectsEveryOrigin(): void
    {
        $this->expectException(AccessDeniedHttpException::class);

        (new CsrfOriginSubscriber(''))->onKernelRequest($this->event('POST', true, 'http://localhost'));
    }

    public function testSubRequestsAreNotChecked(): void
    {
        $event = $this->event('POST', true, 'https://evil.example', HttpKernelInterface::SUB_REQUEST);

        (new CsrfOriginSubscriber(self::REGEX))->onKernelRequest($event);

        $this->expectNotToPerformAssertions();
    }

    private function event(string $method, bool $cookie, ?string $origin, int $type = HttpKernelInterface::MAIN_REQUEST): RequestEvent
    {
        $request = Request::create('/api/v1/orders', $method, [], $cookie ? ['BEARER' => 'a.b.c'] : []);
        if ($origin !== null) {
            $request->headers->set('Origin', $origin);
        }

        return new RequestEvent($this->createStub(HttpKernelInterface::class), $request, $type);
    }
}
