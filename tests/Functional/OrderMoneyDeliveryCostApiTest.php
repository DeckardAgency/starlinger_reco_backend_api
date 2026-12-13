<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Country;
use App\Entity\DeliveryPrice;
use App\Entity\DeliveryType;
use App\Entity\FuelSurcharge;
use App\Entity\Order;
use App\Entity\PackagingPrice;
use App\Entity\User;
use App\Service\DeliveryCostCalculator;
use App\Service\Erp\ErpClient;
use App\Service\Erp\ErpOrderPayloadBuilder;
use App\Service\Erp\ErpOrderSender;
use App\Service\Vat;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * GET /api/v1/delivery-cost/calculate: price by DHL zone of the country and the
 * chargeable weight (weight x the delivery type's gross factor), the band's step
 * price, the latest fuel surcharge of the delivery type and packaging by weight.
 * The total is rounded up to a whole euro, like the old webshop charged it.
 *
 * The country gets a zone number no other row uses and every request names the
 * test's own delivery type, so rows already in the database cannot match.
 */
final class OrderMoneyDeliveryCostApiTest extends WebTestCase
{
    use OrderLifecycleFixtures;

    private const URL = '/api/v1/delivery-cost/calculate';

    private User $customer;
    private Country $country;
    private Country $countryWithoutZone;
    private DeliveryType $withFuel;
    private DeliveryType $withoutFuel;
    private DeliveryType $packed;
    private DeliveryType $lightOnly;
    private int $zone;

    protected function setUp(): void
    {
        $this->bootFixtures('omd');

        $this->customer = $this->makeUser('customer', ['ROLE_CLIENT'], $this->makeClient('CO'));
        $this->zone = random_int(1_000_000, 2_000_000_000);
        $this->country = $this->makeCountry('ZONED', '20.00', $this->zone);
        $this->countryWithoutZone = $this->makeCountry('NOZONE', '20.00', null);

        // Gross factor 1: the size is the product weight. (Without a gross factor
        // the old shop counts the size as 0 and charges packaging only.)
        $this->withFuel = $this->makeDeliveryType('Express')->setGrossFactor('1.0000');
        $this->withoutFuel = $this->makeDeliveryType('Economy')->setGrossFactor('1.0000');

        // Charged by packed weight: 1.2 x the product weight.
        $this->packed = $this->makeDeliveryType('Packed')->setGrossFactor('1.2000');
        // Has a price for light parcels only.
        $this->lightOnly = $this->makeDeliveryType('Light')->setGrossFactor('1.0000');
        $this->makeDeliveryPrice($this->lightOnly, '0.0000', '10.0000', '20.00', 3);

        foreach ([$this->withFuel, $this->withoutFuel, $this->packed] as $type) {
            // Above 0 and up to 10 kg: flat 20.00, 3 days.
            $this->makeDeliveryPrice($type, '0.0000', '10.0000', '20.00', 3);
            // Above 10 kg: 30.00 plus 4.50 for every full 5 kg above 5.01 kg, 5 days.
            $this->makeDeliveryPrice($type, '10.0000', null, '30.00', 5)
                ->setStepStartsAt('10.0000')
                ->setForEveryNextSize('5.0000')
                ->setPriceBaseStep('4.50');
        }

        // The old shop charges the row with the newest date, for every delivery
        // type, even before that date: 2.00 here.
        $this->makeFuelSurcharge($this->withFuel, '-10 days', '1.1000');
        $this->makeFuelSurcharge($this->withFuel, '-1 day', '1.2500');
        $this->makeFuelSurcharge($this->withFuel, '+5 days', '2.0000');
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        try {
            $this->removeFixtures();
        } finally {
            parent::tearDown();
        }
    }

    /** @return iterable<string, array{string, float, int}> */
    public static function weights(): iterable
    {
        yield 'light parcel' => ['0.5', 20.0, 3];
        yield 'upper edge of the flat band' => ['10', 20.0, 3];
        yield 'just above the flat band' => ['10.01', 34.5, 5];
        yield 'one step' => ['12', 34.5, 5];
        yield 'just below the second step' => ['15', 34.5, 5];
        yield 'second step' => ['15.01', 39.0, 5];
        yield 'three steps' => ['22', 43.5, 5];
    }

    #[DataProvider('weights')]
    public function testDeliveryCostByWeightWithFuelSurcharge(string $weight, float $deliveryCost, int $days): void
    {
        $fuelCost = $deliveryCost; // x 2.00
        $r = $this->calculate(['countryId' => $this->country->getId(), 'weight' => $weight, 'deliveryTypeId' => $this->withFuel->getId()]);

        self::assertSame(200, $r['status'], json_encode($r['body']));
        self::assertEquals($deliveryCost, $r['body']['deliveryCost']);
        self::assertEquals(2.0, $r['body']['fuelSurchargeMultiplier'], 'The surcharge with the newest date, already before that date.');
        self::assertEquals($fuelCost, $r['body']['fuelSurchargeCost']);
        self::assertSame($days, $r['body']['deliveryDays']);
        self::assertSame($this->zone, $r['body']['dhlZone']);
        self::assertEquals((float) $weight, $r['body']['weight']);
        self::assertEquals((float) $weight, $r['body']['chargeableWeight'], 'Gross factor 1: charged by product weight.');
        self::assertStringContainsString('Express', (string) $r['body']['deliveryTypeName']);
        self::assertEquals(
            $this->wholeEuros($deliveryCost * 2.0 + (float) $r['body']['packagingCost']),
            $r['body']['totalShippingCost'],
            'Total = delivery with fuel surcharge + packaging, rounded up to a whole euro.'
        );
    }

    public function testTheFuelSurchargeIsTheSameForEveryDeliveryType(): void
    {
        // Economy has no surcharge rows of its own; the old shop applies the newest one anyway.
        $r = $this->calculate(['countryId' => $this->country->getId(), 'weight' => '22', 'deliveryTypeId' => $this->withoutFuel->getId()]);

        self::assertSame(200, $r['status'], json_encode($r['body']));
        self::assertEquals(43.5, $r['body']['deliveryCost']);
        self::assertEquals(2.0, $r['body']['fuelSurchargeMultiplier']);
        self::assertEquals(43.5, $r['body']['fuelSurchargeCost']);
        self::assertEquals($this->wholeEuros(43.5 * 2.0 + (float) $r['body']['packagingCost']), $r['body']['totalShippingCost']);
    }

    public function testGrossFactorOfTheDeliveryTypeRaisesTheChargeableWeight(): void
    {
        // 9 kg of products weigh 10.8 kg packed, which is the band above 10 kg.
        $r = $this->calculate(['countryId' => $this->country->getId(), 'weight' => '9', 'deliveryTypeId' => $this->packed->getId()]);

        self::assertSame(200, $r['status'], json_encode($r['body']));
        self::assertEquals(9.0, $r['body']['weight']);
        self::assertEquals(10.8, $r['body']['chargeableWeight']);
        self::assertEquals(34.5, $r['body']['deliveryCost']);
        self::assertSame(5, $r['body']['deliveryDays']);
    }

    public function testPackagingCostByWeightIsAddedToTheTotal(): void
    {
        // A narrow band around an unusual weight; skip when a row of the shared
        // database covers it as well (the lookup is global).
        $weight = '7919.1234';
        $others = (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM packaging_price WHERE size_from <= :w AND (size_to >= :w OR size_to IS NULL)',
            ['w' => $weight]
        );
        if ($others > 0) {
            self::markTestSkipped('Another packaging price row covers the probe weight.');
        }
        $packaging = (new PackagingPrice())
            ->setName('Crate -' . $this->suffix)
            ->setSizeFrom('7919.1230')
            ->setSizeTo('7919.1240')
            ->setPriceBase('12.3456');
        $this->em->persist($packaging);
        $this->em->flush();

        $r = $this->calculate(['countryId' => $this->country->getId(), 'weight' => $weight, 'deliveryTypeId' => $this->withoutFuel->getId()]);

        self::assertSame(200, $r['status'], json_encode($r['body']));
        // 30.00 + 1582 full steps of 5 kg above 5.01 kg x 4.50 = 7149.00
        self::assertEquals(7149.0, $r['body']['deliveryCost']);
        self::assertEquals(12.35, $r['body']['packagingCost'], 'Rounded to cents for display.');
        // 7149 x 2.00 + 12.3456 = 14310.3456, rounded up to a whole euro (unrounded packaging, as the old shop)
        self::assertEquals(14311.0, $r['body']['totalShippingCost']);
    }

    public function testCountryWithoutZoneIsChargedPackagingOnlyAndSaysWhy(): void
    {
        $r = $this->calculate(['countryId' => $this->countryWithoutZone->getId(), 'weight' => '5', 'deliveryTypeId' => $this->withFuel->getId()]);

        self::assertSame(200, $r['status'], json_encode($r['body']));
        self::assertEquals(0, $r['body']['deliveryCost']);
        self::assertEquals($this->wholeEuros((float) $r['body']['packagingCost']), $r['body']['totalShippingCost'], 'The old shop still charges packaging.');
        self::assertNull($r['body']['deliveryDays']);
        self::assertSame('No DHL zone configured for this country', $r['body']['message']);
    }

    public function testWeightOutsideEveryBandIsChargedPackagingOnlyAndSaysWhy(): void
    {
        $r = $this->calculate(['countryId' => $this->country->getId(), 'weight' => '50', 'deliveryTypeId' => $this->lightOnly->getId()]);

        self::assertSame(200, $r['status'], json_encode($r['body']));
        self::assertEquals(0, $r['body']['deliveryCost']);
        self::assertEquals($this->wholeEuros((float) $r['body']['packagingCost']), $r['body']['totalShippingCost'], 'The old shop still charges packaging.');
        self::assertSame('No price found for this weight and zone', $r['body']['message']);
        self::assertSame($this->zone, $r['body']['dhlZone']);
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function weightlessCarts(): iterable
    {
        yield 'no weight given' => [[]];
        yield 'zero' => [['weight' => '0']];
        yield 'negative' => [['weight' => '-1']];
        yield 'not a number' => [['weight' => 'heavy']];
    }

    /** @param array<string, string> $weight */
    #[DataProvider('weightlessCarts')]
    public function testCartWithoutWeightIsChargedPackagingOnly(array $weight): void
    {
        $r = $this->calculate(['countryId' => $this->country->getId(), 'deliveryTypeId' => $this->withFuel->getId()] + $weight);

        self::assertSame(200, $r['status'], json_encode($r['body']));
        self::assertEquals(0.0, $r['body']['deliveryCost'], 'No transport price without weight.');
        self::assertEquals(0.0, $r['body']['fuelSurchargeCost']);
        self::assertEquals(0.0, $r['body']['chargeableWeight']);
        self::assertNull($r['body']['deliveryDays']);
        self::assertArrayNotHasKey('message', $r['body']);
        self::assertEquals($this->wholeEuros((float) $r['body']['packagingCost']), $r['body']['totalShippingCost']);
    }

    public function testThePlacedOrderKeepsTheDeliveryChargeItWasPlacedWith(): void
    {
        $address = $this->makeAddress($this->attached($this->customer)->getClient(), 'Charge Street 1', $this->attached($this->country));
        $product = $this->makeProduct('HEAVY', 100.0)->setWeight('7.5');
        $admin = $this->makeUser('admin', ['ROLE_ADMIN'], null);
        $this->em->flush();
        $shown = $this->calculate(['countryId' => $this->country->getId(), 'weight' => '7.5', 'deliveryTypeId' => $this->packed->getId()]);

        $placed = $this->request('POST', '/api/v1/orders', $this->customer, [
            'isDraft' => false,
            'shippingAddressId' => $address->getId(),
            'deliveryType' => '/api/v1/delivery_types/' . $this->packed->getId(),
            'paymentType' => $this->placementTypes($this->em)['paymentType'],
            'items' => [['product' => $this->iri($product), 'quantity' => 1]],
        ]);

        self::assertSame(201, $placed['status'], json_encode($placed['body']));
        // 7.5 kg x 1.2 = 9 kg: flat band 20.00 x 2.00 fuel (+ packaging), what the checkout showed
        self::assertGreaterThanOrEqual(40.0, $shown['body']['totalShippingCost']);
        self::assertEquals($shown['body']['totalShippingCost'], $placed['body']['deliveryCost'], 'Fixed when the order is placed.');

        // The price list changes afterwards: a staff save leaves the placed order's charge alone.
        $this->em->getConnection()->executeStatement(
            'UPDATE delivery_price SET price_base = 99 WHERE name LIKE :n',
            ['n' => '%' . $this->suffix]
        );
        $saved = $this->request('PATCH', '/api/v1/orders/' . $placed['body']['id'], $admin, ['notes' => 'checked by staff']);

        self::assertSame(200, $saved['status'], json_encode($saved['body']));
        self::assertEquals($shown['body']['totalShippingCost'], $saved['body']['deliveryCost']);

        // The order printout shows items, delivery and the net total like the old shop.
        $order = $this->em->find(\App\Entity\Order::class, $placed['body']['id']);
        $pdf = self::getContainer()->get('twig')->render('pdf/order.html.twig', ['order' => $order, 'generatedAt' => new \DateTime()]);
        $euros = static fn (float $amount): string => number_format($amount, 2, ',', '.') . ' €';
        self::assertStringContainsString('Subtotal:</span>', $pdf);
        self::assertStringContainsString($euros(100.0), $pdf);
        self::assertStringContainsString($euros((float) $shown['body']['totalShippingCost']), $pdf);
        self::assertStringContainsString('Total value without 20 % VAT:</span>', $pdf);
        self::assertStringContainsString($euros(100.0 + (float) $shown['body']['totalShippingCost']), $pdf);
    }

    /**
     * The delivery charge carries the shop's VAT like the lines (owner's decision,
     * 9 Dec 2026): totalTax = 20 % of the items + round(20 % of the charge, 2), whether
     * the charge is fixed when the order is placed or, as a fallback, at the abas hand-off.
     */
    public function testTheDeliveryChargeCarriesTheShopsVat(): void
    {
        $address = $this->makeAddress($this->attached($this->customer)->getClient(), 'Vat Street 1', $this->attached($this->country));
        $product = $this->makeProduct('VAT', 100.0)->setWeight('7.5');
        $this->em->flush();

        $placed = $this->request('POST', '/api/v1/orders', $this->customer, [
            'isDraft' => false,
            'shippingAddressId' => $address->getId(),
            'deliveryType' => '/api/v1/delivery_types/' . $this->packed->getId(),
            'paymentType' => $this->placementTypes($this->em)['paymentType'],
            'items' => [['product' => $this->iri($product), 'quantity' => 1]],
        ]);

        self::assertSame(201, $placed['status'], json_encode($placed['body']));
        $delivery = (float) $placed['body']['deliveryCost'];
        self::assertGreaterThanOrEqual(40.0, $delivery);
        $vat = 20.0 + round($delivery * 0.2, 2);
        self::assertEquals($vat, $placed['body']['totalTax']);
        self::assertEquals(100.0, $placed['body']['totalAmount'], 'net');

        // An order placed when no charge could be calculated gets it at the abas hand-off.
        $orderId = (int) $placed['body']['id'];
        $conn = $this->em->getConnection();
        $conn->executeStatement('UPDATE `order` SET delivery_cost = NULL, total_tax = 20 WHERE id = :id', ['id' => $orderId]);
        $this->em->clear();
        $container = self::getContainer();
        $sender = new ErpOrderSender(
            $container->get(ErpClient::class),
            $container->get(ErpOrderPayloadBuilder::class),
            $container->get(DeliveryCostCalculator::class),
            $this->em,
            new NullLogger(),
            ErpOrderSender::MODE_LOG,
            $container->get(Vat::class),
        );
        $result = $sender->send($this->em->find(Order::class, $orderId));
        $conn->executeStatement('DELETE FROM erp_log WHERE order_id = :id', ['id' => $orderId]);

        self::assertContains($result, [ErpOrderSender::RESULT_LOGGED, ErpOrderSender::RESULT_INVALID]);
        $row = $conn->fetchAssociative('SELECT delivery_cost, total_tax FROM `order` WHERE id = :id', ['id' => $orderId]);
        self::assertEquals($delivery, $row['delivery_cost']);
        self::assertEquals($vat, $row['total_tax']);
    }

    /**
     * A company that pays no VAT (the old shop's 0 % tax type) gets 0 % on its lines and
     * its delivery charge, and its printout says "Total value", not "without 20 % VAT".
     */
    public function testAVatExemptCompanyPaysNoVatOnItsLinesOrItsDelivery(): void
    {
        $company = $this->attached($this->customer)->getClient()->setVatExempt(true);
        $address = $this->makeAddress($company, 'Exempt Street 1', $this->attached($this->country));
        $product = $this->makeProduct('NOVAT', 100.0)->setWeight('7.5');
        $this->em->flush();

        $placed = $this->request('POST', '/api/v1/orders', $this->customer, [
            'isDraft' => false,
            'shippingAddressId' => $address->getId(),
            'deliveryType' => '/api/v1/delivery_types/' . $this->packed->getId(),
            'paymentType' => $this->placementTypes($this->em)['paymentType'],
            'items' => [['product' => $this->iri($product), 'quantity' => 1]],
        ]);

        self::assertSame(201, $placed['status'], json_encode($placed['body']));
        self::assertGreaterThanOrEqual(40.0, (float) $placed['body']['deliveryCost'], 'a delivery charge, without VAT');
        self::assertEquals(0.0, $placed['body']['totalTax']);
        self::assertEquals([0.0], array_map(static fn (array $item): float => (float) $item['taxPercent'], $placed['body']['items']));
        self::assertEquals(100.0, $placed['body']['totalAmount'], 'the net amount does not change');

        $this->em->clear();
        $pdf = self::getContainer()->get('twig')->render('pdf/order.html.twig', [
            'order' => $this->em->find(Order::class, $placed['body']['id']),
            'generatedAt' => new \DateTime(),
        ]);
        self::assertStringContainsString('Total value:</span>', $pdf);
        self::assertStringNotContainsString('% VAT', $pdf);
    }

    public function testTheDeliveryChargeCountsAgainstThePurchaseLimit(): void
    {
        // 7.5 kg x 1.2 = 9 kg: 20.00 x 2.00 fuel = 40.00 delivery (no packaging rows in the test database)
        $product = $this->makeProduct('LIMITED', 100.0)->setWeight('7.5');
        $roomy = $this->makeClient('ROOMY', '150.00');
        $tight = $this->makeClient('TIGHT', '120.00');
        $roomyUser = $this->makeUser('roomy', ['ROLE_CLIENT'], $roomy);
        $tightUser = $this->makeUser('tight', ['ROLE_CLIENT'], $tight);
        $roomyAddress = $this->makeAddress($roomy, 'Roomy Street 1', $this->attached($this->country));
        $tightAddress = $this->makeAddress($tight, 'Tight Street 1', $this->attached($this->country));
        $admin = $this->makeUser('admin', ['ROLE_ADMIN'], null);
        $this->em->flush();
        $order = fn (User $as, int $addressId): array => $this->request('POST', '/api/v1/orders', $as, [
            'isDraft' => false,
            'shippingAddressId' => $addressId,
            'deliveryType' => '/api/v1/delivery_types/' . $this->packed->getId(),
            'paymentType' => $this->placementTypes($this->em)['paymentType'],
            'items' => [['product' => $this->iri($product), 'quantity' => 1]],
        ]);

        // 100.00 items + 40.00 delivery = 140.00 fits a limit of 150.00 ...
        $placed = $order($roomyUser, (int) $roomyAddress->getId());
        self::assertSame(201, $placed['status'], json_encode($placed['body']));
        self::assertEquals(40.0, $placed['body']['deliveryCost']);
        self::assertSame(140.0, $this->amountSpent($roomy), 'Open payment = items + delivery.');

        // ... but not one of 120.00, although the items alone would.
        $refused = $order($tightUser, (int) $tightAddress->getId());
        self::assertSame(400, $refused['status'], json_encode($refused['body']));
        self::assertSame(0.0, $this->amountSpent($tight));

        // Cancelling gives back exactly what was counted.
        $cancelled = $this->request('PATCH', '/api/v1/orders/' . $placed['body']['id'], $admin, [
            'status' => 'canceled',
            'cancellationReason' => 'Test',
        ]);
        self::assertSame(200, $cancelled['status'], json_encode($cancelled['body']));
        self::assertSame(0.0, $this->amountSpent($roomy));
    }

    public function testCountryIsRequiredAndMustExist(): void
    {
        $missing = $this->calculate(['weight' => '5']);
        self::assertSame(400, $missing['status'], json_encode($missing['body']));
        self::assertSame('countryId is required', $missing['body']['error'] ?? null);

        $zero = $this->calculate(['countryId' => 0, 'weight' => '5']);
        self::assertSame(400, $zero['status'], json_encode($zero['body']));

        $unknown = $this->calculate(['countryId' => 999999999, 'weight' => '5']);
        self::assertSame(404, $unknown['status'], json_encode($unknown['body']));
        self::assertSame('Country not found', $unknown['body']['error'] ?? null);
    }

    public function testCalculationNeedsAuthentication(): void
    {
        $r = $this->request('GET', self::URL . '?' . http_build_query(['countryId' => $this->country->getId(), 'weight' => '5']), null);

        self::assertSame(401, $r['status']);
    }

    /** @return array{status:int, body:array<mixed>} */
    private function calculate(array $query): array
    {
        return $this->request('GET', self::URL . '?' . http_build_query($query), $this->customer);
    }

    /** The total as the calculator rounds it: up to the next whole euro. */
    private function wholeEuros(float $amount): float
    {
        return (float) ceil(round($amount, 6));
    }

    private function makeDeliveryType(string $tag): DeliveryType
    {
        $type = (new DeliveryType())->setName($tag . ' -' . $this->suffix)->setIsActive(true);
        $this->em->persist($type);

        return $type;
    }

    private function makeDeliveryPrice(DeliveryType $type, string $sizeFrom, ?string $sizeTo, string $priceBase, int $days): DeliveryPrice
    {
        $price = (new DeliveryPrice())
            ->setName('Band ' . $sizeFrom . ' -' . $this->suffix)
            ->setDeliveryType($type)
            ->setDhlZone($this->zone)
            ->setSizeFrom($sizeFrom)
            ->setSizeTo($sizeTo)
            ->setPriceBase($priceBase)
            ->setDeliveryDays($days);
        $this->em->persist($price);

        return $price;
    }

    private function makeFuelSurcharge(DeliveryType $type, string $date, string $multiplier): FuelSurcharge
    {
        $surcharge = (new FuelSurcharge())
            ->setName('Fuel ' . $multiplier . ' -' . $this->suffix)
            ->setDeliveryType($type)
            ->setDate(new \DateTime($date))
            ->setFuelSurcharge($multiplier);
        $this->em->persist($surcharge);

        return $surcharge;
    }
}
