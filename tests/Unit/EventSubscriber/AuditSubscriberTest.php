<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventSubscriber;

use App\EventSubscriber\AuditSubscriber;
use App\Service\AuditLogger;
use Gesdinet\JWTRefreshTokenBundle\Event\RefreshAuthenticationFailureEvent;
use Gesdinet\JWTRefreshTokenBundle\Event\RefreshTokenNotFoundEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;

final class AuditSubscriberTest extends TestCase
{
    /** @var list<array{string, array<string, mixed>, string}> */
    private array $audited = [];
    private AuditSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->audited = [];
        $audit = $this->createStub(AuditLogger::class);
        $audit->method('log')->willReturnCallback(function (string $event, array $context = [], $target = null, $actor = null, string $level = 'info'): void {
            $this->audited[] = [$event, $context, $level];
        });
        $this->subscriber = new AuditSubscriber($audit);
    }

    public function testSubscribedEvents(): void
    {
        self::assertSame([
            KernelEvents::RESPONSE => 'onResponse',
            'gesdinet.refresh_token_failure' => 'onRefreshFailure',
            'gesdinet.refresh_token_not_found' => 'onRefreshTokenNotFound',
        ], AuditSubscriber::getSubscribedEvents());
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function exportRoutes(): iterable
    {
        yield 'users' => ['users_export_excel', '/api/users/export/excel', 'users_excel'];
        yield 'clients' => ['clients_export_excel', '/api/clients/export/excel', 'clients_excel'];
        yield 'orders' => ['orders_export_excel', '/api/orders/export/excel', 'orders_excel'];
        yield 'orders v1' => ['_api_/orders/export/excel_get_collection', '/api/v1/orders/export/excel', 'orders_excel'];
        yield 'products' => ['api_products_export_excel', '/api/products/export/excel', 'products_excel'];
        yield 'products v1' => ['export_excel', '/api/v1/products/export/excel', 'products_excel'];
    }

    #[DataProvider('exportRoutes')]
    public function testSuccessfulExportIsAudited(string $route, string $path, string $export): void
    {
        $this->subscriber->onResponse($this->event($route, $path, 200));

        self::assertSame([['data.export', ['export' => $export, 'path' => $path], 'info']], $this->audited);
    }

    public function testOrderPdfExportRecordsTheOrderId(): void
    {
        $this->subscriber->onResponse($this->event('order_export_pdf', '/api/v1/orders/31/export/pdf', 200, ['id' => '31']));

        self::assertSame(
            [['data.export', ['export' => 'order_pdf', 'path' => '/api/v1/orders/31/export/pdf', 'order_id' => 31], 'info']],
            $this->audited
        );
    }

    public function testRefusedOrFailedExportsOtherRoutesAndSubRequestsAreNotAudited(): void
    {
        foreach ([401, 403, 404, 500, 302] as $status) {
            $this->subscriber->onResponse($this->event('users_export_excel', '/api/users/export/excel', $status));
        }
        $this->subscriber->onResponse($this->event('api_me', '/api/me', 200));
        $this->subscriber->onResponse($this->event(null, '/unknown', 200));
        $this->subscriber->onResponse(
            $this->event('users_export_excel', '/api/users/export/excel', 200, [], HttpKernelInterface::SUB_REQUEST)
        );

        self::assertSame([], $this->audited);
    }

    public function testRefreshFailureRecordsOnlyTheExceptionType(): void
    {
        $secret = 'a-refresh-token-value';
        $this->subscriber->onRefreshFailure(new RefreshAuthenticationFailureEvent(
            new BadCredentialsException('Invalid refresh token "' . $secret . '"'),
            new Response()
        ));

        self::assertSame([['token.refresh.failure', ['reason' => 'BadCredentialsException'], 'warning']], $this->audited);
        self::assertStringNotContainsString($secret, json_encode($this->audited));
    }

    public function testMissingRefreshTokenIsAudited(): void
    {
        $this->subscriber->onRefreshTokenNotFound(new RefreshTokenNotFoundEvent(new AuthenticationException('missing')));

        self::assertSame([['token.refresh.failure', ['reason' => 'MissingToken'], 'warning']], $this->audited);
    }

    /** @param array<string, mixed> $attributes */
    private function event(?string $route, string $path, int $status, array $attributes = [], int $type = HttpKernelInterface::MAIN_REQUEST): ResponseEvent
    {
        $request = Request::create($path);
        $request->attributes->add($attributes);
        if ($route !== null) {
            $request->attributes->set('_route', $route);
        }

        return new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, $type, new Response('', $status));
    }
}
