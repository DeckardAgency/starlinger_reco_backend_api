<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Entity\Client;
use App\Entity\ClientProductPrice;
use App\Entity\DeliveryPrice;
use App\Entity\DeliveryType;
use App\Entity\FuelSurcharge;
use App\Entity\PackagingPrice;
use App\Entity\PaymentType;
use App\Entity\Product;
use App\Repository\ClientProductPriceRepository;
use App\Repository\DeliveryPriceRepository;
use App\Repository\DeliveryTypeRepository;
use App\Repository\FuelSurchargeRepository;
use App\Repository\PackagingPriceRepository;
use App\Repository\PaymentTypeRepository;

/**
 * Query methods behind client prices, delivery prices and surcharges.
 */
final class PricingRepositoriesTest extends DatabaseTestCase
{
    protected const TAG = 'PRR';

    // --- client product prices --------------------------------------------------

    public function testClientPricePageIsScopedSearchedAndPaginatedInSql(): void
    {
        $prices = self::getContainer()->get(ClientProductPriceRepository::class);
        $client = $this->makeClient('A');
        $other = $this->makeClient('B');
        $m = $this->marker();

        $blade = $this->makePrice($client, $this->makeProduct('p1', "Rotor blade $m", "RB-100-$m"), 11.0);
        $knife = $this->makePrice($client, $this->makeProduct('p2', "Cutting knife $m", "BLADE-7-$m"), 12.0);
        $screw = $this->makePrice($client, $this->makeProduct('p3', "Screw $m", "SC-1-$m"), 13.0);
        $this->makePrice($other, $this->makeProduct('p4', "Rotor blade B $m", "RB-200-$m"), 99.0);

        [$all, $total] = $prices->findFilteredPageForClient($client, null, null, null, 1, 50);
        self::assertSame(3, $total, 'only this client\'s prices');
        self::assertSame([$blade->getId(), $knife->getId(), $screw->getId()], $this->ids($all), 'ordered by id');

        // search matches the name OR the part number, case-insensitively.
        [$found, $total] = $prices->findFilteredPageForClient($client, 'blade', null, null, 1, 50);
        self::assertSame(2, $total);
        self::assertSame([$blade->getId(), $knife->getId()], $this->ids($found));

        // search wins over the two field filters.
        [$found] = $prices->findFilteredPageForClient($client, 'screw', 'blade', 'RB', 1, 50);
        self::assertSame([$screw->getId()], $this->ids($found));

        // name and part number filters narrow together.
        [$found] = $prices->findFilteredPageForClient($client, null, 'blade', null, 1, 50);
        self::assertSame([$blade->getId()], $this->ids($found));
        [$found] = $prices->findFilteredPageForClient($client, '', '', 'blade', 1, 50);
        self::assertSame([$knife->getId()], $this->ids($found));
        [$found, $total] = $prices->findFilteredPageForClient($client, null, 'blade', 'BLADE', 1, 50);
        self::assertSame([], $this->ids($found));
        self::assertSame(0, $total);

        // pagination: the total stays, the page moves.
        [$page1, $total1] = $prices->findFilteredPageForClient($client, null, null, null, 1, 2);
        [$page2, $total2] = $prices->findFilteredPageForClient($client, null, null, null, 2, 2);
        [$page3, $total3] = $prices->findFilteredPageForClient($client, null, null, null, 3, 2);
        self::assertSame([$blade->getId(), $knife->getId()], $this->ids($page1));
        self::assertSame([$screw->getId()], $this->ids($page2));
        self::assertSame([], $this->ids($page3));
        self::assertSame([3, 3, 3], [$total1, $total2, $total3]);
    }

    public function testClientPriceSearchTreatsLikeWildcardsAndQuotesLiterally(): void
    {
        $prices = self::getContainer()->get(ClientProductPriceRepository::class);
        $client = $this->makeClient('A');
        $m = $this->marker();

        $percent = $this->makePrice($client, $this->makeProduct('p1', "Gasket 100% $m", "G-1-$m"), 1.0);
        $underscore = $this->makePrice($client, $this->makeProduct('p2', "Gasket a_b $m", "G-2-$m"), 1.0);
        $backslash = $this->makePrice($client, $this->makeProduct('p3', "Gasket c\\d $m", "G-3-$m"), 1.0);
        $quote = $this->makePrice($client, $this->makeProduct('p4', "Gasket O'Ring $m", "G-4-$m"), 1.0);
        $this->makePrice($client, $this->makeProduct('p5', "Gasket plain $m", "G-5-$m"), 1.0);

        $search = fn (string $term): array => $this->ids($prices->findFilteredPageForClient($client, $term, null, null, 1, 50)[0]);

        self::assertSame([$percent->getId()], $search('%'));
        self::assertSame([$underscore->getId()], $search('a_b'));
        self::assertSame([$underscore->getId()], $search('_'));
        self::assertSame([$backslash->getId()], $search('c\\d'));
        self::assertSame([$quote->getId()], $search("O'Ring"));
        self::assertSame([], $search("' OR '1'='1"));
        self::assertSame([], $search('%%'));
    }

