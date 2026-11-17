<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\Order;
use App\Entity\OrderLog;
use App\Entity\User;
use App\Service\OrderLogService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;

final class OrderLogServiceTest extends TestCase
{
    /** @var object[] */
    private array $persisted = [];
    private ?User $currentUser = null;
    private OrderLogService $service;

    protected function setUp(): void
    {
        $this->persisted = [];
        $this->currentUser = null;

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(function (object $entity): void {
            $this->persisted[] = $entity;
        });
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturnCallback(fn () => $this->currentUser);

        $this->service = new OrderLogService($em, $security);
    }

    public function testStatusChangeIsLoggedWithActorCommentAndOrderSnapshot(): void
    {
        $this->currentUser = (new User())->setId(3)->setEmail('admin@example.test');
        $order = $this->order(Order::STATUS_IN_PROCESS);

        $log = $this->service->logStatusChange($order, 'new', 'in_process', 'Picked', ['source' => 'admin']);

        self::assertInstanceOf(OrderLog::class, $log);
        self::assertSame($order, $log->getOrder());
        self::assertSame('new', $log->getPreviousStatus());
        self::assertSame('in_process', $log->getNewStatus());
        self::assertSame('Picked', $log->getComment());
        self::assertSame($this->currentUser, $log->getChangedBy());
        self::assertSame([
            'source' => 'admin',
            'order_number' => 'ORD-UNIT0001',
            'order_total' => 250.5,
            'items_count' => 0,
        ], $log->getMetadata());
        self::assertSame('Status changed from new to in_process', $log->getTransitionDescription());
        self::assertSame([$log], $this->persisted);
        self::assertTrue($order->getLogs()->contains($log));
    }

    public function testSystemChangeHasNoActor(): void
    {
        $log = $this->service->logStatusChange($this->order(Order::STATUS_SHIPPED), 'ready_for_shipment', 'shipped');

        self::assertNotNull($log);
        self::assertNull($log->getChangedBy());
        self::assertNull($log->getComment());
        self::assertSame(['order_number', 'order_total', 'items_count'], array_keys($log->getMetadata()));
    }

    public function testNothingIsLoggedForAnUnchangedStatusOrAReturnToDraft(): void
    {
        $order = $this->order(Order::STATUS_NEW);

        self::assertNull($this->service->logStatusChange($order, 'new', 'new'));
        self::assertNull($this->service->logStatusChange($order, 'new', 'draft'));
        self::assertSame([], $this->persisted);
        self::assertCount(0, $order->getLogs());
    }

    public function testEmailSentIsLoggedAgainstTheCurrentStatus(): void
    {
        $order = $this->order(Order::STATUS_SHIPPED);

        $log = $this->service->logEmailSent($order, 'Customer notification email sent', [
            'email_type' => 'status_notification',
            'recipient' => 'jane@example.test',
        ]);

        self::assertSame('shipped', $log->getPreviousStatus());
        self::assertSame('shipped', $log->getNewStatus());
        self::assertSame('Customer notification email sent', $log->getComment());
        self::assertNull($log->getChangedBy(), 'sent by the system, whoever triggered the change');
        self::assertSame([
            'email_type' => 'status_notification',
            'recipient' => 'jane@example.test',
            'order_number' => 'ORD-UNIT0001',
        ], $log->getMetadata());
        self::assertSame([$log], $this->persisted);
        self::assertTrue($order->getLogs()->contains($log));
    }

    public function testLeavingDraftIsLogged(): void
    {
        $log = $this->service->logStatusChange($this->order(Order::STATUS_NEW), 'draft', 'new');

        self::assertNotNull($log);
        self::assertSame('draft', $log->getPreviousStatus());
    }

    public function testSubmissionOfANewOrderIsLogged(): void
    {
        $this->currentUser = (new User())->setId(3)->setEmail('customer@example.test');
        $order = $this->order(Order::STATUS_NEW);

        $log = $this->service->logOrderSubmission($order);

        self::assertNotNull($log);
        self::assertSame('draft', $log->getPreviousStatus());
        self::assertSame('new', $log->getNewStatus());
        self::assertSame('Order submitted from draft', $log->getComment());
        self::assertSame($this->currentUser, $log->getChangedBy());
        self::assertSame('draft_to_submitted', $log->getMetadata()['submission_type']);
        self::assertSame('ORD-UNIT0001', $log->getMetadata()['order_number']);
        self::assertSame([$log], $this->persisted);

        $custom = $this->service->logOrderSubmission($order, 'Submitted by agent');
        self::assertSame('Submitted by agent', $custom->getComment());
    }

    public function testSubmissionIsOnlyLoggedForOrdersInStatusNew(): void
    {
        foreach ([Order::STATUS_DRAFT, Order::STATUS_IN_PROCESS, Order::STATUS_CANCELED] as $status) {
            self::assertNull($this->service->logOrderSubmission($this->order($status)), $status);
        }
        self::assertSame([], $this->persisted);
    }

    private function order(string $status): Order
    {
        $order = (new Order())->setId(1)->setOrderNumber('ORD-UNIT0001');
        $order->setStatus($status);
        $order->setTotalAmount(250.5);

        return $order;
    }
}
