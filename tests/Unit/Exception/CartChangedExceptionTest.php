<?php

declare(strict_types=1);

namespace App\Tests\Unit\Exception;

use App\Entity\Order;
use App\Entity\OrderItem;
use App\Exception\CartChangedException;
use PHPUnit\Framework\TestCase;

/**
 * The total the checkout shows and sends as expectedTotal: net lines, each rounded to
 * cents like OrderItem does, plus the net delivery charge. Tax is not part of it.
 */
final class CartChangedExceptionTest extends TestCase
{
    public function testShownTotalIsTheRoundedLinesPlusDelivery(): void
    {
        $order = (new Order())->setDeliveryCost(12.0);
        // 0,335 x 3 = 1,005 is charged as 1,01; 0,07 x 3 is 0,21, not 0,21000000000000002.
        $order->addItem((new OrderItem())->setUnitPrice(0.335)->setQuantity(3)->setTaxPercent(20));
        $order->addItem((new OrderItem())->setUnitPrice(0.07)->setQuantity(3)->setTaxPercent(20));

        self::assertSame(13.22, CartChangedException::shownTotal($order));
    }

    public function testNoDeliveryChargeCountsAsNone(): void
    {
        $order = new Order();
        $order->addItem((new OrderItem())->setUnitPrice(10.0)->setQuantity(2));

        self::assertSame(20.0, CartChangedException::shownTotal($order));
    }

    public function testGroupsAreNumberedByTheirPlaceInTheCheckout(): void
    {
        $order = new Order();
        $order->addItem((new OrderItem())->setUnitPrice(5.0)->setQuantity(1));

        $exception = CartChangedException::forGroups([2 => CartChangedException::forOrder($order, 4.5)]);

        self::assertSame(409, $exception->getStatusCode());
        self::assertSame(CartChangedException::MESSAGE, $exception->getMessage());
        $group = $exception->getProblemExtensions()['groups'][0];
        self::assertSame(2, $group['index']);
        self::assertSame(4.5, $group['expectedTotal']);
        self::assertSame(5.0, $group['total']);
        self::assertNull($group['deliveryCost']);
    }
}
