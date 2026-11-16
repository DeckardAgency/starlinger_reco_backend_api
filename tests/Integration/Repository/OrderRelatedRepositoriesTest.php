<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\OrderLog;
use App\Entity\TrackingEvent;
use App\Entity\User;
use App\Repository\OrderItemRepository;
use App\Repository\OrderLogRepository;
use App\Repository\OrderRepository;
use App\Repository\TrackingEventRepository;

/**
 * Query methods on tracking events, order logs, order items and drafts.
 */
final class OrderRelatedRepositoriesTest extends DatabaseTestCase
{
    protected const TAG = 'ORR';

    private TrackingEventRepository $events;
    private User $customer;
    private Order $order;
    private Order $otherOrder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->events = self::getContainer()->get(TrackingEventRepository::class);
        $this->customer = $this->makeUser('customer', $this->makeClient('C'));
        $this->order = $this->makeOrder($this->customer);
        $this->otherOrder = $this->makeOrder($this->customer);
    }

    public function testTrackingEventsOfAnOrderComeNewestFirst(): void
    {
        $first = $this->makeEvent($this->order, 'created', '2026-03-01 06:15:00');
        $third = $this->makeEvent($this->order, 'delivered', '2026-03-03 14:30:00');
        $second = $this->makeEvent($this->order, 'in_transit', '2026-03-02 08:00:00');
        $this->makeEvent($this->otherOrder, 'exception', '2026-03-04 09:00:00');

        $ids = array_map(static fn (TrackingEvent $e) => $e->getId(), $this->events->findByOrder($this->order));

        self::assertSame([$third->getId(), $second->getId(), $first->getId()], $ids);
        self::assertSame($third->getId(), $this->events->findLatestForOrder($this->order)?->getId());
    }

    public function testOrderWithoutTrackingEvents(): void
    {
        self::assertSame([], $this->events->findByOrder($this->order));
        self::assertNull($this->events->findLatestForOrder($this->order));
        self::assertSame([], $this->events->findExistingEventKeys($this->order));
    }

    public function testLatestStatusPerOrderInOneQuery(): void
    {
        $this->makeEvent($this->order, 'created', '2026-03-01 06:15:00');
        $this->makeEvent($this->order, 'in_transit', '2026-03-02 08:00:00');
        $this->makeEvent($this->otherOrder, 'delivered', '2026-03-03 14:30:00');
        $this->makeEvent($this->otherOrder, 'in_transit', '2026-03-02 08:00:00');
        $silent = $this->makeOrder($this->customer);

        $statuses = $this->events->findLatestStatusByOrderIds([
            $this->order->getId(),
            $this->otherOrder->getId(),
            $silent->getId(),
        ]);

        self::assertSame(
            [$this->order->getId() => 'in_transit', $this->otherOrder->getId() => 'delivered'],
            $statuses,
            'orders without events are absent'
        );
        self::assertSame(['in_transit'], array_values($this->events->findLatestStatusByOrderIds([$this->order->getId()])));
        self::assertSame([], $this->events->findLatestStatusByOrderIds([]));
    }

    public function testEventsAtTheSameInstantAreOrderedByInsertion(): void
    {
        $this->makeEvent($this->order, 'in_transit', '2026-03-02 08:00:00');
        $this->makeEvent($this->order, 'out_for_delivery', '2026-03-02 08:00:00');

        self::assertSame(
            [$this->order->getId() => 'out_for_delivery'],
            $this->events->findLatestStatusByOrderIds([$this->order->getId()])
        );
    }

    public function testExistingEventKeysAreStatusAndSecond(): void
    {
        $this->makeEvent($this->order, 'created', '2026-03-01 06:15:00');
        $this->makeEvent($this->order, 'in_transit', '2026-03-02 08:00:59');
        $this->makeEvent($this->otherOrder, 'delivered', '2026-03-03 14:30:00');

        $keys = $this->events->findExistingEventKeys($this->order);
        ksort($keys);

        self::assertSame(['created|2026-03-01 06:15:00' => true, 'in_transit|2026-03-02 08:00:59' => true], $keys);
    }

    public function testOrderLogsComeNewestFirstPerOrder(): void
    {
        $logs = self::getContainer()->get(OrderLogRepository::class);
        $first = $this->makeLog($this->order, 'draft', 'new', '-3 hours');
        $third = $this->makeLog($this->order, 'in_process', 'shipped', '-1 hour');
        $second = $this->makeLog($this->order, 'new', 'in_process', '-2 hours');
        $this->makeLog($this->otherOrder, 'new', 'canceled', '-1 minute');

        $ids = array_map(static fn (OrderLog $l) => $l->getId(), $logs->findByOrder($this->order));

        self::assertSame([$third->getId(), $second->getId(), $first->getId()], $ids);
        self::assertSame($third->getId(), $logs->findLatestForOrder($this->order)?->getId());
        self::assertSame('shipped', $logs->findLatestForOrder($this->order)->getNewStatus());

        $silent = $this->makeOrder($this->customer);
        self::assertSame([], $logs->findByOrder($silent));
        self::assertNull($logs->findLatestForOrder($silent));
    }

    public function testDraftsOfAUserComeLastSavedFirst(): void
    {
        $orders = self::getContainer()->get(OrderRepository::class);
        $older = $this->makeDraft($this->customer, '-2 days');
        $newer = $this->makeDraft($this->customer, '-1 hour');
        $colleague = $this->makeUser('colleague', $this->customer->getClient());
        $this->makeDraft($colleague, '-1 minute');
        // $this->order and $this->otherOrder are submitted, not drafts.

        $byEntity = array_map(static fn (Order $o) => $o->getId(), $orders->findDraftsByUser($this->customer));
        $byId = array_map(static fn (Order $o) => $o->getId(), $orders->findDraftsByUser($this->customer->getId()));

        self::assertSame([$newer->getId(), $older->getId()], $byEntity);
        self::assertSame($byEntity, $byId);
    }

    public function testItemsOfAnOrderByEntityOrId(): void
    {
        $items = self::getContainer()->get(OrderItemRepository::class);
        $product = $this->makeProduct('p', 'Blade ' . $this->marker(), 'BL-' . $this->marker());
        $mine = [$this->makeItem($this->order, $product, 2)->getId(), $this->makeItem($this->order, $product, 5)->getId()];
        $this->makeItem($this->otherOrder, $product, 1);

        $byEntity = array_map(static fn (OrderItem $i) => $i->getId(), $items->findByOrder($this->order));
        $byId = array_map(static fn (OrderItem $i) => $i->getId(), $items->findByOrder($this->order->getId()));
        sort($byEntity);
        sort($byId);

        self::assertSame($mine, $byEntity);
        self::assertSame($mine, $byId);
    }

    private function makeEvent(Order $order, string $status, string $occurredAt): TrackingEvent
    {
        $event = (new TrackingEvent())
            ->setOrderRef($order)
            ->setStatus($status)
            ->setOccurredAt(new \DateTime($occurredAt))
            ->setSource(TrackingEvent::SOURCE_MANUAL);
        $this->em->persist($event);
        $this->em->flush();

        return $event;
    }

    private function makeLog(Order $order, string $from, string $to, string $createdAt): OrderLog
    {
        $log = (new OrderLog())
            ->setOrder($order)
            ->setPreviousStatus($from)
            ->setNewStatus($to)
            ->setCreatedAt(new \DateTime($createdAt));
        $this->em->persist($log);
        $this->em->flush();

        return $log;
    }

    private function makeDraft(User $user, string $lastSavedAt): Order
    {
        $order = $this->makeOrder($user, Order::STATUS_DRAFT);
        $order->setLastSavedAt(new \DateTime($lastSavedAt));
        $this->em->flush();

        return $order;
    }

    private function makeItem(Order $order, \App\Entity\Product $product, int $quantity): OrderItem
    {
        $item = (new OrderItem())->setOrderRef($order)->setProduct($product)->setQuantity($quantity)->setUnitPrice(10.0);
        $this->em->persist($item);
        $this->em->flush();

        return $item;
    }
}