    public function testFindCustomPriceForClientAndProduct(): void
    {
        $prices = self::getContainer()->get(ClientProductPriceRepository::class);
        $client = $this->makeClient('A');
        $other = $this->makeClient('B');
        $product = $this->makeProduct('p1', 'Blade ' . $this->marker(), 'B-' . $this->marker());
        $unpriced = $this->makeProduct('p2', 'Screw ' . $this->marker(), 'S-' . $this->marker());
        $price = $this->makePrice($client, $product, 42.5);

        self::assertSame($price->getId(), $prices->findCustomPrice($client, $product)?->getId());
        self::assertSame(42.5, $prices->findCustomPrice($client, $product)->getPrice());
        self::assertNull($prices->findCustomPrice($other, $product));
        self::assertNull($prices->findCustomPrice($client, $unpriced));
    }

    // --- delivery prices --------------------------------------------------------

    public function testDeliveryPriceByWeightBandAndZone(): void
    {
        $prices = self::getContainer()->get(DeliveryPriceRepository::class);
        $type = $this->makeDeliveryType('express');
        $otherType = $this->makeDeliveryType('economy');

        // Bands are read like the old webshop reads them: above sizeFrom, up to and including sizeTo.
        $light = $this->makeDeliveryPrice($type, 1, '0.0000', '5.0000', '10.00');
        $medium = $this->makeDeliveryPrice($type, 1, '5.0000', '20.0000', '25.00');
        $heavy = $this->makeDeliveryPrice($type, 1, '20.0000', null, '60.00');
        $zone2 = $this->makeDeliveryPrice($type, 2, '0.0000', '5.0000', '18.00');
        $this->makeDeliveryPrice($otherType, 3, '0.0000', null, '5.00');

        $find = static fn (DeliveryType $t, float $weight, int $zone): ?int => $prices->findPriceForWeightAndZone($t, $weight, $zone)?->getId();

        self::assertNull($find($type, 0.0, 1), 'lower bound is exclusive');
        self::assertSame($light->getId(), $find($type, 0.0001, 1));
        self::assertSame($light->getId(), $find($type, 2.5, 1));
        self::assertSame($light->getId(), $find($type, 5.0, 1), 'upper bound is inclusive');
        self::assertSame($medium->getId(), $find($type, 5.0001, 1));
        self::assertSame($medium->getId(), $find($type, 20.0, 1));
        self::assertSame($heavy->getId(), $find($type, 20.5, 1));
        self::assertSame($heavy->getId(), $find($type, 100000.0, 1), 'open-ended band');
        self::assertSame($zone2->getId(), $find($type, 2.5, 2));
        self::assertNull($find($type, 12.0, 2), 'no band for that weight in zone 2');
        self::assertNull($find($type, 2.5, 3), 'zone 3 belongs to another delivery type');
        self::assertNull($find($type, -1.0, 1));
        self::assertSame('10.00', $prices->findPriceForWeightAndZone($type, 2.5, 1)->getPriceBase());
    }

    // --- fuel surcharge ---------------------------------------------------------

    public function testLatestFuelSurchargeIgnoresFutureAndUndatedRows(): void
    {
        $surcharges = self::getContainer()->get(FuelSurchargeRepository::class);
        $type = $this->makeDeliveryType('express');
        $otherType = $this->makeDeliveryType('economy');
        $empty = $this->makeDeliveryType('pickup');

        $this->makeFuelSurcharge($type, '-60 days', '10.0000');
        $current = $this->makeFuelSurcharge($type, '-5 days', '12.5000');
        $this->makeFuelSurcharge($type, '+10 days', '15.0000');
        $this->makeFuelSurcharge($type, null, '99.0000');
        $this->makeFuelSurcharge($otherType, '-1 day', '7.0000');

        self::assertSame($current->getId(), $surcharges->findLatestForDeliveryType($type)?->getId());
        self::assertSame('12.5000', $surcharges->findLatestForDeliveryType($type)->getFuelSurcharge());
        self::assertSame('7.0000', $surcharges->findLatestForDeliveryType($otherType)->getFuelSurcharge());
        self::assertNull($surcharges->findLatestForDeliveryType($empty));
    }

    public function testFuelSurchargeDatedTodayAlreadyApplies(): void
    {
        $surcharges = self::getContainer()->get(FuelSurchargeRepository::class);
        $type = $this->makeDeliveryType('express');
        $this->makeFuelSurcharge($type, '-5 days', '12.5000');
        $today = $this->makeFuelSurcharge($type, 'today', '13.0000');

        self::assertSame($today->getId(), $surcharges->findLatestForDeliveryType($type)?->getId());
    }

    // --- packaging price --------------------------------------------------------

