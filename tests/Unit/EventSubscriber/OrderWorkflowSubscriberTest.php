<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventSubscriber;

use App\Entity\Order;
use App\Entity\User;
use App\EventSubscriber\OrderWorkflowSubscriber;
use App\Message\OrderStatusChangedMessage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Workflow\Event\CompletedEvent;
use Symfony\Component\Workflow\Event\GuardEvent;
use Symfony\Component\Workflow\Marking;
use Symfony\Component\Workflow\Transition;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Component\Yaml\Yaml;

final class OrderWorkflowSubscriberTest extends TestCase
{
    /** @var object[] */
    private array $dispatched = [];
    private ?User $currentUser = null;
    private OrderWorkflowSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->dispatched = [];
        $this->currentUser = null;

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            $this->dispatched[] = $message;

            return new Envelope($message);
        });
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturnCallback(fn () => $this->currentUser);

        $this->subscriber = new OrderWorkflowSubscriber($bus, new NullLogger(), $security);
    }

    public function testSubscribesToTheOrderWorkflow(): void
    {
        self::assertSame(
            ['workflow.order.completed' => 'onCompleted', 'workflow.order.guard' => 'onGuard'],
            OrderWorkflowSubscriber::getSubscribedEvents()
        );
    }

    /** @return iterable<string, array{string, string|string[], string, string}> */
    public static function transitions(): iterable
    {
        // transition, from, to, expected old status in the message
        yield 'start processing' => ['start_processing', ['new', 'paid'], 'in_process', 'new'];
        yield 'await payment' => ['await_payment', 'in_process', 'waiting_for_payment', 'in_process'];
        yield 'payment received' => ['payment_received', 'waiting_for_payment', 'paid', 'waiting_for_payment'];
        yield 'ready to ship' => ['ready_to_ship', 'in_process', 'ready_for_shipment', 'in_process'];
        yield 'ship' => ['ship', 'ready_for_shipment', 'shipped', 'ready_for_shipment'];
        yield 'deliver' => ['deliver', 'shipped', 'delivered', 'shipped'];
        yield 'cancel' => ['cancel', 'new', 'canceled', 'new'];
        yield 'reverse' => ['reverse', 'delivered', 'reversal', 'delivered'];
    }

    /** @param string|string[] $from */
    #[DataProvider('transitions')]
    public function testCompletedTransitionDispatchesAStatusChange(string $transition, string|array $from, string $to, string $expectedOld): void
    {
        $this->currentUser = (new User())->setId(9)->setEmail('admin@example.test')->setFirstName('Ada')->setLastName('Admin');
        $order = (new Order())->setId(77);
        $order->setStatus($to);

        $this->subscriber->onCompleted($this->completed($order, $transition, $from, $to));

        self::assertCount(1, $this->dispatched);
        $message = $this->dispatched[0];
        self::assertInstanceOf(OrderStatusChangedMessage::class, $message);
        self::assertSame(77, $message->getOrderId());
        self::assertSame($expectedOld, $message->getOldStatus());
        self::assertSame($to, $message->getNewStatus());
        self::assertSame([
            'id' => 9,
            'email' => 'admin@example.test',
            'fullName' => 'Ada Admin',
            'firstName' => 'Ada',
            'lastName' => 'Admin',
        ], $message->getModifiedBy());
    }

    public function testSystemTransitionHasNoModifier(): void
    {
        $order = (new Order())->setId(77);
        $order->setStatus(Order::STATUS_SHIPPED);

        $this->subscriber->onCompleted($this->completed($order, 'ship', 'ready_for_shipment', 'shipped'));

        self::assertCount(1, $this->dispatched);
        self::assertNull($this->dispatched[0]->getModifiedBy());
    }

    public function testSubmittingADraftSendsNoStatusChange(): void
    {
        // The order confirmation is sent by OrderCreatedMessage; a second mail would duplicate it.
        $order = (new Order())->setId(77);
        $order->setStatus(Order::STATUS_NEW);

        $this->subscriber->onCompleted($this->completed($order, 'submit', 'draft', 'new'));

        self::assertSame([], $this->dispatched);
    }

    public function testOrderThatIsStillADraftSendsNothing(): void
    {
        $order = (new Order())->setId(77);

        $this->subscriber->onCompleted($this->completed($order, 'cancel', 'draft', 'draft'));

        self::assertSame([], $this->dispatched);
    }

    public function testOtherTransitionsAreNotGuarded(): void
    {
        $order = (new Order())->setId(77);

        foreach (['submit', 'start_processing', 'await_payment', 'payment_received', 'ready_to_ship', 'deliver', 'cancel', 'reverse'] as $transition) {
            self::assertFalse($this->guard($order, $transition)->isBlocked(), $transition);
        }
    }

    public function testShippingWithoutAShippingAddressIsBlocked(): void
    {
        $order = (new Order())->setId(77);
        $order->setStatus(Order::STATUS_READY_FOR_SHIPMENT);

        $event = $this->guard($order, 'ship');
        self::assertTrue($event->isBlocked());
        self::assertSame(
            'An order cannot be shipped without a shipping address.',
            $event->getTransitionBlockerList()->getIterator()->current()->getMessage()
        );

        $order->setShippingAddress('Main Street 1, Vienna');
        self::assertFalse($this->guard($order, 'ship')->isBlocked());
    }

    public function testEveryGuardedTransitionExistsInTheWorkflow(): void
    {
        $config = Yaml::parseFile(dirname(__DIR__, 3) . '/config/packages/workflow.yaml');
        $transitions = array_keys($config['framework']['workflows']['order']['transitions']);

        self::assertNotSame([], OrderWorkflowSubscriber::GUARDED_TRANSITIONS);
        self::assertSame(
            [],
            array_values(array_diff(OrderWorkflowSubscriber::GUARDED_TRANSITIONS, $transitions)),
            'onGuard() names a transition the order workflow does not define, so that guard never runs.'
        );

        // The guard really acts on each transition it declares.
        foreach (OrderWorkflowSubscriber::GUARDED_TRANSITIONS as $transition) {
            self::assertTrue($this->guard((new Order())->setId(77), $transition)->isBlocked(), $transition);
        }
        // And on nothing the declaration leaves out.
        foreach (array_diff($transitions, OrderWorkflowSubscriber::GUARDED_TRANSITIONS) as $transition) {
            self::assertFalse($this->guard((new Order())->setId(77), $transition)->isBlocked(), $transition);
        }
    }

    /** @param string|string[] $from */
    private function completed(Order $order, string $transition, string|array $from, string $to): CompletedEvent
    {
        $workflow = $this->createStub(WorkflowInterface::class);
        $workflow->method('getName')->willReturn('order');

        return new CompletedEvent($order, new Marking([$to => 1]), new Transition($transition, $from, $to), $workflow);
    }

    private function guard(Order $order, string $transition): GuardEvent
    {
        $workflow = $this->createStub(WorkflowInterface::class);
        $workflow->method('getName')->willReturn('order');
        $event = new GuardEvent($order, new Marking([$order->getStatus() => 1]), new Transition($transition, $order->getStatus(), 'shipped'), $workflow);

        $this->subscriber->onGuard($event);

        return $event;
    }
}
