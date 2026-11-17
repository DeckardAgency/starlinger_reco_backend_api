<?php

namespace App\Service\Carrier\Dto;

use App\Enum\TrackingStatus;

/**
 * Transport-only DTO for tracking events fetched from carrier APIs.
 * Mapped to TrackingEvent entities by TrackingService.
 */
final class TrackingEventDto
{
    /** Always UTC, whatever offset the carrier sent: events are stored and compared in UTC. */
    public readonly \DateTimeImmutable $occurredAt;

    public function __construct(
        public readonly TrackingStatus $status,
        \DateTimeInterface $occurredAt,
        public readonly ?string $description = null,
        public readonly ?string $location = null,
    ) {
        $this->occurredAt = \DateTimeImmutable::createFromInterface($occurredAt)->setTimezone(new \DateTimeZone('UTC'));
    }
}
