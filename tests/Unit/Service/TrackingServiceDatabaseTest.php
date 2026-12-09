<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\Order;
use App\Entity\TrackingEvent;
use App\Entity\User;
use App\Message\OrderTrackingChangedMessage;
use App\Repository\OrderRepository;
use App\Repository\TrackingEventRepository;
use App\Service\Carrier\MyDhl\MyDhlClient;
use App\Service\TrackingService;
use App\Tests\Integration\Repository\DatabaseTestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Workflow\MarkingStore\MethodMarkingStore;
use Symfony\Component\Workflow\StateMachine;

/**
 * TrackingService against real rows, with the carrier answered by a mock HTTP
 * client. The order state machine is the configured one, rebuilt without an event
 * dispatcher so no notification is queued. The carrier mock only knows this test's
 * tracking numbers; any other order in the shared database gets "no shipment".
 */
final class TrackingServiceDatabaseTest extends DatabaseTestCase
{
    protected const TAG = 'TSD';

    /** @var array<string, string> tracking number => carrier response body */
    private array $carrier = [];
    /** @var array<string, string> tag => waybill number used by this test */
    private array $numbers = [];
    /** @var string[] tracking numbers requested from the carrier */
    private array $requested = [];
    /** @var object[] */
    private array $dispatched = [];
    private TrackingService $service;
    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->carrier = $this->requested = $this->dispatched = $this->numbers = [];
        $this->customer = $this->makeUser('customer', $this->makeClient('C'));

        $http = new MockHttpClient(function (string $method, string $url): MockResponse {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $number = (string) ($query['shipmentTrackingNumber'] ?? '');
            $this->requested[] = $number;

            return new MockResponse($this->carrier[$number] ?? '{"shipments":[]}');
        });
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            $this->dispatched[] = $message;

