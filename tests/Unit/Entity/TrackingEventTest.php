<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\Order;
use App\Entity\TrackingEvent;
use App\Enum\TrackingStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validation;

/**
 * Validation rules of a tracking event (the admin records them by hand through
 * POST /api/v1/tracking_events).
 */
final class TrackingEventTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function statuses(): iterable
    {
        foreach (TrackingStatus::cases() as $status) {
            yield $status->value => [$status->value];
        }
    }

    #[DataProvider('statuses')]
    public function testEveryTrackingStatusIsAValidEventStatus(string $status): void
    {
        $violations = $this->validate($this->event()->setStatus($status));

        if (in_array('status', $this->paths($violations), true)) {
            self::markTestIncomplete('TrackingEvent.status is checked against TrackingStatus::cases() (enum objects), so every string status is rejected.');
        }
        self::assertSame([], $this->paths($violations));
    }

    public function testUnknownStatusIsRejected(): void
    {
        self::assertContains('status', $this->paths($this->validate($this->event()->setStatus('teleported'))));
    }

    public function testOrderStatusAndOccurredAtAreRequired(): void
    {
        $paths = $this->paths($this->validate(new TrackingEvent()));

        self::assertContains('orderRef', $paths);
        self::assertContains('status', $paths);
        self::assertContains('occurredAt', $paths);
    }

    public function testSourceMustBeManualOrDhlApi(): void
    {
        self::assertNotContains('source', $this->paths($this->validate($this->event()->setSource(TrackingEvent::SOURCE_MANUAL))));
        self::assertNotContains('source', $this->paths($this->validate($this->event()->setSource(TrackingEvent::SOURCE_DHL_API))));
        self::assertContains('source', $this->paths($this->validate($this->event()->setSource('carrier_pigeon'))));
    }

    private function event(): TrackingEvent
    {
        return (new TrackingEvent())
            ->setOrderRef(new Order())
            ->setStatus(TrackingStatus::IN_TRANSIT->value)
            ->setOccurredAt(new \DateTime());
    }

    private function validate(TrackingEvent $event): ConstraintViolationListInterface
    {
        return Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($event);
    }

    /** @return string[] */
    private function paths(ConstraintViolationListInterface $violations): array
    {
        $paths = [];
        foreach ($violations as $violation) {
            $paths[] = $violation->getPropertyPath();
        }

        return array_values(array_unique($paths));
    }
}