    public function testPackagingPriceBySizeBand(): void
    {
        $prices = self::getContainer()->get(PackagingPriceRepository::class);
        // The table has no owner column: use a size band far above any real parcel
        // and step aside when a row of someone else already covers it.
        $base = 90000000 + random_int(0, 900000) * 10;
        $foreign = (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM packaging_price WHERE size_from <= :hi AND (size_to >= :lo OR size_to IS NULL)',
            ['lo' => $base, 'hi' => $base + 10]
        );
        if ($foreign > 0) {
            self::markTestSkipped('Another packaging price already covers the test size band.');
        }

        // Bands are read like the old webshop reads them: from sizeFrom up to, but not including, sizeTo.
        $small = $this->makePackagingPrice((string) $base, (string) ($base + 2), '3.5000');
        $large = $this->makePackagingPrice((string) ($base + 2), (string) ($base + 5), '7.0000');

        self::assertSame($small->getId(), $prices->findPriceForSize((float) $base)?->getId(), 'lower bound is inclusive');
        self::assertSame($small->getId(), $prices->findPriceForSize($base + 1.9999)?->getId());
        self::assertSame($large->getId(), $prices->findPriceForSize($base + 2.0)?->getId(), 'upper bound is exclusive: the next band starts here');
        self::assertSame('7.0000', $prices->findPriceForSize($base + 3.5)->getPriceBase());
        self::assertNull($prices->findPriceForSize($base + 5.0), 'upper bound is exclusive');
        self::assertNull($prices->findPriceForSize($base + 5.5));
    }

    // --- delivery and payment types ---------------------------------------------

    public function testActiveDeliveryTypesComeInSortOrder(): void
    {
        $types = self::getContainer()->get(DeliveryTypeRepository::class);
        $last = $this->makeDeliveryType('last')->setSortOrder(2000000002);
        $first = $this->makeDeliveryType('first')->setSortOrder(2000000001);
        $inactive = $this->makeDeliveryType('inactive')->setSortOrder(2000000000)->setIsActive(false);
        $this->em->flush();
        $mine = [$first->getId(), $last->getId(), $inactive->getId()];

        $found = array_values(array_filter(
            array_map(static fn (DeliveryType $t) => $t->getId(), $types->findActive()),
            static fn (int $id) => in_array($id, $mine, true)
        ));

        self::assertSame([$first->getId(), $last->getId()], $found);
    }

    public function testDefaultDeliveryAndPaymentTypeAreNeverInactive(): void
    {
        $deliveryTypes = self::getContainer()->get(DeliveryTypeRepository::class);
        $paymentTypes = self::getContainer()->get(PaymentTypeRepository::class);

        $inactiveDelivery = $this->makeDeliveryType('inactive-default')->setUseAsDefault(true)->setIsActive(false);
        $inactivePayment = (new PaymentType())->setName('Payment inactive-default-' . $this->marker())
            ->setUseAsDefault(true)->setIsActive(false);
        $this->em->persist($inactivePayment);
        $this->em->flush();

        $delivery = $deliveryTypes->findDefault();
        self::assertNotSame($inactiveDelivery->getId(), $delivery?->getId());
        if ($delivery !== null) {
            self::assertTrue($delivery->getIsActive() && $delivery->getUseAsDefault());
        }

        $payment = $paymentTypes->findDefault();
        self::assertNotSame($inactivePayment->getId(), $payment?->getId());
        if ($payment !== null) {
            self::assertTrue($payment->getIsActive() && $payment->getUseAsDefault());
        }
    }

    // --- helpers ----------------------------------------------------------------

    /**
     * @param ClientProductPrice[] $prices
     *
     * @return int[]
     */
    private function ids(array $prices): array
    {
        return array_values(array_map(static fn (ClientProductPrice $p) => $p->getId(), $prices));
    }

    private function makePrice(Client $client, Product $product, float $price): ClientProductPrice
    {
        $cpp = (new ClientProductPrice())->setClient($client)->setProduct($product)->setPrice($price);
        $this->em->persist($cpp);
        $this->em->flush();

        return $cpp;
    }

    private function makeDeliveryPrice(DeliveryType $type, int $zone, string $from, ?string $to, string $price): DeliveryPrice
    {
        $deliveryPrice = (new DeliveryPrice())
            ->setDeliveryType($type)
            ->setDhlZone($zone)
            ->setSizeFrom($from)
            ->setSizeTo($to)
            ->setPriceBase($price);
        $this->em->persist($deliveryPrice);
        $this->em->flush();

        return $deliveryPrice;
    }

    private function makeFuelSurcharge(DeliveryType $type, ?string $date, string $percent): FuelSurcharge
    {
        $surcharge = (new FuelSurcharge())
            ->setName('Fuel ' . $percent . '-' . $this->marker())
            ->setDeliveryType($type)
            ->setDate($date !== null ? new \DateTime($date) : null)
            ->setFuelSurcharge($percent);
        $this->em->persist($surcharge);
        $this->em->flush();

        return $surcharge;
    }

    private function makePackagingPrice(string $from, string $to, string $price): PackagingPrice
    {
        $packaging = (new PackagingPrice())
            ->setName('Packaging ' . $from . '-' . $this->marker())
            ->setSizeFrom($from)
            ->setSizeTo($to)
            ->setPriceBase($price);
        $this->em->persist($packaging);
        $this->em->flush();

        return $packaging;
    }
}