            return new Envelope($message);
        });
        $configured = self::getContainer()->get('state_machine.order');

        $this->service = new TrackingService(
            $this->em,
            self::getContainer()->get(TrackingEventRepository::class),
            self::getContainer()->get(OrderRepository::class),
            new MyDhlClient($http, new NullLogger(), 'https://dhl.example.test/', 'apiuser', 'secret', '170600864'),
            $bus,
            new NullLogger(),
            new StateMachine($configured->getDefinition(), new MethodMarkingStore(true, 'status'), null, 'order')
        );
    }

    public function testRefreshStoresCarrierEventsOnceAndMovesTheOrderToShipped(): void
    {
        $order = $this->makeTrackedOrder('T1', Order::STATUS_NEW);
        $this->carrier[$this->number('T1')] = $this->shipment([
            ['2026-03-02T08:00:00+00:00', 'PL', 'On the road', 'Linz'],
            ['2026-03-01T06:15:00+00:00', 'SM', 'Label created', null],
        ]);

        self::assertSame(2, $this->service->refreshOrder($order));

        self::assertSame(
            [['in_transit', '2026-03-02 08:00:00', 'On the road', 'Linz', 'dhl_api'], ['created', '2026-03-01 06:15:00', 'Label created', null, 'dhl_api']],
            $this->storedEvents($order)
        );
        self::assertSame(Order::STATUS_SHIPPED, $this->storedStatus($order), 'a moving parcel means the order is shipped');
        self::assertCount(1, $this->dispatched);
        self::assertInstanceOf(OrderTrackingChangedMessage::class, $this->dispatched[0]);
        self::assertSame($order->getId(), $this->dispatched[0]->orderId);

        // The carrier repeats its whole history on every poll.
        self::assertSame(0, $this->service->refreshOrder($order));
        self::assertCount(2, $this->storedEvents($order));
        self::assertCount(1, $this->dispatched, 'no second notification');
    }

    public function testDeliveredParcelDeliversTheOrderAndLaterEventsAreAppended(): void
    {
        $order = $this->makeTrackedOrder('T1', Order::STATUS_READY_FOR_SHIPMENT);
        $this->carrier[$this->number('T1')] = $this->shipment([['2026-03-02T08:00:00+00:00', 'PL', null, null]]);
        self::assertSame(1, $this->service->refreshOrder($order));
        self::assertSame(Order::STATUS_SHIPPED, $this->storedStatus($order));

        $this->carrier[$this->number('T1')] = $this->shipment([
            ['2026-03-03T14:30:00+00:00', 'OK', 'Delivered', 'Vienna'],
            ['2026-03-02T08:00:00+00:00', 'PL', null, null],
        ]);
        self::assertSame(1, $this->service->refreshOrder($order));

        self::assertSame(['delivered', 'in_transit'], array_column($this->storedEvents($order), 0));
        self::assertSame(Order::STATUS_DELIVERED, $this->storedStatus($order));
        self::assertCount(2, $this->dispatched, 'one notification per status change');
    }

    public function testCarrierProblemLeavesTheOrderStatusForAHuman(): void
    {
        $order = $this->makeTrackedOrder('T1', Order::STATUS_SHIPPED);
        $this->carrier[$this->number('T1')] = $this->shipment([['2026-03-02T08:00:00+00:00', 'ND', 'Address unknown', null]]);

        self::assertSame(1, $this->service->refreshOrder($order));

        self::assertSame(['exception'], array_column($this->storedEvents($order), 0));
        self::assertSame(Order::STATUS_SHIPPED, $this->storedStatus($order));
    }

    public function testOrderWaitingForPaymentIsNotMovedByTheCarrier(): void
    {
        $order = $this->makeTrackedOrder('T1', Order::STATUS_WAITING_FOR_PAYMENT);
        $this->carrier[$this->number('T1')] = $this->shipment([['2026-03-03T14:30:00+00:00', 'OK', null, null]]);

        self::assertSame(1, $this->service->refreshOrder($order));

        self::assertSame(Order::STATUS_WAITING_FOR_PAYMENT, $this->storedStatus($order));
    }

    public function testAnOrderPaidInAdvanceIsShippedAndDeliveredByItsParcelAndStaysPaid(): void
    {
        $order = $this->makeTrackedOrder('T1', Order::STATUS_PAID);
        $order->setPaidAt(new \DateTime('2026-03-01 10:00:00'));
        $this->em->flush();
        $this->carrier[$this->number('T1')] = $this->shipment([['2026-03-02T08:00:00+00:00', 'PL', null, null]]);

        $this->service->refreshOrder($order);
        self::assertSame(Order::STATUS_SHIPPED, $this->storedStatus($order));

        $this->carrier[$this->number('T1')] = $this->shipment([
            ['2026-03-03T14:30:00+00:00', 'OK', null, null],
            ['2026-03-02T08:00:00+00:00', 'PL', null, null],
        ]);
        $this->service->refreshOrder($order);

        self::assertSame(Order::STATUS_DELIVERED, $this->storedStatus($order));
        self::assertSame('2026-03-01 10:00:00', $this->storedPaidAt($order), 'the payment stays recorded');
    }

    public function testAnOrderPaidWhileItsParcelTravelsIsDeliveredWithoutGoingThroughShippingAgain(): void
    {
        $order = $this->makeTrackedOrder('T1', Order::STATUS_PAID);
        $order->setDispatchedAt(new \DateTime('2026-03-01 16:00:00'))->setPaidAt(new \DateTime('2026-03-02 10:00:00'));
        $this->em->flush();
        $this->carrier[$this->number('T1')] = $this->shipment([['2026-03-02T08:00:00+00:00', 'PL', null, null]]);

        $this->service->refreshOrder($order);
        self::assertSame(Order::STATUS_PAID, $this->storedStatus($order), 'already shipped: a moving parcel changes nothing');

        $this->carrier[$this->number('T1')] = $this->shipment([
            ['2026-03-03T14:30:00+00:00', 'OK', null, null],
            ['2026-03-02T08:00:00+00:00', 'PL', null, null],
        ]);
        $this->service->refreshOrder($order);

        self::assertSame(Order::STATUS_DELIVERED, $this->storedStatus($order));
        self::assertSame('2026-03-02 10:00:00', $this->storedPaidAt($order), 'the payment stays recorded');
    }

    public function testEventsWithATimezoneOffsetAreNotStoredAgainOnTheNextPoll(): void
    {
        $order = $this->makeTrackedOrder('T1', Order::STATUS_SHIPPED);
        $this->carrier[$this->number('T1')] = $this->shipment([['2026-03-02T09:00:00+01:00', 'PL', 'On the road', null]]);

        self::assertSame(1, $this->service->refreshOrder($order));
        $again = $this->service->refreshOrder($order);

        self::assertCount(1, $this->storedEvents($order));
    }

    public function testBatchRefreshPollsOnlyOpenTrackedOrders(): void
    {
        $open = $this->makeTrackedOrder('OPEN', Order::STATUS_NEW);
        $moving = $this->makeTrackedOrder('MOVING', Order::STATUS_SHIPPED);
        $this->makeEvent($moving, 'in_transit', '2026-03-02 08:00:00');
        $arrived = $this->makeTrackedOrder('ARRIVED', Order::STATUS_SHIPPED);
        $this->makeEvent($arrived, 'delivered', '2026-03-03 14:30:00');
        $returned = $this->makeTrackedOrder('RETURNED', Order::STATUS_SHIPPED);
        $this->makeEvent($returned, 'returned', '2026-03-03 14:30:00');
        // Payment registered or awaited while the parcel travels: still polled.
        $paid = $this->makeTrackedOrder('PAID', Order::STATUS_PAID);
        $waiting = $this->makeTrackedOrder('WAITING', Order::STATUS_WAITING_FOR_PAYMENT);
        $closed = [];
        foreach ([Order::STATUS_DRAFT, Order::STATUS_DELIVERED, Order::STATUS_CANCELED, Order::STATUS_REVERSAL] as $status) {
            $closed[] = $this->makeTrackedOrder('CLOSED-' . $status, $status);
        }
        $otherCarrier = $this->makeTrackedOrder('UPS', Order::STATUS_NEW, 'ups');
        $untracked = $this->makeOrder($this->customer);
        $blank = $this->makeTrackedOrder('', Order::STATUS_NEW);
        $blank->setTrackingNumber('');
        $this->em->flush();

        $this->carrier[$this->number('OPEN')] = $this->shipment([['2026-03-01T06:15:00+00:00', 'SM', null, null]]);
        $this->carrier[$this->number('MOVING')] = $this->shipment([
            ['2026-03-03T14:30:00+00:00', 'OK', null, null],
            ['2026-03-02T08:00:00+00:00', 'PL', null, null],
        ]);
        $this->carrier[$this->number('PAID')] = $this->shipment([['2026-03-02T08:00:00+00:00', 'PL', null, null]]);
        $this->carrier[$this->number('WAITING')] = $this->shipment([['2026-03-03T14:30:00+00:00', 'OK', null, null]]);

        $result = $this->service->refreshAllPending();

        $mine = array_values(array_filter($this->requested, fn (string $n) => in_array($n, $this->numbers, true)));
        sort($mine);
        $expected = [$this->number('MOVING'), $this->number('OPEN'), $this->number('PAID'), $this->number('WAITING')];
        sort($expected);
        self::assertSame($expected, $mine, 'only open DHL orders are polled');
        self::assertSame(4, $result['created'], 'one new event each for the four open orders');
        self::assertSame(0, $result['errors']);
        self::assertGreaterThanOrEqual(5, $result['processed'], 'the four DHL orders and the one of another carrier');

        self::assertSame(Order::STATUS_NEW, $this->storedStatus($open), 'a label alone moves nothing');
        self::assertSame(Order::STATUS_DELIVERED, $this->storedStatus($moving));
        self::assertSame(Order::STATUS_SHIPPED, $this->storedStatus($paid), 'paid in advance: shipped on pickup');
        self::assertSame(Order::STATUS_WAITING_FOR_PAYMENT, $this->storedStatus($waiting), 'payment stays a human call');
        self::assertCount(1, $this->storedEvents($waiting), 'but its parcel is tracked');
        self::assertSame([], $this->storedEvents($otherCarrier));
        self::assertSame([], $this->storedEvents($untracked));
        self::assertCount(1, $this->storedEvents($arrived));
        self::assertCount(1, $this->storedEvents($returned));
        foreach ($closed as $order) {
            self::assertSame([], $this->storedEvents($order), $order->getStatus());
        }
    }

    public function testOneFailingOrderDoesNotStopTheBatch(): void
    {
        $broken = $this->makeTrackedOrder('BROKEN', Order::STATUS_NEW);
        $fine = $this->makeTrackedOrder('FINE', Order::STATUS_NEW);
        $this->carrier[$this->number('BROKEN')] = '<html>Bad Gateway</html>';
        $this->carrier[$this->number('FINE')] = $this->shipment([['2026-03-02T08:00:00+00:00', 'PL', null, null]]);

        $result = $this->service->refreshAllPending();

        self::assertSame(1, $result['created']);
        self::assertLessThanOrEqual(1, $result['errors']);
        self::assertSame([], $this->storedEvents($broken));
        self::assertCount(1, $this->storedEvents($fine));
        self::assertSame(Order::STATUS_SHIPPED, $this->storedStatus($fine));
    }

    /** A waybill number of this test: MyDHL is only asked for 10-digit Express numbers. */
    private function number(string $tag): string
    {
        return $this->numbers[$tag] ??= (string) random_int(1_000_000_000, 9_999_999_999);
    }

    private function makeTrackedOrder(string $tag, string $status, string $carrier = 'dhl'): Order
    {
        $order = $this->makeOrder($this->customer, $status);
        $order->setTrackingNumber($this->number($tag))->setTrackingCarrier($carrier);
        $this->em->flush();

        return $order;
    }

    private function makeEvent(Order $order, string $status, string $occurredAt): void
    {
        $event = (new TrackingEvent())
            ->setOrderRef($order)
            ->setStatus($status)
            ->setOccurredAt(new \DateTime($occurredAt))
            ->setSource(TrackingEvent::SOURCE_DHL_API);
        $this->em->persist($event);
        $this->em->flush();
    }

    /** @param list<array{string, string, ?string, ?string}> $events newest first: timestamp, DHL checkpoint code, description, service area */
    private function shipment(array $events): string
    {
        return json_encode(['shipments' => [['events' => array_map(static function (array $e): array {
            $at = new \DateTimeImmutable($e[0]);

            return array_filter([
                'date' => $at->format('Y-m-d'),
                'time' => $at->format('H:i:s'),
                'GMTOffset' => $at->format('P'),
                'typeCode' => $e[1],
                'description' => $e[2],
                'serviceArea' => $e[3] !== null ? [['description' => $e[3]]] : null,
            ], static fn ($v) => $v !== null);
        }, $events)]]], JSON_THROW_ON_ERROR);
    }

    /** @return list<array{string, string, ?string, ?string, string}> newest first, read straight from the database */
    private function storedEvents(Order $order): array
    {
        return array_map('array_values', $this->em->getConnection()->fetchAllAssociative(
            "SELECT status, DATE_FORMAT(occurred_at, '%Y-%m-%d %H:%i:%s') occurred, description, location, source
             FROM tracking_event WHERE order_ref_id = :id ORDER BY occurred_at DESC, id DESC",
            ['id' => $order->getId()]
        ));
    }

    private function storedStatus(Order $order): string
    {
        return (string) $this->em->getConnection()->fetchOne('SELECT status FROM `order` WHERE id = :id', ['id' => $order->getId()]);
    }

    private function storedPaidAt(Order $order): ?string
    {
        $paidAt = $this->em->getConnection()->fetchOne(
            "SELECT DATE_FORMAT(paid_at, '%Y-%m-%d %H:%i:%s') FROM `order` WHERE id = :id",
            ['id' => $order->getId()]
        );

        return $paidAt === false ? null : $paidAt;
    }
}
