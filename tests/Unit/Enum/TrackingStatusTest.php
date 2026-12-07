<?php

declare(strict_types=1);

namespace App\Tests\Unit\Enum;

use App\Enum\TrackingStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TrackingStatusTest extends TestCase
{
    /** @return iterable<string, array{string, ?string, TrackingStatus}> */
    public static function expressEvents(): iterable
    {
        yield 'picked up' => ['PU', 'Shipment picked up', TrackingStatus::PICKED_UP];
        yield 'lowercase code' => ['pu', null, TrackingStatus::PICKED_UP];
        yield 'code with padding' => [' ok ', null, TrackingStatus::DELIVERED];
        yield 'processed at facility' => ['PL', 'Processed at DHL facility', TrackingStatus::IN_TRANSIT];
        yield 'departed' => ['DF', 'Departed Facility in VIENNA', TrackingStatus::IN_TRANSIT];
        yield 'customs released' => ['CR', 'Clearance processing complete', TrackingStatus::IN_TRANSIT];
        yield 'with courier' => ['WC', 'Shipment is out with courier for delivery', TrackingStatus::OUT_FOR_DELIVERY];
        yield 'delivered' => ['OK', 'Delivered - Signed for by: J.DOE', TrackingStatus::DELIVERED];
        yield 'returned' => ['RT', 'Shipment returned to shipper', TrackingStatus::RETURNED];
        yield 'not home' => ['NH', 'Recipient not home', TrackingStatus::EXCEPTION];
        yield 'clearance delay' => ['CD', 'Clearance delay', TrackingStatus::EXCEPTION];
        yield 'information received' => ['SM', 'Shipment information received', TrackingStatus::CREATED];
        // A known code wins over what the description says.
        yield 'known code, misleading text' => ['PL', 'Delivered to the sorting hub', TrackingStatus::IN_TRANSIT];
        // Unknown codes fall back to the description.
        yield 'unknown code, delivered text' => ['ZZ', 'Delivered to reception', TrackingStatus::DELIVERED];
        yield 'unknown code, not delivered text' => ['ZZ', 'Not delivered, recipient refused', TrackingStatus::EXCEPTION];
        yield 'unknown code, courier text' => ['ZZ', 'Out for delivery', TrackingStatus::OUT_FOR_DELIVERY];
        yield 'unknown code, picked up text' => ['ZZ', 'Shipment picked up', TrackingStatus::PICKED_UP];
        yield 'unknown code, returned text' => ['ZZ', 'Returned to shipper', TrackingStatus::RETURNED];
        yield 'unknown code, label text' => ['ZZ', 'Label created', TrackingStatus::CREATED];
        yield 'unknown code, on hold text' => ['ZZ', 'Shipment on hold', TrackingStatus::EXCEPTION];
        yield 'unknown code, no text' => ['ZZ', null, TrackingStatus::IN_TRANSIT];
        yield 'empty code, no text' => ['', null, TrackingStatus::IN_TRANSIT];
    }

    #[DataProvider('expressEvents')]
    public function testDhlExpressCheckpointMapping(string $typeCode, ?string $description, TrackingStatus $expected): void
    {
        self::assertSame($expected, TrackingStatus::fromDhlExpressEvent($typeCode, $description));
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
        $expected = ['created', 'picked_up', 'in_transit', 'out_for_delivery', 'delivered', 'exception', 'returned'];

        self::assertSame($expected, array_column(TrackingStatus::cases(), 'value'));
        self::assertSame($expected, TrackingStatus::values());
    }
}
