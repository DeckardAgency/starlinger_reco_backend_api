<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\OrderLog;
use App\Entity\User;
use App\Service\OrderLogService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Order history entries written by OrderLogService: one per real status change,
 * none for drafts, each with the acting user and an order snapshot.
 */
final class OrderStatusLogTest extends TestCase
{
    private EntityManagerInterface&MockObject $em;
    private Security&MockObject $security;
    private OrderLogService $service;

    protected function setUp(): void
    {
        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->security = $this->createMock(Security::class);
        $this->service = new OrderLogService($this->em, $this->security);
    }

    public function testStatusChangeIsLoggedWithActorAndSnapshot(): void
    {
        $actor = new User();
        $this->security->method('getUser')->willReturn($actor);
        $order = $this->order(Order::STATUS_IN_PROCESS);
        $this->em->expects(self::once())->method('persist')->with(self::isInstanceOf(OrderLog::class));

        $log = $this->service->logStatusChange($order, Order::STATUS_NEW, Order::STATUS_IN_PROCESS, 'Picked up', ['source' => 'test']);

        self::assertNotNull($log);
        self::assertSame($order, $log->getOrder());
        self::assertSame('new', $log->getPreviousStatus());
        self::assertSame('in_process', $log->getNewStatus());
        self::assertSame('Picked up', $log->getComment());
        self::assertSame($actor, $log->getChangedBy());
        self::assertSame([
            'source' => 'test',
            'order_number' => $order->getOrderNumber(),
            'order_total' => 30.0,
            'items_count' => 1,
        ], $log->getMetadata());
        self::assertTrue($order->getLogs()->contains($log));
    }

    public function testWorkerContextLogsWithoutAnActor(): void
    {
        $this->security->method('getUser')->willReturn(null);

        $log = $this->service->logStatusChange($this->order(Order::STATUS_CANCELED), Order::STATUS_NEW, Order::STATUS_CANCELED);

        self::assertNotNull($log);
        self::assertNull($log->getChangedBy());
        self::assertNull($log->getComment());
    }

    public function testTransitionToDraftIsNotLogged(): void
    {
        $this->em->expects(self::never())->method('persist');

        self::assertNull($this->service->logStatusChange($this->order(Order::STATUS_DRAFT), Order::STATUS_NEW, Order::STATUS_DRAFT));
    }

    public function testUnchangedStatusIsNotLogged(): void
    {
        $this->em->expects(self::never())->method('persist');

        self::assertNull($this->service->logStatusChange($this->order(Order::STATUS_NEW), Order::STATUS_NEW, Order::STATUS_NEW));
    }

    public function testSubmissionIsLoggedAsDraftToNew(): void
    {
        $actor = new User();
        $this->security->method('getUser')->willReturn($actor);
        $order = $this->order(Order::STATUS_NEW);
        $this->em->expects(self::once())->method('persist');

        $log = $this->service->logOrderSubmission($order);

        self::assertNotNull($log);
        self::assertSame('draft', $log->getPreviousStatus());
        self::assertSame('new', $log->getNewStatus());
        self::assertSame('Order submitted from draft', $log->getComment());
        self::assertSame($actor, $log->getChangedBy());
        self::assertSame('draft_to_submitted', $log->getMetadata()['submission_type'] ?? null);
        self::assertSame(30.0, $log->getMetadata()['order_total'] ?? null);
        self::assertTrue($order->getLogs()->contains($log));
    }

    public function testSubmissionCommentCanBeOverridden(): void
    {
        $log = $this->service->logOrderSubmission($this->order(Order::STATUS_NEW), 'Submitted by phone');

        self::assertSame('Submitted by phone', $log?->getComment());
    }

    public function testSubmissionLogIsOnlyWrittenForNewOrders(): void
    {
        $this->em->expects(self::never())->method('persist');

        self::assertNull($this->service->logOrderSubmission($this->order(Order::STATUS_DRAFT)));
        self::assertNull($this->service->logOrderSubmission($this->order(Order::STATUS_SHIPPED)));
    }

    private function order(string $status): Order
    {
        $order = (new Order())->setStatus($status);
        $order->addItem((new OrderItem())->setUnitPrice(10.0)->setQuantity(3));
        $order->calculateTotalAmount();

        return $order;
    }
}
