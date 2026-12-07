<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Country;
use App\Entity\DeliveryType;
use App\Service\DeliveryCostCalculator;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The delivery charge is calculated like the old webshop does it: product
 * weight x the delivery type's gross factor, zone tier + step price, x fuel
 * surcharge, + packaging, rounded up to a whole euro. The price rows below are
 * production's (DHL, zone 3, April 2025 fuel surcharge), and the first two
 * cases are real orders the old shop charged 98 and 54 for.
 */
final class DeliveryCostCalculatorTest extends KernelTestCase
{
    private Connection $conn;
    private EntityManagerInterface $em;
    private DeliveryCostCalculator $calculator;
    private string $suffix;

    private int $dhlId;
    private int $plainId;
    private int $noFactorId;
    private int $countryId;
    private int $noTierCountryId;
    private int $noZoneCountryId;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->conn = $this->em->getConnection();
        $this->calculator = self::getContainer()->get(DeliveryCostCalculator::class);
        $this->suffix = bin2hex(random_bytes(4));
        $now = date('Y-m-d H:i:s');
        $stamps = ['created_at' => $now, 'updated_at' => $now];

        $this->dhlId = $this->insert('delivery_type', ['name' => 'DHL calc ' . $this->suffix, 'gross_factor' => '1.2000'] + $stamps);
        // Gross factor 1: the size is the product weight, for testing tier edges directly
        $this->plainId = $this->insert('delivery_type', ['name' => 'Plain calc ' . $this->suffix, 'gross_factor' => '1.0000'] + $stamps);
        // No gross factor at all: the old shop counts the size as 0
        $this->noFactorId = $this->insert('delivery_type', ['name' => 'No factor calc ' . $this->suffix] + $stamps);

        $taxTypeId = $this->insert('tax_type', ['name' => 'Calc VAT ' . $this->suffix, 'percent' => '20.00'] + $stamps);
        $this->countryId = $this->country('zone 3', 3, $taxTypeId);
        $this->noTierCountryId = $this->country('zone 8', 8, $taxTypeId);
        $this->noZoneCountryId = $this->country('no zone', null, $taxTypeId);

        // size_from, size_to, price_base, price_base_step, step_starts_at, for_every_next_size
        $tiers = [
            ['0.0000', '2.5000', '27.53', null, '0.0000', '0.0000'],
            ['2.5000', '5.0000', '30.13', '2.60', '3.0000', '0.5000'],
            ['5.0000', '10.0000', '42.66', '2.13', '5.5000', '0.5000'],
            // production's zone 1 row for 30-70 kg
            ['30.0000', '70.0000', '117.29', '1.14', '30.5000', '0.5000'],
        ];
        foreach ([$this->dhlId, $this->plainId] as $deliveryTypeId) {
            foreach ($tiers as [$from, $to, $base, $step, $startsAt, $every]) {
                $this->insert('delivery_price', [
                    'name' => 'calc ' . $this->suffix,
                    'delivery_type_id' => $deliveryTypeId,
                    'dhl_zone' => 3,
                    'size_from' => $from,
                    'size_to' => $to,
                    'price_base' => $base,
                    'price_base_step' => $step,
                    'step_starts_at' => $startsAt,
                    'for_every_next_size' => $every,
                ] + $stamps);
            }
            $this->insert('fuel_surcharge', [
                'name' => 'calc ' . $this->suffix,
                'delivery_type_id' => $deliveryTypeId,
                'date' => '2025-04-01',
                'fuel_surcharge' => '1.5325',
            ] + $stamps);
        }

