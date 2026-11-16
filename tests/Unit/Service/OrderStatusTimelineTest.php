<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\Order;
use App\Service\OrderStatusTimeline;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Maps the order statuses of the workflow onto the four-step e-mail timeline
 * (submitted, confirmed, dispatched, delivered).
 */
final class OrderStatusTimelineTest extends TestCase
{
    private const C = OrderStatusTimeline::STATE_COMPLETED;
    private const CUR = OrderStatusTimeline::STATE_CURRENT;
    private const P = OrderStatusTimeline::STATE_PENDING;

    /** @return iterable<string, array{string, string[], string[]}> status, history (newest first), expected step states */
    public static function timelines(): iterable
    {
        yield 'draft' => ['draft', [], [self::P, self::P, self::P, self::P]];
        yield 'new' => ['new', ['draft'], [self::C, self::CUR, self::P, self::P]];
        yield 'in_process' => ['in_process', ['new'], [self::C, self::C, self::CUR, self::P]];
        yield 'ready_for_shipment' => ['ready_for_shipment', ['in_process'], [self::C, self::C, self::CUR, self::P]];
        yield 'shipped' => ['shipped', ['ready_for_shipment'], [self::C, self::C, self::C, self::CUR]];
        yield 'delivered' => ['delivered', ['shipped'], [self::C, self::C, self::C, self::C]];

        // Payment statuses take their position from the fulfilment history.
        yield 'waiting_for_payment straight after submission' => ['waiting_for_payment', ['new', 'draft'], [self::C, self::C, self::CUR, self::P]];
        yield 'waiting_for_payment during processing' => ['waiting_for_payment', ['in_process', 'new'], [self::C, self::C, self::CUR, self::P]];
        yield 'waiting_for_payment after shipping' => ['waiting_for_payment', ['shipped'], [self::C, self::C, self::C, self::CUR]];
        yield 'waiting_for_payment after delivery' => ['waiting_for_payment', ['delivered'], [self::C, self::C, self::C, self::C]];
        yield 'prepayment' => ['paid', ['waiting_for_payment', 'waiting_for_payment', 'new', 'new', 'draft'], [self::C, self::C, self::CUR, self::P]];
        yield 'paid after delivery' => ['paid', ['delivered', 'delivered', 'shipped'], [self::C, self::C, self::C, self::C]];
        yield 'paid after delivery via waiting_for_payment' => ['paid', ['waiting_for_payment', 'waiting_for_payment', 'delivered'], [self::C, self::C, self::C, self::C]];
        yield 'paid without history' => ['paid', [], [self::C, self::C, self::CUR, self::P]];

        // The newest fulfilment status wins, not the furthest one.
        yield 'paid again after a restart of processing' => ['paid', ['waiting_for_payment', 'in_process', 'delivered'], [self::C, self::C, self::CUR, self::P]];

        yield 'unknown status' => ['on_hold', ['new'], [self::P, self::P, self::P, self::P]];
    }

    /**
     * @param string[] $history
     * @param string[] $expected
     */
    #[DataProvider('timelines')]
    public function testStepStates(string $status, array $history, array $expected): void
    {
        $steps = OrderStatusTimeline::describe($status, $history)['steps'];

        self::assertSame($expected, array_column($steps, 'state'));
        self::assertSame([1, 2, 3, 4], array_column($steps, 'number'));
        self::assertSame(
            ['Order Submitted', 'Order Confirmed', 'Order Dispatched', 'Order Delivered'],
            array_column($steps, 'label')
        );
    }

    #[DataProvider('closedStatuses')]
    public function testCanceledAndReversedOrdersHaveNoTimeline(string $status): void
    {
        $timeline = OrderStatusTimeline::describe($status, ['shipped', 'delivered']);

        self::assertSame([], $timeline['steps']);
        self::assertTrue($timeline['isClosed']);
        self::assertFalse($timeline['isDelivered']);
        self::assertSame('canceled', $timeline['tone']);
    }

    /** @return iterable<string, array{string}> */
    public static function closedStatuses(): iterable
    {
        yield 'canceled' => [Order::STATUS_CANCELED];
        yield 'reversal' => [Order::STATUS_REVERSAL];
    }

    public function testEveryWorkflowStatusHasItsOwnTexts(): void
    {
        $statuses = [
            Order::STATUS_NEW, Order::STATUS_IN_PROCESS, Order::STATUS_WAITING_FOR_PAYMENT, Order::STATUS_PAID,
            Order::STATUS_READY_FOR_SHIPMENT, Order::STATUS_SHIPPED, Order::STATUS_DELIVERED,
            Order::STATUS_CANCELED, Order::STATUS_REVERSAL,
        ];
        $fallback = OrderStatusTimeline::describe('on_hold');
        $headlines = [];
        $descriptions = [];

        foreach ($statuses as $status) {
            $timeline = OrderStatusTimeline::describe($status);
            self::assertSame($status, $timeline['status']);
            self::assertNotSame([], $timeline['details'], $status);
            self::assertStringNotContainsString('status has been updated to', $timeline['headline'], $status);
            self::assertNotSame($fallback['adminDescription'], $timeline['adminDescription'], $status);
            self::assertContains($timeline['tone'], ['submitted', 'confirmed', 'dispatched', 'completed', 'canceled'], $status);
            $headlines[] = $timeline['headline'];
            $descriptions[] = $timeline['adminDescription'];
        }

        self::assertCount(count($statuses), array_unique($headlines));
        self::assertCount(count($statuses), array_unique($descriptions));
    }

    public function testUnknownStatusFallsBackToAGenericText(): void
    {
        $timeline = OrderStatusTimeline::describe('on_hold');

        self::assertSame('On Hold', $timeline['label']);
        self::assertSame('Your order status has been updated to: On Hold', $timeline['headline']);
        self::assertSame([], $timeline['details']);
        self::assertSame('draft', $timeline['tone']);
        self::assertNull($timeline['adminAction']);
        self::assertFalse($timeline['isClosed']);
    }

    public function testDeliveredFlagFollowsTheTimeline(): void
    {
        self::assertTrue(OrderStatusTimeline::describe('delivered')['isDelivered']);
        self::assertTrue(OrderStatusTimeline::describe('paid', ['delivered'])['isDelivered']);
        self::assertFalse(OrderStatusTimeline::describe('paid', ['new'])['isDelivered']);
        self::assertFalse(OrderStatusTimeline::describe('shipped')['isDelivered']);
    }

    public function testAdminActionIsOnlyGivenWhereSomethingIsLeftToDo(): void
    {
        self::assertSame('warning', OrderStatusTimeline::describe('new')['adminAction']['tone'] ?? null);
        self::assertSame('Action Required:', OrderStatusTimeline::describe('new')['adminAction']['label'] ?? null);
        self::assertSame('info', OrderStatusTimeline::describe('shipped')['adminAction']['tone'] ?? null);
        self::assertNull(OrderStatusTimeline::describe('delivered')['adminAction']);
        self::assertNull(OrderStatusTimeline::describe('canceled')['adminAction']);
    }
}
