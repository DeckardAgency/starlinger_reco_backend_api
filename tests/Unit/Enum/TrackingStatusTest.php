<?php

declare(strict_types=1);

namespace App\Tests\Unit\Enum;

use App\Enum\TrackingStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TrackingStatusTest extends TestCase
{
    /** @return iterable<string, array{string, TrackingStatus}> */
    public static function dhlStatuses(): iterable
    {
        yield 'pre-transit' => ['pre-transit', TrackingStatus::CREATED];
        yield 'created' => ['created', TrackingStatus::CREATED];
        yield 'transit' => ['transit', TrackingStatus::IN_TRANSIT];
        yield 'in-transit' => ['in-transit', TrackingStatus::IN_TRANSIT];
        yield 'in_transit' => ['in_transit', TrackingStatus::IN_TRANSIT];
        yield 'delivered' => ['delivered', TrackingStatus::DELIVERED];
        yield 'failure' => ['failure', TrackingStatus::EXCEPTION];
        yield 'exception' => ['exception', TrackingStatus::EXCEPTION];
        yield 'upper case and padding' => ['  DELIVERED ', TrackingStatus::DELIVERED];
        yield 'mixed case' => ['Pre-Transit', TrackingStatus::CREATED];
        yield 'unknown falls back to in transit' => ['unknown', TrackingStatus::IN_TRANSIT];
        yield 'empty falls back to in transit' => ['', TrackingStatus::IN_TRANSIT];
    }

    #[DataProvider('dhlStatuses')]
    public function testFromDhlStatus(string $dhlStatus, TrackingStatus $expected): void
    {
        self::assertSame($expected, TrackingStatus::fromDhlStatus($dhlStatus));
    }

    public function testOnlyDeliveredAndReturnedAreFinal(): void
    {
        $final = array_values(array_filter(TrackingStatus::cases(), static fn (TrackingStatus $s) => $s->isFinal()));

        self::assertSame([TrackingStatus::DELIVERED, TrackingStatus::RETURNED], $final);
    }

    public function testEveryCaseHasItsOwnLabel(): void
    {
        $labels = array_map(static fn (TrackingStatus $s) => $s->label(), TrackingStatus::cases());

        self::assertSame(
            ['Label created', 'Picked up', 'In transit', 'Out for delivery', 'Delivered', 'Exception', 'Returned'],
            $labels
        );
    }

    public function testStoredValues(): void
    {
        self::assertSame(
            ['created', 'picked_up', 'in_transit', 'out_for_delivery', 'delivered', 'exception', 'returned'],
            array_column(TrackingStatus::cases(), 'value')
        );
    }
}
