<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Order state helpers and totals: the draft flag follows the status, totals are
 * the sum of the lines, and "open payment" is what counts against the budget.
 */
final class OrderTest extends TestCase
{
    public function testNewOrderStartsAsDraft(): void
    {
        $order = new Order();

        self::assertSame(Order::STATUS_DRAFT, $order->getStatus());
        self::assertTrue($order->isDraft());
        self::assertNotEmpty($order->getOrderNumber());
    }

    public function testStatusAndDraftFlagStayInSync(): void
    {
        $order = new Order();

        $order->setStatus(Order::STATUS_NEW);
        self::assertFalse($order->isDraft());

        $order->setStatus(Order::STATUS_DRAFT);
        self::assertTrue($order->isDraft());

        $order->setIsDraft(false);
        self::assertSame(Order::STATUS_NEW, $order->getStatus());

        $order->setIsDraft(true);
        self::assertSame(Order::STATUS_DRAFT, $order->getStatus());
    }

    public function testClearingTheDraftFlagKeepsALaterStatus(): void
    {
        $order = (new Order())->setStatus(Order::STATUS_SHIPPED);

        $order->setIsDraft(false);

        self::assertSame(Order::STATUS_SHIPPED, $order->getStatus());
    }

    public function testSaveDraftStampsTheSaveTime(): void
    {
        $order = (new Order())->setLastSavedAt(null);

        $order->saveDraft();

        self::assertTrue($order->isDraft());
        self::assertSame(Order::STATUS_DRAFT, $order->getStatus());
        self::assertInstanceOf(\DateTimeInterface::class, $order->getLastSavedAt());
    }

    public function testSubmitTurnsADraftIntoANewOrderOnce(): void
    {
        $order = new Order();
        $order->submitOrder();
        self::assertSame(Order::STATUS_NEW, $order->getStatus());
        self::assertFalse($order->isDraft());

        // Submitting again does not reset a later status.
        $order->setStatus(Order::STATUS_SHIPPED);
        $order->submitOrder();
        self::assertSame(Order::STATUS_SHIPPED, $order->getStatus());
    }

    public function testSubmissionRequirements(): void
    {
        $order = new Order();
        self::assertFalse($order->canBeSubmitted());
        self::assertSame([
            'Order must have at least one item',
            'Shipping address is required',
            'User must be set for the order',
        ], $order->getSubmissionErrors());

        $order->addItem($this->item(10.0, 1));
        $order->setShippingAddress('Street 1, Town');
        $order->setUser(new User());

        self::assertTrue($order->canBeSubmitted());
        self::assertSame([], $order->getSubmissionErrors());
    }

    public function testTotalsAreTheSumOfTheLines(): void
    {
        $order = new Order();
        // 2 x 80.00 (list 100.00), 20 % tax
        $order->addItem($this->item(80.0, 2, 100.0, 20.0));
        // 3 x 10.00 at list price, 20 % tax
        $order->addItem($this->item(10.0, 3, 10.0, 20.0));
        // 1 x 5.00 without a recorded list price
        $order->addItem($this->item(5.0, 1));

        $order->calculateTotalAmount();

        self::assertSame(195.0, $order->getTotalAmount());
        self::assertSame(235.0, $order->getSubtotalBeforeDiscount());
        self::assertSame(40.0, $order->getTotalDiscount());
        self::assertSame(38.0, $order->getTotalTax(), 'Tax is 20 % of 160.00 plus 20 % of 30.00.');
        self::assertSame(6, $order->getTotalQuantity());
    }

    public function testTotalDiscountIsNeverNegative(): void
    {
        $order = new Order();
        // Line sold above its recorded list price.
        $order->addItem($this->item(12.0, 1, 10.0));

        $order->calculateTotalAmount();

        self::assertSame(12.0, $order->getTotalAmount());
        self::assertSame(0.0, $order->getTotalDiscount());
    }

    public function testEmptyOrderTotalsAreZero(): void
    {
        $order = (new Order())->calculateTotalAmount();

        self::assertSame(0.0, $order->getTotalAmount());
        self::assertSame(0.0, $order->getSubtotalBeforeDiscount());
        self::assertSame(0.0, $order->getTotalDiscount());
        self::assertSame(0.0, $order->getTotalTax());
    }

    /** @return iterable<string, array{string, bool, bool}> */
    public static function openPaymentCases(): iterable
    {
        yield 'draft' => [Order::STATUS_DRAFT, false, false];
        yield 'new' => [Order::STATUS_NEW, false, true];
        yield 'in process' => [Order::STATUS_IN_PROCESS, false, true];
        yield 'waiting for payment' => [Order::STATUS_WAITING_FOR_PAYMENT, false, true];
        yield 'ready for shipment' => [Order::STATUS_READY_FOR_SHIPMENT, false, true];
        yield 'shipped' => [Order::STATUS_SHIPPED, false, true];
        yield 'delivered' => [Order::STATUS_DELIVERED, false, true];
        yield 'canceled' => [Order::STATUS_CANCELED, false, false];
        yield 'reversal' => [Order::STATUS_REVERSAL, false, false];
        yield 'paid' => [Order::STATUS_PAID, true, false];
        yield 'paid, processing continues' => [Order::STATUS_IN_PROCESS, true, false];
        yield 'paid, then canceled' => [Order::STATUS_CANCELED, true, false];
    }

    #[DataProvider('openPaymentCases')]
    public function testOpenPayment(string $status, bool $paid, bool $expected): void
    {
        $order = (new Order())->setStatus($status);
        if ($paid) {
            $order->setPaidAt(new \DateTime());
        }

        self::assertSame($expected, $order->isOpenPayment());
    }

    public function testValidStatusesMatchTheConstants(): void
    {
        self::assertEqualsCanonicalizing([
            'draft', 'new', 'in_process', 'waiting_for_payment', 'paid',
            'ready_for_shipment', 'shipped', 'delivered', 'canceled', 'reversal',
        ], Order::getValidStatuses());
    }

    /** @return iterable<string, array{?string, ?string, ?string}> */
    public static function trackingUrlCases(): iterable
    {
        yield 'dhl' => ['dhl', '123', 'https://www.dhl.com/en/express/tracking.html?AWB=123'];
        yield 'carrier is case insensitive' => ['DHL', '123', 'https://www.dhl.com/en/express/tracking.html?AWB=123'];
        yield 'ups' => ['ups', '1Z9', 'https://www.ups.com/track?tracknum=1Z9'];
        yield 'fedex' => ['fedex', '77', 'https://www.fedex.com/fedextrack/?trknbr=77'];
        yield 'dpd' => ['dpd', '55', 'https://tracking.dpd.de/status/en_US/parcel/55'];
        yield 'gls' => ['gls', '44', 'https://gls-group.eu/track/44'];
        yield 'other carrier has no URL' => ['other', '44', null];
        yield 'no number' => ['dhl', null, null];
        yield 'no carrier' => [null, '123', null];
    }

    #[DataProvider('trackingUrlCases')]
    public function testTrackingUrl(?string $carrier, ?string $number, ?string $expected): void
    {
        $order = (new Order())->setTrackingCarrier($carrier)->setTrackingNumber($number);

        self::assertSame($expected, $order->generateTrackingUrl());
    }

    private function item(float $unitPrice, int $quantity, ?float $originalUnitPrice = null, float $taxPercent = 0.0): OrderItem
    {
        return (new OrderItem())
            ->setUnitPrice($unitPrice)
            ->setQuantity($quantity)
            ->setOriginalUnitPrice($originalUnitPrice)
            ->setTaxPercent($taxPercent);
    }
}
