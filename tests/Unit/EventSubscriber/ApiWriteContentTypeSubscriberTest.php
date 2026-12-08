<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventSubscriber;

use App\EventSubscriber\ApiWriteContentTypeSubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * What a cross-site form can send (urlencoded, multipart, text/plain) is refused under
 * /api, except multipart on the upload routes; calls without a body or with JSON pass.
 */
final class ApiWriteContentTypeSubscriberTest extends TestCase
{
    /** @return iterable<string, array{string, string, ?string, ?string}> method, path, content type, route */
    public static function passing(): iterable
    {
        yield 'JSON' => ['POST', '/api/v1/orders/checkout', 'application/json', 'order_checkout'];
        yield 'JSON with a charset' => ['POST', '/api/login_check', 'application/json; charset=utf-8', 'api_login_check'];
        yield 'JSON-LD' => ['POST', '/api/v1/orders', 'application/ld+json', '_api_/orders{._format}_post'];
        yield 'merge patch' => ['PATCH', '/api/v1/orders/1', 'application/merge-patch+json', '_api_/orders/{id}{._format}_patch'];
        yield 'no body, no type' => ['POST', '/api/v1/orders/1/erp/send', null, 'order_erp_send'];
        yield 'an upload' => ['POST', '/api/v1/support_tickets', 'multipart/form-data; boundary=x', '_api_/support_tickets{._format}_post'];
        yield 'documentation image upload' => ['POST', '/api/v1/documentations/3/media', 'multipart/form-data; boundary=x', 'documentation_upload_media'];
        yield 'DELETE is not a form method' => ['DELETE', '/api/v1/users/1', 'text/plain', null];
        yield 'GET' => ['GET', '/api/v1/orders', 'text/plain', null];
        yield 'outside /api' => ['POST', '/webhook/cupo/shp0', 'text/plain', null];
    }

    #[DataProvider('passing')]
    public function testPasses(string $method, string $path, ?string $type, ?string $route): void
    {
        (new ApiWriteContentTypeSubscriber())->onKernelRequest($this->event($method, $path, $type, $route));

        $this->expectNotToPerformAssertions();
    }

    /** @return iterable<string, array{string, string, string, ?string}> */
    public static function refused(): iterable
    {
        yield 'text/plain JSON on checkout' => ['POST', '/api/v1/orders/checkout', 'text/plain', 'order_checkout'];
        yield 'a urlencoded form' => ['POST', '/api/v1/orders/1/erp/send', 'application/x-www-form-urlencoded', 'order_erp_send'];
        yield 'multipart outside the upload routes' => ['POST', '/api/v1/client/1/products/2/price', 'multipart/form-data; boundary=x', 'client_product_price'];
        yield 'text/plain on an encoded path' => ['POST', '/%61pi/v1/orders/checkout', 'text/plain', 'order_checkout'];
        yield 'PATCH with a form' => ['PATCH', '/api/v1/users/1', 'application/x-www-form-urlencoded', '_api_/users/{id}{._format}_patch'];
    }

    #[DataProvider('refused')]
    public function testRefused(string $method, string $path, string $type, ?string $route): void
    {
        $this->expectException(UnsupportedMediaTypeHttpException::class);

        (new ApiWriteContentTypeSubscriber())->onKernelRequest($this->event($method, $path, $type, $route));
    }

    private function event(string $method, string $path, ?string $type, ?string $route): RequestEvent
    {
        $request = Request::create($path, $method);
        // Request::create() adds a form type to every POST; a browser's bodiless call has none.
        $request->headers->remove('Content-Type');
        if ($type !== null) {
            $request->headers->set('Content-Type', $type);
        }
        $request->attributes->set('_route', $route);

        return new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    }
}
