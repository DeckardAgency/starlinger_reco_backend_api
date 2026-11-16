<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventSubscriber;

use App\EventSubscriber\SecurityHeadersSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

final class SecurityHeadersSubscriberTest extends TestCase
{
    public function testItListensOnTheResponseEvent(): void
    {
        self::assertSame([KernelEvents::RESPONSE => 'onResponse'], SecurityHeadersSubscriber::getSubscribedEvents());
    }

    public function testBaselineHeadersAreSetOnPlainHttpWithoutHsts(): void
    {
        $response = $this->handle(Request::create('http://shop.example.test/api/me'), HttpKernelInterface::MAIN_REQUEST);

        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertSame('DENY', $response->headers->get('X-Frame-Options'));
        self::assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        self::assertFalse($response->headers->has('Strict-Transport-Security'));
        self::assertFalse($response->headers->has('Content-Security-Policy'));
    }

    public function testHstsIsAddedOverHttps(): void
    {
        $response = $this->handle(Request::create('https://shop.example.test/api/me'), HttpKernelInterface::MAIN_REQUEST);

        self::assertSame('max-age=31536000', $response->headers->get('Strict-Transport-Security'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function testExistingValuesAreOverwritten(): void
    {
        $response = new Response();
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');

        $this->handle(Request::create('http://shop.example.test/'), HttpKernelInterface::MAIN_REQUEST, $response);

        self::assertSame('DENY', $response->headers->get('X-Frame-Options'));
    }

    public function testSubRequestsAreLeftAlone(): void
    {
        $response = $this->handle(Request::create('https://shop.example.test/api/me'), HttpKernelInterface::SUB_REQUEST);

        self::assertFalse($response->headers->has('X-Content-Type-Options'));
        self::assertFalse($response->headers->has('X-Frame-Options'));
        self::assertFalse($response->headers->has('Strict-Transport-Security'));
    }

    private function handle(Request $request, int $type, ?Response $response = null): Response
    {
        $response ??= new Response();
        $event = new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, $type, $response);

        (new SecurityHeadersSubscriber())->onResponse($event);

        return $response;
    }
}