        $packaging = [
            ['0.0000', '1.0001', '8'], ['1.0001', '3.0001', '11'], ['3.0001', '5.0001', '15'], ['5.0001', '10.0001', '19'],
            ['10.0001', '20.0001', '30'], ['20.0001', '30.0001', '40'], ['30.0001', '40.0001', '51'],
        ];
        foreach ($packaging as [$from, $to, $price]) {
            $this->insert('packaging_price', ['name' => 'calc ' . $this->suffix, 'size_from' => $from, 'size_to' => $to, 'price_base' => $price] + $stamps);
        }
    }

    protected function tearDown(): void
    {
        try {
            $name = ['n' => '%' . $this->suffix];
            $this->conn->executeStatement('DELETE FROM packaging_price WHERE name LIKE :n', $name);
            $this->conn->executeStatement('DELETE FROM fuel_surcharge WHERE name LIKE :n', $name);
            $this->conn->executeStatement('DELETE FROM delivery_price WHERE name LIKE :n', $name);
            $this->conn->executeStatement('DELETE FROM country WHERE name LIKE :n', $name);
            $this->conn->executeStatement('DELETE FROM tax_type WHERE name LIKE :n', $name);
            $this->conn->executeStatement('DELETE FROM delivery_type WHERE name LIKE :n', $name);
        } finally {
            parent::tearDown();
        }
    }

    /**
     * @return iterable<string, array{float, float}> product weight in kg => charge
     */
    public static function oldShopCharges(): iterable
    {
        // 6 kg x 1.2 = 7.2 kg: 42.66 + 4 x 2.13 = 51.18, x 1.5325 + 19 = 97.43
        yield 'order 4000060: 2000 knives of 0.003 kg' => [6.0, 98.0];
        // 1.6 kg x 1.2 = 1.92 kg: 27.53 x 1.5325 + 11 = 53.19
        yield 'order 4000061: 100 knives of 0.016 kg' => [1.6, 54.0];
        // 2.5 kg x 1.2 = 3.0 kg, second tier (bare weight would still be the first): 30.13 x 1.5325 + 11 = 57.17
        yield 'the packed weight picks the tier, not the product weight' => [2.5, 58.0];
    }

    #[DataProvider('oldShopCharges')]
    public function testItChargesWhatTheOldShopCharges(float $weight, float $expected): void
    {
        $result = $this->calculate($this->countryId, $weight, $this->dhlId);

        self::assertSame($expected, $result['totalShippingCost']);
        self::assertSame($weight, $result['weight']);
        self::assertEqualsWithDelta($weight * 1.2, $result['chargeableWeight'], 0.000001);
    }

    public function testACartWithoutWeightPaysPackagingOnly(): void
    {
        $result = $this->calculate($this->countryId, 0.0, $this->dhlId);

        self::assertSame(0.0, $result['deliveryCost']);
        self::assertSame(8.0, $result['packagingCost']);
        self::assertSame(8.0, $result['totalShippingCost']);
        self::assertArrayNotHasKey('message', $result);
    }

    public function testADeliveryTypeWithoutAGrossFactorPaysPackagingOnly(): void
    {
        // Old shop: size = weight x 0, so no tier and the smallest packaging band
        $result = $this->calculate($this->countryId, 1.92, $this->noFactorId);

        self::assertSame(0.0, $result['chargeableWeight']);
        self::assertSame(0.0, $result['deliveryCost']);
        self::assertSame(8.0, $result['totalShippingCost']);
    }

    public function testAWeightJustBelowAStepEdgeInFloatingPointGetsNoExtraStep(): void
    {
        // 25.425 kg x 1.2 is 30.509999999999998 in floating point, just below the
        // first step at 30.51 kg. The old shop counts on that unrounded value: no
        // step, 117.29 x 1.5325 + 51 packaging = 230.75 -> 231 (one step more would be 233).
        $result = $this->calculate($this->countryId, 25.425, $this->dhlId);

        self::assertSame(117.29, $result['deliveryCost']);
        self::assertSame(51.0, $result['packagingCost']);
        self::assertSame(231.0, $result['totalShippingCost']);
    }

    /**
     * @return iterable<string, array{float, float}> chargeable weight => transport price before fuel
     */
    public static function tierEdges(): iterable
    {
        yield 'a tier includes its upper edge' => [2.5, 27.53];
        yield 'just above the edge is the next tier' => [2.51, 30.13];
        yield 'steps start 0.01 kg above (start - step size): not yet' => [3.005, 30.13];
        yield 'first step from 3.01 kg' => [3.01, 32.73];
        yield 'second step from 3.51 kg' => [3.51, 35.33];
        yield 'no step below its start' => [5.005, 42.66];
    }

    #[DataProvider('tierEdges')]
    public function testTiersAndStepsFollowTheOldShopsRules(float $chargeableWeight, float $expectedTransport): void
    {
        $result = $this->calculate($this->countryId, $chargeableWeight, $this->plainId);

        self::assertSame($expectedTransport, $result['deliveryCost']);
    }

    public function testPackagingTiersStartAtTheirLowerEdge(): void
    {
        self::assertSame(8.0, $this->calculate($this->countryId, 1.0, $this->plainId)['packagingCost']);
        self::assertSame(11.0, $this->calculate($this->countryId, 1.0001, $this->plainId)['packagingCost']);
    }

    public function testMissingPriceDataStillChargesPackagingLikeTheOldShop(): void
    {
        // 2 kg x 1.2 = 2.4 kg: no transport price, packaging band 1.0001-3.0001 = 11
        $noTier = $this->calculate($this->noTierCountryId, 2.0, $this->dhlId);
        self::assertSame(0.0, $noTier['deliveryCost']);
        self::assertSame(11.0, $noTier['totalShippingCost']);
        self::assertSame('No price found for this weight and zone', $noTier['message']);

        $noZone = $this->calculate($this->noZoneCountryId, 2.0, $this->dhlId);
        self::assertSame(0.0, $noZone['deliveryCost']);
        self::assertSame(11.0, $noZone['totalShippingCost']);
        self::assertSame('No DHL zone configured for this country', $noZone['message']);
    }

    public function testTheNewestFuelSurchargeAppliesEvenBeforeItsDate(): void
    {
        // Entered ahead for next month, for another delivery type: the old shop charges it already.
        $this->insert('fuel_surcharge', [
            'name' => 'calc next ' . $this->suffix,
            'delivery_type_id' => $this->plainId,
            'date' => date('Y-m-d', strtotime('+7 days')),
            'fuel_surcharge' => '1.6000',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        // order 4000061 again: 27.53 x 1.6 + 11 = 55.05 -> 56
        $result = $this->calculate($this->countryId, 1.6, $this->dhlId);

        self::assertSame(1.6, $result['fuelSurchargeMultiplier']);
        self::assertSame(56.0, $result['totalShippingCost']);
    }

    /**
     * @return array<string, mixed>
     */
    private function calculate(int $countryId, float $weight, int $deliveryTypeId): array
    {
        return $this->calculator->calculate(
            $this->em->find(Country::class, $countryId),
            $weight,
            $this->em->find(DeliveryType::class, $deliveryTypeId),
        );
    }

    private function country(string $label, ?int $dhlZone, int $taxTypeId): int
    {
        // Country codes are two unique characters; retry on the rare clash with existing rows.
        for ($try = 0; $try < 20; ++$try) {
            $code = chr(random_int(65, 90)) . random_int(0, 9);
            if (!$this->conn->fetchOne('SELECT 1 FROM country WHERE code = ?', [$code])) {
                return $this->insert('country', [
                    'name' => 'Calc ' . $label . ' ' . $this->suffix,
                    'code' => $code,
                    'dhl_zone' => $dhlZone,
                    'tax_type_id' => $taxTypeId,
                    'created_at' => date('Y-m-d H:i:s'),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            }
        }

        self::fail('No free country code for the test.');
    }

    /**
     * @param array<string, mixed> $row
     */
    private function insert(string $table, array $row): int
    {
        $this->conn->insert($table, $row);

        return (int) $this->conn->lastInsertId();
    }
}
