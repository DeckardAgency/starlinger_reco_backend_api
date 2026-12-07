<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\Order;
use App\Entity\TrackingEvent;
use App\Enum\TrackingStatus;
use App\Message\OrderTrackingChangedMessage;
use App\Repository\OrderRepository;
use App\Repository\TrackingEventRepository;
use App\Service\Carrier\CarrierException;
use App\Service\Carrier\Dto\TrackingEventDto;
use App\Service\Carrier\MyDhl\MyDhlClient;
use App\Service\TrackingService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Workflow\Marking;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * TrackingService::refreshOrder with the carrier, repositories, bus and workflow
 * replaced by test doubles.
 */
final class TrackingServiceTest extends TestCase
{
    /** @var TrackingEventDto[] what the carrier reports */
    private array $carrierEvents = [];
    /** @var string[] tracking numbers the carrier was asked for */
    private array $carrierCalls = [];
    private bool $carrierConfigured = true;
    /** @var string[] tracking numbers asked for by a caller who wants failures reported */
    private array $strictCalls = [];
    /** @var array<string, true> events already stored for the order */
    private array $existingKeys = [];
    /** @var list<?TrackingEvent> latest stored event, before and after the refresh */
    private array $latest = [null, null];
    /** @var TrackingEvent[] */
    private array $persisted = [];
    private int $flushes = 0;
    /** @var object[] */
    private array $dispatched = [];
    /** @var string[] transitions the workflow allows */
    private array $allowed = [];
    /** @var string[] */
    private array $asked = [];
    /** @var string[] */
    private array $applied = [];
    private TrackingService $service;

