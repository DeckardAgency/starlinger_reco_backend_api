<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventListener;

use App\Entity\Order;
use App\Entity\Product;
use App\EventListener\DeepLinkListener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DeepLinkListenerTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function baseUrls(): iterable
    {
        yield 'plain' => ['https://shop.example.test'];
        yield 'trailing slash' => ['https://shop.example.test/'];
        yield 'several trailing slashes' => ['https://shop.example.test//'];
    }

    #[DataProvider('baseUrls')]
    public function testOrderAndProductLinksPointIntoTheWebshop(string $baseUrl): void
    {
        $listener = new DeepLinkListener($baseUrl);
        $order = (new Order())->setId(15);
        $product = (new Product())->setId(8);

        $listener->linkOrder($order);
        $listener->linkProduct($product);

        self::assertSame('https://shop.example.test/customer/orders/15', $order->getDeepLink());
        self::assertSame('https://shop.example.test/customer/shop/products/8', $product->getDeepLink());
    }

    public function testBaseUrlWithAPathIsKept(): void
    {
        $order = (new Order())->setId(15);

        (new DeepLinkListener('https://example.test/shop/'))->linkOrder($order);

        self::assertSame('https://example.test/shop/customer/orders/15', $order->getDeepLink());
    }
}
