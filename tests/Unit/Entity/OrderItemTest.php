<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\OrderItem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Line arithmetic: subtotal = unit price x quantity, tax = subtotal x tax percent,
 * both recalculated whenever one of the inputs changes.
 */
final class OrderItemTest extends TestCase
{
    public function testSubtotalFollowsPriceAndQuantityInAnyOrder(): void
    {
        $item = (new OrderItem())->setQuantity(3)->setUnitPrice(12.5);
        self::assertSame(37.5, $item->getSubtotal());

        $item->setQuantity(4);
        self::assertSame(50.0, $item->getSubtotal());

        $item->setUnitPrice(10.0);
        self::assertSame(40.0, $item->getSubtotal());
    }

    public function testDefaults(): void
    {
        $item = new OrderItem();

        self::assertSame(1, $item->getQuantity());
        self::assertSame(0.0, $item->getUnitPrice());
        self::assertSame(0.0, $item->getSubtotal());
        self::assertSame(0.0, $item->getTaxAmount());
        self::assertFalse($item->isCustomPrice());
        self::assertNull($item->getOriginalUnitPrice());
        self::assertSame(OrderItem::INFO_STATUS_NONE, $item->getInfoStatus());
    }

    /** @return iterable<string, array{float, int, float, float}> */
    public static function taxCases(): iterable
    {
        yield '20 % of 100.00' => [50.0, 2, 20.0, 20.0];
        yield '19 % of 9.99 rounds down' => [9.99, 1, 19.0, 1.9];
        yield '19 % of 29.97 rounds down' => [9.99, 3, 19.0, 5.69];
        yield '7.7 % of 12.34 rounds up' => [12.34, 1, 7.7, 0.95];
        yield 'no tax' => [50.0, 2, 0.0, 0.0];
    }

    #[DataProvider('taxCases')]
    public function testTaxAmountIsRoundedToCents(float $unitPrice, int $quantity, float $taxPercent, float $expectedTax): void
    {
        $item = (new OrderItem())->setUnitPrice($unitPrice)->setQuantity($quantity)->setTaxPercent($taxPercent);

        self::assertSame($expectedTax, $item->getTaxAmount());
    }

    public function testTaxFollowsALaterQuantityChange(): void
    {
        $item = (new OrderItem())->setUnitPrice(10.0)->setQuantity(1)->setTaxPercent(20.0);
        self::assertSame(2.0, $item->getTaxAmount());

        $item->setQuantity(5);
        self::assertSame(10.0, $item->getTaxAmount());
    }

    /** @return iterable<string, array{float, int, float}> */
    public static function subtotalCases(): iterable
    {
        yield '3 x 0.10' => [0.1, 3, 0.3];
        yield '3 x 1.10' => [1.1, 3, 3.3];
        yield '7 x 0.07' => [0.07, 7, 0.49];
        yield '3 x 19.99' => [19.99, 3, 59.97];
    }

    #[DataProvider('subtotalCases')]
    public function testSubtotalOfCentPrices(float $unitPrice, int $quantity, float $expected): void
    {
        $item = (new OrderItem())->setUnitPrice($unitPrice)->setQuantity($quantity);

        // Amounts are floats: equal to the cent, not necessarily bit for bit.
        self::assertEqualsWithDelta($expected, $item->getSubtotal(), 0.000001);
        self::assertSame($expected, round($item->getSubtotal(), 2));
    }
}