    protected function setUp(): void
    {
        $this->carrierEvents = $this->carrierCalls = $this->existingKeys = [];
        $this->carrierConfigured = true;
        $this->strictCalls = [];
        $this->latest = [null, null];
        $this->persisted = $this->dispatched = $this->allowed = $this->asked = $this->applied = [];
        $this->flushes = 0;

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(function (object $entity): void {
            $this->persisted[] = $entity;
        });
        $em->method('flush')->willReturnCallback(function (): void {
            ++$this->flushes;
        });

        $events = $this->createStub(TrackingEventRepository::class);
        $latestCalls = 0;
        $events->method('findLatestForOrder')->willReturnCallback(function () use (&$latestCalls) {
            return $this->latest[min($latestCalls++, 1)];
        });
        $events->method('findExistingEventKeys')->willReturnCallback(fn () => $this->existingKeys);

        $dhl = $this->createStub(MyDhlClient::class);
        $dhl->method('isConfigured')->willReturnCallback(fn () => $this->carrierConfigured);
        $dhl->method('fetchTrackingEvents')->willReturnCallback(function (string $number) {
            $this->carrierCalls[] = $number;

            return $this->carrierEvents;
        });

        $dhl->method('fetchTrackingEventsOrFail')->willReturnCallback(function (string $number) {
            $this->strictCalls[] = $number;

            throw new CarrierException('DHL returned HTTP 502');
        });

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            $this->dispatched[] = $message;

            return new Envelope($message);
        });

        $workflow = $this->createStub(WorkflowInterface::class);
        $workflow->method('can')->willReturnCallback(function (object $subject, string $transition): bool {
            $this->asked[] = $transition;

            return in_array($transition, $this->allowed, true);
        });
        $workflow->method('apply')->willReturnCallback(function (object $subject, string $transition): Marking {
            $this->applied[] = $transition;

            return new Marking();
        });

        $this->service = new TrackingService(
            $em,
            $events,
            $this->createStub(OrderRepository::class),
            $dhl,
            $bus,
            new NullLogger(),
            $workflow
        );
    }

    public function testOrderWithoutTrackingNumberIsSkipped(): void
    {
        foreach ([null, ''] as $number) {
            self::assertSame(0, $this->service->refreshOrder($this->order($number, 'dhl')));
        }
        self::assertSame([], $this->carrierCalls);
    }

    public function testOtherCarriersAreSkipped(): void
    {
        foreach (['ups', 'gls', '', null] as $carrier) {
            self::assertSame(0, $this->service->refreshOrder($this->order('0034', $carrier)));
        }
        self::assertSame([], $this->carrierCalls);
    }

    public function testCarrierWithoutCredentialsIsNotAsked(): void
    {
        $this->carrierConfigured = false;

        self::assertSame(0, $this->service->refreshOrder($this->order('0034', 'dhl')));
        self::assertSame(0, $this->service->refreshOrder($this->order('0034', 'dhl'), true));
        self::assertSame([], $this->carrierCalls);
        self::assertSame([], $this->strictCalls);
    }

    public function testStrictRefreshLetsACarrierFailureThrough(): void
    {
        try {
            $this->service->refreshOrder($this->order('0034', 'dhl'), true);
            self::fail('The carrier failure must reach the caller.');
        } catch (CarrierException $e) {
            self::assertSame('DHL returned HTTP 502', $e->getMessage());
        }

        self::assertSame(['0034'], $this->strictCalls);
        self::assertSame([], $this->carrierCalls, 'the lenient call is not used for a strict refresh');
        self::assertSame([], $this->persisted);
    }

    public function testCarrierNameIsCaseInsensitive(): void
    {
        $this->service->refreshOrder($this->order('0034', 'DHL'));
        $this->service->refreshOrder($this->order('0035', 'Dhl'));

        self::assertSame(['0034', '0035'], $this->carrierCalls);
    }

    public function testNoCarrierEventsStoresNothing(): void
    {
        self::assertSame(0, $this->service->refreshOrder($this->order('0034', 'dhl')));

        self::assertSame([], $this->persisted);
        self::assertSame(0, $this->flushes);
        self::assertSame([], $this->dispatched);
        self::assertSame([], $this->asked, 'the order status is left alone');
    }

    public function testNewEventsAreStoredOnceWithTheCarrierData(): void
    {
        $order = $this->order('0034', 'dhl');
        $this->carrierEvents = [
            new TrackingEventDto(TrackingStatus::CREATED, new \DateTimeImmutable('2026-03-01 06:15:00'), 'Label created', 'Linz'),
            new TrackingEventDto(TrackingStatus::IN_TRANSIT, new \DateTimeImmutable('2026-03-02 08:00:00'), 'On the road'),
            // The carrier repeats an event inside one response.
            new TrackingEventDto(TrackingStatus::IN_TRANSIT, new \DateTimeImmutable('2026-03-02 08:00:00'), 'On the road'),
            // Same status at another time is a different event.
            new TrackingEventDto(TrackingStatus::IN_TRANSIT, new \DateTime('2026-03-02 19:30:00'), 'Hub scan', 'Vienna'),
        ];
        // The first one is already stored from an earlier refresh.
        $this->existingKeys = ['created|2026-03-01 06:15:00' => true];
        $this->latest = [$this->storedEvent(1, 'created'), $this->storedEvent(3, 'in_transit')];

        self::assertSame(2, $this->service->refreshOrder($order));

        self::assertCount(2, $this->persisted);
        self::assertSame(1, $this->flushes, 'new events are flushed together');
        [$first, $second] = $this->persisted;
        self::assertSame($order, $first->getOrderRef());
        self::assertSame('in_transit', $first->getStatus());
        self::assertSame('2026-03-02 08:00:00', $first->getOccurredAt()->format('Y-m-d H:i:s'));
        self::assertSame('On the road', $first->getDescription());
        self::assertNull($first->getLocation());
        self::assertSame(TrackingEvent::SOURCE_DHL_API, $first->getSource());
        self::assertSame('2026-03-02 19:30:00', $second->getOccurredAt()->format('Y-m-d H:i:s'));
        self::assertSame('Vienna', $second->getLocation());
    }

    public function testStatusChangeDispatchesOneMessageNamingTheLatestEvent(): void
    {
        $this->carrierEvents = [new TrackingEventDto(TrackingStatus::IN_TRANSIT, new \DateTimeImmutable('2026-03-02 08:00:00'))];
        $this->latest = [$this->storedEvent(1, 'created'), $this->storedEvent(2, 'in_transit')];

        $this->service->refreshOrder($this->order('0034', 'dhl', 55));

        self::assertCount(1, $this->dispatched);
        self::assertInstanceOf(OrderTrackingChangedMessage::class, $this->dispatched[0]);
        self::assertSame(55, $this->dispatched[0]->orderId);
        self::assertSame(2, $this->dispatched[0]->eventId);
    }

    public function testFirstEventEverDispatchesAMessage(): void
    {
        $this->carrierEvents = [new TrackingEventDto(TrackingStatus::CREATED, new \DateTimeImmutable('2026-03-01 06:15:00'))];
        $this->latest = [null, $this->storedEvent(1, 'created')];

        $this->service->refreshOrder($this->order('0034', 'dhl'));

        self::assertCount(1, $this->dispatched);
    }

    public function testNewEventWithTheSameStatusDispatchesNothing(): void
    {
        $this->carrierEvents = [new TrackingEventDto(TrackingStatus::IN_TRANSIT, new \DateTimeImmutable('2026-03-02 19:30:00'))];
        $this->latest = [$this->storedEvent(2, 'in_transit'), $this->storedEvent(3, 'in_transit')];

        self::assertSame(1, $this->service->refreshOrder($this->order('0034', 'dhl')));

        self::assertSame([], $this->dispatched);
    }

    public function testKnownEventsOnlyStoreNothingButStillSyncTheOrderStatus(): void
    {
        $this->carrierEvents = [new TrackingEventDto(TrackingStatus::DELIVERED, new \DateTimeImmutable('2026-03-03 14:30:00'))];
        $this->existingKeys = ['delivered|2026-03-03 14:30:00' => true];
        $this->latest = [$this->storedEvent(4, 'delivered'), $this->storedEvent(4, 'delivered')];
        $this->allowed = ['deliver'];

        self::assertSame(0, $this->service->refreshOrder($this->order('0034', 'dhl')));

        self::assertSame([], $this->persisted);
        self::assertSame([], $this->dispatched);
        self::assertSame(['deliver'], $this->applied, 'a sync missed earlier is caught up');
        self::assertSame(1, $this->flushes);
    }

    /** @return iterable<string, array{string, string[], string[], string[]}> */
    public static function statusSync(): iterable
    {
        $toShipped = ['start_processing', 'ready_to_ship', 'ship'];
        $toDelivered = ['start_processing', 'ready_to_ship', 'ship', 'deliver'];

        // latest tracking status, transitions the workflow allows, transitions asked, transitions applied
        yield 'label created moves nothing' => ['created', $toDelivered, [], []];
        yield 'picked up walks a new order to shipped' => ['picked_up', $toShipped, $toShipped, $toShipped];
        yield 'in transit walks a new order to shipped' => ['in_transit', $toShipped, $toShipped, $toShipped];
        yield 'out for delivery ships an order that is ready' => ['out_for_delivery', ['ship'], $toShipped, ['ship']];
        yield 'in transit never delivers' => ['in_transit', ['deliver'], $toShipped, []];
        yield 'delivered walks a new order to delivered' => ['delivered', $toDelivered, $toDelivered, $toDelivered];
        yield 'delivered finishes a shipped order' => ['delivered', ['deliver'], $toDelivered, ['deliver']];
        yield 'delivered leaves an order waiting for payment' => ['delivered', [], $toDelivered, []];
        yield 'exception needs a human' => ['exception', $toDelivered, [], []];
        yield 'returned needs a human' => ['returned', $toDelivered, [], []];
        yield 'unknown stored status is ignored' => ['teleported', $toDelivered, [], []];
    }

    /**
     * @param string[] $allowed
     * @param string[] $expectedAsked
     * @param string[] $expectedApplied
     */
    #[DataProvider('statusSync')]
    public function testOrderStatusFollowsTheCarrier(string $latestStatus, array $allowed, array $expectedAsked, array $expectedApplied): void
    {
        $this->carrierEvents = [new TrackingEventDto(TrackingStatus::IN_TRANSIT, new \DateTimeImmutable('2026-03-02 08:00:00'))];
        $this->latest = [null, $this->storedEvent(9, $latestStatus)];
        $this->allowed = $allowed;

        $this->service->refreshOrder($this->order('0034', 'dhl'));

        self::assertSame($expectedAsked, $this->asked);
        self::assertSame($expectedApplied, $this->applied);
        // One flush for the new event, one more only when the order moved.
        self::assertSame($expectedApplied === [] ? 1 : 2, $this->flushes);
    }

    private function order(?string $trackingNumber, ?string $carrier, int $id = 1): Order
    {
        return (new Order())->setId($id)->setTrackingNumber($trackingNumber)->setTrackingCarrier($carrier);
    }

    private function storedEvent(int $id, string $status): TrackingEvent
    {
        $event = (new TrackingEvent())->setStatus($status);
        (new \ReflectionProperty(TrackingEvent::class, 'id'))->setValue($event, $id);

        return $event;
    }
}
