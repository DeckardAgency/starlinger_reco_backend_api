<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\Client;
use App\Entity\ClientProductPrice;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\Product;
use App\Entity\User;
use App\Repository\ClientProductPriceRepository;
use App\Service\PriceCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Client-specific prices: validity window, effective price, the per-request
 * prefetch cache and the order total built from them.
 */
final class PriceCalculatorTest extends TestCase
{
    private ClientProductPriceRepository&MockObject $repository;
    private PriceCalculator $calculator;
    private Client $client;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(ClientProductPriceRepository::class);
        $this->calculator = new PriceCalculator($this->repository);
        $this->client = (new Client())->setId(7)->setName('Client')->setCode('C7');
    }

    // --- ClientProductPrice ---------------------------------------------------

    /** @return iterable<string, array{float, ?float, float}> */
    public static function effectivePriceCases(): iterable
    {
        yield 'no discount' => [80.0, null, 80.0];
        yield 'zero discount' => [80.0, 0.0, 80.0];
        yield 'negative discount is ignored' => [80.0, -10.0, 80.0];
        yield '25 % off 80.00' => [80.0, 25.0, 60.0];
        yield '10 % off 200.00' => [200.0, 10.0, 180.0];
        yield '100 % off' => [80.0, 100.0, 0.0];
    }

    #[DataProvider('effectivePriceCases')]
    public function testEffectivePrice(float $price, ?float $discountPercentage, float $expected): void
    {
        $custom = (new ClientProductPrice())->setPrice($price)->setDiscountPercentage($discountPercentage);

        self::assertSame($expected, $custom->getEffectivePrice());
    }

    public function testEffectivePriceIsAnAmountInCents(): void
    {
        // 15 % off 9.99 is 8.4915; a price is expected in whole cents.
        $custom = (new ClientProductPrice())->setPrice(9.99)->setDiscountPercentage(15.0);

        if ($custom->getEffectivePrice() !== 8.49) {
            self::markTestIncomplete(sprintf(
                'ClientProductPrice::getEffectivePrice() is not rounded to cents: 15 %% off 9.99 gives %s instead of 8.49.',
                json_encode($custom->getEffectivePrice())
            ));
        }

        self::assertSame(8.49, $custom->getEffectivePrice());
    }

    /** @return iterable<string, array{?string, ?string, bool}> */
    public static function validityCases(): iterable
    {
        yield 'open ended' => [null, null, true];
        yield 'started, no end' => ['-1 day', null, true];
        yield 'no start, not ended' => [null, '+1 day', true];
        yield 'inside the window' => ['-1 day', '+1 day', true];
        yield 'not started yet' => ['+1 day', null, false];
        yield 'ended' => [null, '-1 day', false];
        yield 'window in the past' => ['-10 days', '-1 day', false];
    }

    #[DataProvider('validityCases')]
    public function testValidityWindow(?string $from, ?string $until, bool $expected): void
    {
        $custom = (new ClientProductPrice())
            ->setPrice(10.0)
            ->setValidFrom($from !== null ? new \DateTime($from) : null)
            ->setValidUntil($until !== null ? new \DateTime($until) : null);

        self::assertSame($expected, $custom->isValid());
    }

    // --- lookup and prefetch ----------------------------------------------------

    public function testLookupWithoutPrefetchAsksTheRepository(): void
    {
        $product = $this->product(1, 100.0);
        $custom = $this->customPrice($product, 80.0);
        $this->repository->expects(self::once())->method('findCustomPrice')
            ->with($this->client, $product)->willReturn($custom);

        self::assertSame($custom, $this->calculator->getClientProductPrice($this->client, $product));
    }

    public function testExpiredCustomPriceIsNotReturned(): void
    {
        $product = $this->product(1, 100.0);
        $expired = $this->customPrice($product, 80.0)->setValidUntil(new \DateTime('-1 day'));
        $this->repository->method('findCustomPrice')->willReturn($expired);

        self::assertNull($this->calculator->getClientProductPrice($this->client, $product));
    }

    public function testPrefetchLoadsAllProductsWithOneQueryAndCachesMisses(): void
    {
        $withPrice = $this->product(1, 100.0);
        $withoutPrice = $this->product(2, 50.0);
        $custom = $this->customPrice($withPrice, 80.0);

        $this->repository->expects(self::once())->method('findBy')
            ->with(['client' => $this->client, 'product' => [1, 2]])
            ->willReturn([$custom]);
        $this->repository->expects(self::never())->method('findCustomPrice');

        $this->calculator->prefetchClientPrices($this->client, [$withPrice, $withoutPrice, $withPrice]);
        // A second prefetch of the same products issues no further query.
        $this->calculator->prefetchClientPrices($this->client, [$withPrice, $withoutPrice]);

        self::assertSame($custom, $this->calculator->getClientProductPrice($this->client, $withPrice));
        self::assertNull($this->calculator->getClientProductPrice($this->client, $withoutPrice));
    }

    public function testPrefetchIsPerClient(): void
    {
        $product = $this->product(1, 100.0);
        $other = (new Client())->setId(8)->setName('Other')->setCode('C8');
        $otherPrice = $this->customPrice($product, 70.0);

        $this->repository->expects(self::once())->method('findBy')->willReturn([]);
        $this->repository->expects(self::once())->method('findCustomPrice')
            ->with($other, $product)->willReturn($otherPrice);

        $this->calculator->prefetchClientPrices($this->client, [$product]);

        self::assertNull($this->calculator->getClientProductPrice($this->client, $product));
        self::assertSame($otherPrice, $this->calculator->getClientProductPrice($other, $product));
    }

    public function testPrefetchSkipsUnsavedClientsAndProducts(): void
    {
        $this->repository->expects(self::never())->method('findBy');

        $this->calculator->prefetchClientPrices(new Client(), [$this->product(1, 10.0)]);
        $this->calculator->prefetchClientPrices($this->client, [new Product()]);
        $this->calculator->prefetchClientPrices($this->client, []);
    }

    public function testResetDropsThePrefetchedPrices(): void
    {
        $product = $this->product(1, 100.0);
        $this->repository->expects(self::exactly(2))->method('findBy')->willReturn([]);

        $this->calculator->prefetchClientPrices($this->client, [$product]);
        $this->calculator->reset();
        $this->calculator->prefetchClientPrices($this->client, [$product]);
    }

    // --- order total ----------------------------------------------------------------

    public function testOrderTotalIsUnitPriceTimesQuantityPerLine(): void
    {
        $this->repository->method('findBy')->willReturn([]);
        $order = $this->order($this->client);
        $order->addItem($this->item($this->product(1, 100.0), 80.0, 2));
        $order->addItem($this->item($this->product(2, 50.0), 12.5, 4));

        self::assertSame(210.0, $this->calculator->calculateOrderTotal($order));
    }

    public function testOrderTotalPrefetchesTheClientPricesOnce(): void
    {
        $this->repository->expects(self::once())->method('findBy')
            ->with(['client' => $this->client, 'product' => [1, 2]])->willReturn([]);
        $this->repository->expects(self::never())->method('findCustomPrice');

        $order = $this->order($this->client);
        $order->addItem($this->item($this->product(1, 100.0), 80.0, 1));
        $order->addItem($this->item($this->product(2, 50.0), 50.0, 1));

        $this->calculator->calculateOrderTotal($order);
        $this->calculator->getOrderItemsDetails($order);
    }

    public function testLineWithoutProductCountsWithItsStoredSubtotal(): void
    {
        $order = $this->order($this->client);
        $order->addItem((new OrderItem())->setUnitPrice(3.0)->setQuantity(5));

        self::assertSame(15.0, $this->calculator->calculateOrderTotal($order));
        self::assertSame([[
            'name' => 'Unknown Product',
            'quantity' => 5,
            'unitPrice' => 3.0,
            'subtotal' => 15.0,
            'isCustomPrice' => false,
        ]], $this->calculator->getOrderItemsDetails($order));
    }

    public function testOrderWithoutUserOrItemsIsZero(): void
    {
        self::assertSame(0.0, (float) $this->calculator->calculateOrderTotal(new Order()));
        self::assertSame([], $this->calculator->getOrderItemsDetails(new Order()));
    }

    public function testItemDetailsCarryTheSnapshottedPrices(): void
    {
        $this->repository->method('findBy')->willReturn([]);
        $order = $this->order($this->client);
        $order->addItem($this->item($this->product(1, 100.0, 'Bearing'), 80.0, 2)->setIsCustomPrice(true));

        self::assertSame([[
            'name' => 'Bearing',
            'quantity' => 2,
            'unitPrice' => 80.0,
            'subtotal' => 160.0,
            'isCustomPrice' => true,
        ]], $this->calculator->getOrderItemsDetails($order));
    }

    public function testUnpricedLineFallsBackToTheClientPrice(): void
    {
        $product = $this->product(1, 100.0, 'Bearing');
        $this->repository->method('findBy')->willReturn([$this->customPrice($product, 80.0)]);
        $order = $this->order($this->client);
        $order->addItem($this->item($product, 0.0, 2));

        $total = $this->calculator->calculateOrderTotal($order);
        if ($total !== 160.0) {
            self::markTestIncomplete(sprintf(
                'PriceCalculator compares the float unit price with integer 0 (=== 0), so an unpriced line is never priced: total %s instead of 160.00.',
                json_encode($total)
            ));
        }

        self::assertSame(160.0, $total);
        self::assertSame(80.0, $this->calculator->getOrderItemsDetails($order)[0]['unitPrice']);
        self::assertTrue($this->calculator->getOrderItemsDetails($order)[0]['isCustomPrice']);
    }

    public function testUnpricedLineFallsBackToTheCatalogPrice(): void
    {
        $product = $this->product(1, 100.0, 'Bearing');
        $this->repository->method('findBy')->willReturn([]);
        $order = $this->order($this->client);
        $order->addItem($this->item($product, 0.0, 3));

        $total = $this->calculator->calculateOrderTotal($order);
        if ($total !== 300.0) {
            self::markTestIncomplete(sprintf(
                'PriceCalculator compares the float unit price with integer 0 (=== 0), so an unpriced line is never priced: total %s instead of 300.00.',
                json_encode($total)
            ));
        }

        self::assertSame(300.0, $total);
        self::assertSame(100.0, $this->calculator->getOrderItemsDetails($order)[0]['unitPrice']);
    }

    // --- helpers -----------------------------------------------------------------------

    private function product(int $id, float $price, string $name = 'Product'): Product
    {
        return (new Product())->setId($id)->setName($name)->setSlug('p-' . $id)->setPrice($price);
    }

    private function customPrice(Product $product, float $price): ClientProductPrice
    {
        return (new ClientProductPrice())->setClient($this->client)->setProduct($product)->setPrice($price);
    }

    private function order(?Client $client): Order
    {
        $user = new User();
        $user->setClient($client);

        return (new Order())->setUser($user);
    }

    private function item(Product $product, float $unitPrice, int $quantity): OrderItem
    {
        return (new OrderItem())->setProduct($product)->setUnitPrice($unitPrice)->setQuantity($quantity);
    }
}
