<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Client;
use App\Entity\ClientProductPrice;
use App\Entity\DeliveryType;
use App\Entity\Discount;
use App\Entity\Order;
use App\Entity\PaymentType;
use App\Entity\Product;
use App\Entity\User;
use App\Service\DeliveryCostCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Money on a placed order (POST /orders and POST /orders/checkout):
 *  - the client-specific price replaces the catalog price as the base, within its
 *    validity window, and campaign markup/discount apply on top of it;
 *  - quantities follow the product's quantity step;
 *  - tax comes from the country of the delivery address;
 *  - the client budget: debit on submission, limit check, unlimited clients.
 */
final class OrderMoneyPricingApiTest extends WebTestCase
{
    use OrderLifecycleFixtures;

    private Client $company;
    private Client $other;
    private User $customer;
    private User $admin;
    private Product $product;

    protected function setUp(): void
    {
        $this->bootFixtures('omp');

        $this->company = $this->makeClient('CO', '1000.00');
        $this->other = $this->makeClient('OT');
        $this->customer = $this->makeUser('customer', ['ROLE_CLIENT'], $this->company);
        $this->admin = $this->makeUser('admin', ['ROLE_ADMIN'], null);
        $this->product = $this->makeProduct('A', 100.0);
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

    // --- client-specific price ---------------------------------------------------

    public function testClientPriceReplacesTheCatalogPrice(): void
    {
        $this->makeClientPrice($this->company, $this->product, 80.0);
        $this->em->flush();

        $r = $this->order($this->customer, $this->product, 2);

        self::assertSame(201, $r['status'], json_encode($r['body']));
        $item = $r['body']['items'][0];
        self::assertEquals(80.0, $item['unitPrice']);
        self::assertEquals(100.0, $item['originalUnitPrice'], 'The catalog price is the reference.');
        self::assertEquals(20.0, $item['discountPercent']);
        self::assertEquals(160.0, $item['subtotal']);
        self::assertEquals(160.0, $r['body']['totalAmount']);
        self::assertEquals(200.0, $r['body']['subtotalBeforeDiscount']);
        self::assertEquals(40.0, $r['body']['totalDiscount']);
        self::assertSame(1, (int) $this->itemRow((int) $r['body']['id'])['is_custom_price']);
        self::assertSame(160.0, $this->amountSpent($this->company), 'The budget is debited with what the client pays.');
    }

    public function testTheCatalogueShowsTheClientPriceTheOrderCharges(): void
    {
        $this->makeClientPrice($this->company, $this->product, 80.0);
        $this->makeDiscount('Campaign', '-10.0000');
        $this->em->flush();

        $shown = $this->request('GET', '/api/v1/products/' . $this->product->getId(), $this->customer);
        $charged = $this->order($this->customer, $this->product, 1);

        self::assertSame(200, $shown['status'], json_encode($shown['body']));
        self::assertSame(201, $charged['status'], json_encode($charged['body']));
        // Old shop: "Your price" next to the "Regular price".
        self::assertTrue($shown['body']['hasCustomerPrice']);
        self::assertEquals(100.0, $shown['body']['price'], 'Regular price');
        // 80.00 - round(8.00) = 72.00, the same chain as the order line
        self::assertEquals(72.0, $shown['body']['discountedPrice']);
        self::assertEquals($charged['body']['items'][0]['unitPrice'], $shown['body']['discountedPrice']);

        $other = $this->makeUser('other', ['ROLE_CLIENT'], $this->attached($this->other));
        $this->em->flush();
        $forOthers = $this->request('GET', '/api/v1/products/' . $this->product->getId(), $other);
        self::assertFalse($forOthers['body']['hasCustomerPrice'], 'Another company does not see it.');
        self::assertNull($forOthers['body']['discountedPrice']);
    }

    public function testClientPriceWithItsOwnDiscountPercentage(): void
    {
        $this->makeClientPrice($this->company, $this->product, 80.0)->setDiscountPercentage(25.0);
        $this->em->flush();

        $r = $this->order($this->customer, $this->product, 1);

        self::assertSame(201, $r['status'], json_encode($r['body']));
        self::assertEquals(60.0, $r['body']['items'][0]['unitPrice']);
        self::assertEquals(40.0, $r['body']['items'][0]['discountPercent']);
        self::assertEquals(60.0, $r['body']['totalAmount']);
    }

    /** @return iterable<string, array{?string, ?string, float}> */
    public static function validityWindows(): iterable
    {
        yield 'valid now' => ['-1 day', '+1 day', 80.0];
        yield 'open ended' => [null, null, 80.0];
        yield 'not started yet' => ['+1 day', null, 100.0];
        yield 'expired' => ['-10 days', '-1 day', 100.0];
    }

    #[DataProvider('validityWindows')]
    public function testClientPriceAppliesOnlyInsideItsValidityWindow(?string $from, ?string $until, float $expectedUnitPrice): void
    {
        $this->makeClientPrice($this->company, $this->product, 80.0)
            ->setValidFrom($from !== null ? new \DateTime($from) : null)
            ->setValidUntil($until !== null ? new \DateTime($until) : null);
        $this->em->flush();

        $r = $this->order($this->customer, $this->product, 1);

        self::assertSame(201, $r['status'], json_encode($r['body']));
        self::assertEquals($expectedUnitPrice, $r['body']['items'][0]['unitPrice']);
        self::assertSame($expectedUnitPrice === 80.0 ? 1 : 0, (int) $this->itemRow((int) $r['body']['id'])['is_custom_price']);
    }

    public function testAnotherClientsPriceIsNotApplied(): void
    {
        $this->makeClientPrice($this->other, $this->product, 10.0);
        $this->em->flush();

        $r = $this->order($this->customer, $this->product, 1);

        self::assertSame(201, $r['status'], json_encode($r['body']));
        self::assertEquals(100.0, $r['body']['items'][0]['unitPrice']);
        self::assertEquals(0.0, $r['body']['items'][0]['discountPercent']);
    }

    public function testAPlacedOrderKeepsItsPricesWhenStaffSaveIt(): void
    {
        $placed = $this->order($this->customer, $this->product, 2);
        self::assertSame(201, $placed['status'], json_encode($placed['body']));
        self::assertSame(200.0, $this->amountSpent($this->company));

        // Prices change after the order was placed: a customer price and a campaign.
        $this->company = $this->attached($this->company);
        $this->makeClientPrice($this->company, $this->attached($this->product), 60.0);
        $this->makeDiscount('Later campaign', '-50.0000');
        $this->em->flush();

        $saved = $this->request('PATCH', '/api/v1/orders/' . $placed['body']['id'], $this->admin, ['notes' => 'checked by staff']);
        self::assertSame(200, $saved['status'], json_encode($saved['body']));
        self::assertEquals(100.0, $saved['body']['items'][0]['unitPrice'], 'The placed order is a frozen copy.');
        self::assertEquals(200.0, $saved['body']['totalAmount']);

        // Cancelling credits back exactly what was debited.
        $cancelled = $this->request('PATCH', '/api/v1/orders/' . $placed['body']['id'], $this->admin, [
            'status' => 'canceled',
            'cancellationReason' => 'Test',
        ]);
        self::assertSame(200, $cancelled['status'], json_encode($cancelled['body']));
        self::assertSame(0.0, $this->amountSpent($this->company));
    }

    public function testClientPriceAboveCatalogIsChargedWithoutADiscount(): void
    {
        $this->makeClientPrice($this->company, $this->product, 120.0);
        $this->em->flush();

        $r = $this->order($this->customer, $this->product, 1);

        self::assertSame(201, $r['status'], json_encode($r['body']));
        self::assertEquals(120.0, $r['body']['items'][0]['unitPrice']);
        self::assertEquals(0.0, $r['body']['items'][0]['discountPercent']);
        self::assertEquals(0.0, $r['body']['totalDiscount']);
        self::assertEquals(120.0, $r['body']['totalAmount']);
    }

    public function testCampaignDiscountAppliesOnTopOfTheClientPrice(): void
    {
        $this->makeClientPrice($this->company, $this->product, 80.0);
        $this->makeDiscount('Ten off', '-10.0000');
        $this->em->flush();

        $r = $this->order($this->customer, $this->product, 1);

        self::assertSame(201, $r['status'], json_encode($r['body']));
        $item = $r['body']['items'][0];
        self::assertEquals(72.0, $item['unitPrice'], '80.00 less 10 %.');
        self::assertEquals(100.0, $item['originalUnitPrice']);
        self::assertEquals(28.0, $item['discountPercent'], 'Shown against the catalog price.');
    }

    public function testMarkupThenDiscountComposeOnTheClientPrice(): void
    {
        $this->makeClientPrice($this->company, $this->product, 80.0);
        $this->makeDiscount('Markup', '10.0000');
        $this->makeDiscount('Quarter off', '-25.0000');
        $this->em->flush();

        $r = $this->order($this->customer, $this->product, 2);

        self::assertSame(201, $r['status'], json_encode($r['body']));
        $item = $r['body']['items'][0];
        self::assertEquals(66.0, $item['unitPrice'], '80.00 plus 10 % is 88.00, less 25 % is 66.00.');
        self::assertEquals(88.0, $item['originalUnitPrice'], 'The marked-up price is the reference.');
        self::assertEquals(25.0, $item['discountPercent']);
        self::assertEquals(132.0, $r['body']['totalAmount']);
        self::assertEquals(176.0, $r['body']['subtotalBeforeDiscount']);
        self::assertEquals(44.0, $r['body']['totalDiscount']);
        self::assertSame(132.0, $this->amountSpent($this->company));
    }

    public function testClientPriceIsNotRoundedAwayFromCents(): void
    {
        // 15 % off 9.99 is 8.4915: the client pays 8.49 per piece.
        $cheap = $this->makeProduct('CHEAP', 9.99);
        $this->makeClientPrice($this->company, $cheap, 9.99)->setDiscountPercentage(15.0);
        $this->em->flush();

        $r = $this->order($this->customer, $cheap, 1);
        self::assertSame(201, $r['status'], json_encode($r['body']));

        $unitPrice = $r['body']['items'][0]['unitPrice'];

        self::assertSame(8.49, (float) $unitPrice);
    }

    public function testQuantityAboveTheProductOrderLimitIsRejected(): void
    {
        $limited = $this->makeProduct('LIMIT', 10.0)->setQuoteItemLimit(5);
        $this->em->flush();

        $over = $this->order($this->customer, $limited, 6);
        self::assertSame(422, $over['status'], json_encode($over['body']));
        self::assertSame(['items[0].quantity'], array_column($over['body']['violations'] ?? [], 'propertyPath'));
        self::assertSame(0, $this->orderCountOf($this->customer));
        self::assertSame(0.0, $this->amountSpent($this->company));

        $atLimit = $this->order($this->customer, $limited, 5);
        self::assertSame(201, $atLimit['status'], json_encode($atLimit['body']));
        self::assertSame(5, $atLimit['body']['items'][0]['quantity']);
    }

    public function testQuantityIsRoundedUpToTheOrderStepButNotPastTheLimit(): void
    {
        $stepped = $this->makeProduct('STEP', 10.0)->setQtyStep(5)->setQuoteItemLimit(12);
        // A second product: the company's first order already counts against the
        // limit of the first one for 14 days.
        $other = $this->makeProduct('STEP2', 10.0)->setQtyStep(5)->setQuoteItemLimit(12);
        $this->em->flush();

        $rounded = $this->order($this->customer, $stepped, 7);
        self::assertSame(201, $rounded['status'], json_encode($rounded['body']));
        self::assertSame(10, $rounded['body']['items'][0]['quantity']);

        // 11 would round to 15; the webshop stops at the limit and so does the API.
        $clamped = $this->order($this->customer, $other, 11);
        self::assertSame(201, $clamped['status'], json_encode($clamped['body']));
        self::assertSame(12, $clamped['body']['items'][0]['quantity']);
    }

    public function testOrderTotalIsAnAmountInCents(): void
    {
        $cheap = $this->makeProduct('CENT', 0.1);
        $this->em->flush();

        $r = $this->order($this->customer, $cheap, 3);
        self::assertSame(201, $r['status'], json_encode($r['body']));

        $total = $r['body']['totalAmount'];

        self::assertSame(0.3, (float) $total);
    }

    // --- quantity step ------------------------------------------------------------

    /** @return iterable<string, array{?int, int, int}> */
    public static function quantitySteps(): iterable
    {
        yield 'no step' => [null, 7, 7];
        yield 'step of one' => [1, 7, 7];
        yield 'rounded up to the next pack' => [5, 7, 10];
        yield 'already a full pack' => [5, 10, 10];
        yield 'one piece of a pack of twelve' => [12, 1, 12];
    }

    #[DataProvider('quantitySteps')]
    public function testQuantityIsRoundedUpToTheProductStep(?int $step, int $ordered, int $expected): void
    {
        $packed = $this->makeProduct('PACK', 2.0)->setQtyStep($step);
        $this->em->flush();

        $r = $this->order($this->customer, $packed, $ordered);

        self::assertSame(201, $r['status'], json_encode($r['body']));
        self::assertSame($expected, $r['body']['items'][0]['quantity']);
        self::assertEquals($expected * 2.0, $r['body']['totalAmount']);
        self::assertSame($expected * 2.0, $this->amountSpent($this->company));
    }

    // --- tax ----------------------------------------------------------------------

    public function testTaxFollowsTheCountryOfTheDeliveryAddress(): void
    {
        $country = $this->makeCountry('T20', '20.00');
        $this->makeAddress($this->company, 'Tax Street 1', $country);
        $this->em->flush();

        $r = $this->order($this->customer, $this->product, 3);

        self::assertSame(201, $r['status'], json_encode($r['body']));
        $item = $r['body']['items'][0];
        self::assertEquals(20.0, $item['taxPercent']);
        self::assertEquals(60.0, $item['taxAmount']);
        self::assertEquals(60.0, $r['body']['totalTax']);
        self::assertEquals(300.0, $r['body']['totalAmount'], 'The total is net; tax is reported separately.');
        self::assertSame(300.0, $this->amountSpent($this->company), 'The budget counts net amounts.');
    }

    public function testTaxIsCalculatedOnTheDiscountedPriceAndRoundedToCents(): void
    {
        $country = $this->makeCountry('T19', '19.00');
        $this->makeAddress($this->company, 'Tax Street 2', $country);
        $cheap = $this->makeProduct('TAXED', 9.99);
        $this->makeDiscount('Ten off', '-10.0000');
        $this->em->flush();

        $r = $this->order($this->customer, $cheap, 3);

        self::assertSame(201, $r['status'], json_encode($r['body']));
        $item = $r['body']['items'][0];
        self::assertEquals(8.99, $item['unitPrice'], '9.99 less 10 % is 8.991.');
        self::assertEqualsWithDelta(26.97, $item['subtotal'], 0.0001);
        self::assertEquals(5.12, $item['taxAmount'], '19 % of 26.97 is 5.1243.');
        self::assertEquals(5.12, $r['body']['totalTax']);
    }

    public function testSelectedShippingAddressDecidesTheTaxRate(): void
    {
        $first = $this->makeAddress($this->company, 'First Street 1', $this->makeCountry('T20', '20.00'));
        $second = $this->makeAddress($this->company, 'Second Street 2', $this->makeCountry('T07', '7.00'));
        $this->em->flush();

        $r = $this->order($this->customer, $this->product, 1, ['shippingAddressId' => $second->getId()]);

        self::assertSame(201, $r['status'], json_encode($r['body']));
        self::assertEquals(7.0, $r['body']['items'][0]['taxPercent']);
        self::assertEquals(7.0, $r['body']['totalTax']);
        self::assertSame($second->getId(), $r['body']['shippingAddressId']);
        self::assertStringContainsString('Second Street 2', (string) $r['body']['shippingAddress']);
        self::assertNotSame($first->getId(), $r['body']['shippingAddressId']);
    }

    public function testShippingAddressOfAnotherClientIsRefusedWhenPlacingAndDroppedFromADraft(): void
    {
        $this->makeAddress($this->company, 'Own Street 1', $this->makeCountry('T20', '20.00'));
        $foreign = $this->makeAddress($this->other, 'Foreign Street 9', $this->makeCountry('T00', '0.00'));
        $this->em->flush();

        $r = $this->order($this->customer, $this->product, 1, ['shippingAddressId' => $foreign->getId()]);
        self::assertSame(400, $r['status'], json_encode($r['body']));
        self::assertStringContainsString('not an active delivery address', (string) ($r['body']['detail'] ?? ''));
        self::assertSame(0, $this->orderCountOf($this->customer));
        self::assertSame(0.0, $this->amountSpent($this->company));

        // A draft is only a cart: the foreign address is dropped and the tax falls back
        // to the company's own delivery address.
        $draft = $this->order($this->customer, $this->product, 1, ['isDraft' => true, 'shippingAddressId' => $foreign->getId()]);
        self::assertSame(201, $draft['status'], json_encode($draft['body']));
        self::assertNull($draft['body']['shippingAddressId'] ?? null, 'The foreign address is dropped.');
        self::assertStringNotContainsString('Foreign Street 9', (string) ($draft['body']['shippingAddress'] ?? ''));
        self::assertEquals(20.0, $draft['body']['items'][0]['taxPercent']);
    }

    public function testInactiveOrBillingOnlyAddressesDoNotDecideTheFallbackTax(): void
    {
        $this->makeAddress($this->company, 'Closed Street 1', $this->makeCountry('T20', '20.00'))->setIsActive(false);
        $this->makeAddress($this->company, 'Billing Street 2', $this->makeCountry('T19', '19.00'), false, true);
        $this->em->flush();

        $r = $this->order($this->customer, $this->product, 1);

        self::assertSame(201, $r['status'], json_encode($r['body']));
        self::assertEquals(0.0, $r['body']['items'][0]['taxPercent']);
        self::assertEquals(0.0, $r['body']['totalTax']);
    }

    public function testNoDeliveryAddressMeansNoTax(): void
    {
        $r = $this->order($this->customer, $this->product, 1);

        self::assertSame(201, $r['status'], json_encode($r['body']));
        self::assertEquals(0.0, $r['body']['items'][0]['taxPercent']);
        self::assertEquals(0.0, $r['body']['items'][0]['taxAmount']);
        self::assertEquals(0.0, $r['body']['totalTax']);
    }

    // --- budget -------------------------------------------------------------------

    public function testOrderExactlyAtTheLimitIsAcceptedAndTheNextCentIsNot(): void
    {
        $cent = $this->makeProduct('ONECENT', 0.01);
        $this->em->flush();

        $full = $this->order($this->customer, $this->product, 10); // 1000.00 of 1000.00
        self::assertSame(201, $full['status'], json_encode($full['body']));
        self::assertSame(1000.0, $this->amountSpent($this->company));

        $over = $this->order($this->customer, $cent, 1);
        self::assertSame(400, $over['status'], json_encode($over['body']));
        self::assertStringContainsString('purchase limit', (string) ($over['body']['detail'] ?? ''));
        self::assertSame(1000.0, $this->amountSpent($this->company));
        self::assertSame(1, $this->orderCountOf($this->customer), 'The rejected order is not stored.');
    }

    public function testLimitCountsOpenOrdersCumulatively(): void
    {
        self::assertSame(201, $this->order($this->customer, $this->product, 6)['status']);
        self::assertSame(600.0, $this->amountSpent($this->company));

        $r = $this->order($this->customer, $this->product, 5); // 600 + 500 > 1000
        self::assertSame(400, $r['status'], json_encode($r['body']));
        self::assertSame(600.0, $this->amountSpent($this->company));

        self::assertSame(201, $this->order($this->customer, $this->product, 4)['status']);
        self::assertSame(1000.0, $this->amountSpent($this->company));
    }

    public function testLimitIsCheckedAgainstTheDiscountedTotal(): void
    {
        $this->makeDiscount('Half off', '-50.0000');
        $this->em->flush();

        // 20 x 100.00 would be 2000.00; with 50 % off it is exactly the limit.
        $r = $this->order($this->customer, $this->product, 20);

        self::assertSame(201, $r['status'], json_encode($r['body']));
        self::assertEquals(1000.0, $r['body']['totalAmount']);
        self::assertSame(1000.0, $this->amountSpent($this->company));
    }

    /** @return iterable<string, array{?string}> */
    public static function unlimitedLimits(): iterable
    {
        yield 'no limit set' => [null];
        yield 'limit of zero' => ['0.00'];
    }

    #[DataProvider('unlimitedLimits')]
    public function testClientWithoutALimitIsUnlimitedButStillTracked(?string $limit): void
    {
        $this->em->getConnection()->executeStatement(
            'UPDATE client SET purchase_limit = :l, amount_spent = NULL WHERE id = :id',
            ['l' => $limit, 'id' => $this->company->getId()]
        );

        $r = $this->order($this->customer, $this->product, 500); // 50000.00

        self::assertSame(201, $r['status'], json_encode($r['body']));
        self::assertSame(50000.0, $this->amountSpent($this->company));
    }

    public function testAdminMayExceedTheLimitOnBehalfOfACustomer(): void
    {
        $r = $this->request('POST', '/api/v1/orders', $this->admin, [
            'isDraft' => false,
            'status' => 'new',
            'user' => $this->iri($this->customer),
            'items' => [['product' => $this->iri($this->product), 'quantity' => 15]],
        ]);

        self::assertSame(201, $r['status'], json_encode($r['body']));
        self::assertSame($this->customer->getId(), (int) $this->orderRow((int) $r['body']['id'])['user_id']);
        self::assertSame(1500.0, $this->amountSpent($this->company), 'The ledger still records the order.');

        // The customer is over the limit now and cannot add to it.
        $own = $this->order($this->customer, $this->product, 1);
        self::assertSame(400, $own['status'], json_encode($own['body']));
        self::assertSame(1500.0, $this->amountSpent($this->company));
    }

    public function testCustomerCannotAttributeAnOrderToAnotherUser(): void
    {
        $colleague = $this->makeUser('colleague', ['ROLE_CLIENT'], $this->company);
        $stranger = $this->makeUser('stranger', ['ROLE_CLIENT'], $this->other);
        $this->em->flush();

        $r = $this->request('POST', '/api/v1/orders', $this->customer, [
            'isDraft' => false,
            'user' => $this->iri($colleague),
            'items' => [['product' => $this->iri($this->product), 'quantity' => 2]],
        ] + $this->placement($this->em, $this->company));
        self::assertSame(201, $r['status'], json_encode($r['body']));
        self::assertSame($this->customer->getId(), (int) $this->orderRow((int) $r['body']['id'])['user_id']);
        self::assertSame(0, $this->orderCountOf($colleague));
        self::assertSame(200.0, $this->amountSpent($this->company));

        // A user of another company is not even resolvable.
        $r = $this->request('POST', '/api/v1/orders', $this->customer, [
            'isDraft' => false,
            'user' => $this->iri($stranger),
            'items' => [['product' => $this->iri($this->product), 'quantity' => 2]],
        ] + $this->placement($this->em, $this->company));
        self::assertSame(400, $r['status'], json_encode($r['body']));
        self::assertSame(0, $this->orderCountOf($stranger));
        self::assertSame(0.0, $this->amountSpent($this->other), 'The other client is not charged.');
        self::assertSame(200.0, $this->amountSpent($this->company));
    }

    public function testUserWithoutACompanyCannotPlaceAnOrder(): void
    {
        $loner = $this->makeUser('loner', ['ROLE_CLIENT'], null);
        $this->makeClientPrice($this->company, $this->product, 80.0);
        $this->em->flush();

        // No company, so no delivery address it could be delivered to.
        $r = $this->order($loner, $this->product, 2, $this->placementTypes($this->em));
        self::assertSame(400, $r['status'], json_encode($r['body']));
        self::assertSame(0, $this->orderCountOf($loner));

        // A cart is priced at the catalogue price and debits nobody.
        $draft = $this->order($loner, $this->product, 2, ['isDraft' => true]);
        self::assertSame(201, $draft['status'], json_encode($draft['body']));
        self::assertEquals(100.0, $draft['body']['items'][0]['unitPrice']);
        self::assertEquals(200.0, $draft['body']['totalAmount']);
        self::assertSame(0.0, $this->amountSpent($this->company));
    }

    public function testAdminMayOrderAnUnavailableProductForACustomer(): void
    {
        // Phone orders and corrections: staff are exempt from the availability rule.
        $this->em->getConnection()->executeStatement('UPDATE product SET in_stock = 0 WHERE id = :id', ['id' => $this->product->getId()]);

        $customer = $this->order($this->customer, $this->product, 1);
        self::assertSame(400, $customer['status'], json_encode($customer['body']));
        self::assertSame(0.0, $this->amountSpent($this->company));

        $r = $this->request('POST', '/api/v1/orders', $this->admin, [
            'isDraft' => false,
            'status' => 'new',
            'user' => $this->iri($this->customer),
            'items' => [['product' => $this->iri($this->product), 'quantity' => 1]],
        ]);
        self::assertSame(201, $r['status'], json_encode($r['body']));
        self::assertSame(100.0, $this->amountSpent($this->company));
    }

    // --- submitted prices are a snapshot --------------------------------------------

    public function testLaterPriceChangesDoNotTouchASubmittedOrder(): void
    {
        $r = $this->order($this->customer, $this->product, 2);
        self::assertSame(201, $r['status'], json_encode($r['body']));
        $orderId = (int) $r['body']['id'];

        $this->em->getConnection()->executeStatement('UPDATE product SET price = 250 WHERE id = :id', ['id' => $this->product->getId()]);

        $read = $this->request('GET', '/api/v1/orders/' . $orderId, $this->customer);
        self::assertSame(200, $read['status'], json_encode($read['body']));
        self::assertEquals(200.0, $read['body']['totalAmount']);
        self::assertEquals(100.0, $read['body']['items'][0]['unitPrice']);
        self::assertSame(200.0, $this->amountSpent($this->company));
    }

    public function testAdminSavesOfAPlacedOrderKeepItsPricesTaxAndBudget(): void
    {
        $country = $this->makeCountry('T10', '10.00');
        $address = $this->makeAddress($this->company, 'Snapshot Street 1', $country);
        $this->em->flush();
        $placed = $this->order($this->customer, $this->product, 2, ['shippingAddressId' => $address->getId()]);
        self::assertSame(201, $placed['status'], json_encode($placed['body']));
        $orderId = (int) $placed['body']['id'];
        self::assertSame(200.0, $this->amountSpent($this->company));

        // After the order was placed the price, the tax rate and the address change.
        $conn = $this->em->getConnection();
        $conn->executeStatement('UPDATE product SET price = 250 WHERE id = :id', ['id' => $this->product->getId()]);
        $conn->executeStatement('UPDATE tax_type SET percent = 30 WHERE id = :id', ['id' => $country->getTaxType()->getId()]);
        $conn->executeStatement('UPDATE address SET street = :s WHERE id = :id', ['s' => 'Moved Street 9', 'id' => $address->getId()]);

        $saved = $this->request('PATCH', '/api/v1/orders/' . $orderId, $this->admin, ['status' => 'in_process', 'notes' => 'Checked']);
        self::assertSame(200, $saved['status'], json_encode($saved['body']));

        $row = $this->orderRow($orderId);
        self::assertSame('in_process', $row['status']);
        self::assertEquals(200.0, $row['total_amount'], 'not re-priced at today\'s price');
        self::assertEquals(20.0, $row['total_tax'], 'not re-taxed at today\'s rate');
        self::assertStringContainsString('Snapshot Street 1', (string) $row['shipping_address'], 'the address text stays as placed');
        $item = $this->itemRow($orderId);
        self::assertEquals(100.0, $item['unit_price']);
        self::assertEquals(10.0, $item['tax_percent']);
        self::assertSame(200.0, $this->amountSpent($this->company));

        // Cancelling credits exactly what was debited.
        $cancelled = $this->request('PATCH', '/api/v1/orders/' . $orderId, $this->admin, ['status' => 'canceled', 'cancellationReason' => 'Test']);
        self::assertSame(200, $cancelled['status'], json_encode($cancelled['body']));
        self::assertEquals(200.0, $this->orderRow($orderId)['total_amount']);
        self::assertSame(0.0, $this->amountSpent($this->company));
    }

    public function testTheItemsOfAPlacedOrderAreLockedForAdministratorsToo(): void
    {
        $placed = $this->order($this->customer, $this->product, 2);
        self::assertSame(201, $placed['status'], json_encode($placed['body']));
        $orderId = (int) $placed['body']['id'];
        $line = $placed['body']['items'][0];

        $changes = [
            'another line' => ['items' => [$line['@id'], ['product' => $this->iri($this->product), 'quantity' => 1]]],
            'the line with a new quantity' => ['items' => [['product' => $this->iri($this->product), 'quantity' => 5]]],
            'no lines' => ['items' => []],
        ];
        foreach ($changes as $label => $body) {
            $r = $this->request('PATCH', '/api/v1/orders/' . $orderId, $this->admin, $body);
            self::assertSame(403, $r['status'], $label . ': ' . json_encode($r['body']));
        }

        self::assertSame(2, (int) $this->itemRow($orderId)['quantity']);
        self::assertEquals(200.0, $this->orderRow($orderId)['total_amount']);
        self::assertSame(200.0, $this->amountSpent($this->company));
    }

    // --- what placing an order needs, and what it keeps ---------------------------

    /**
     * Like the checkout: an order is placed only with an active delivery address of
     * its company and an available delivery and payment type. Nothing is debited
     * for a refused order.
     */
    public function testPlacingNeedsAnActiveDeliveryAddressOfTheCompanyAndAvailableTypes(): void
    {
        $types = $this->placementTypes($this->em);
        $active = $this->makeAddress($this->company, 'Active Street 1', null);
        $closed = $this->makeAddress($this->company, 'Closed Street 2', null)->setIsActive(false);
        $invoiceOnly = $this->makeAddress($this->company, 'Invoice Street 3', null, false, true);
        $foreign = $this->makeAddress($this->other, 'Foreign Street 4', null);
        $retiredDelivery = (new DeliveryType())->setName('Retired delivery -' . $this->suffix)->setIsActive(false);
        $retiredPayment = (new PaymentType())->setName('Retired payment -' . $this->suffix)->setIsActive(false);
        $this->em->persist($retiredDelivery);
        $this->em->persist($retiredPayment);
        $this->em->flush();

        $refused = [
            'no delivery address' => ['shippingAddressId' => null] + $types,
            'a switched-off address' => ['shippingAddressId' => $closed->getId()] + $types,
            'an invoice-only address' => ['shippingAddressId' => $invoiceOnly->getId()] + $types,
            'another company\'s address' => ['shippingAddressId' => $foreign->getId()] + $types,
            'no delivery type' => ['shippingAddressId' => $active->getId(), 'deliveryType' => null] + $types,
            'a retired delivery type' => ['shippingAddressId' => $active->getId(), 'deliveryType' => '/api/v1/delivery_types/' . $retiredDelivery->getId()] + $types,
            'no payment type' => ['shippingAddressId' => $active->getId(), 'paymentType' => null] + $types,
            'a retired payment type' => ['shippingAddressId' => $active->getId(), 'paymentType' => '/api/v1/payment_types/' . $retiredPayment->getId()] + $types,
        ];
        foreach ($refused as $label => $placement) {
            $r = $this->order($this->customer, $this->product, 1, $placement);
            self::assertSame(400, $r['status'], $label . ': ' . json_encode($r['body']));
        }
        self::assertSame(0, $this->orderCountOf($this->customer));
        self::assertSame(0.0, $this->amountSpent($this->company));

        // A cart needs none of it.
        $draft = $this->order($this->customer, $this->product, 1, ['isDraft' => true, 'shippingAddressId' => null, 'deliveryType' => null, 'paymentType' => null]);
        self::assertSame(201, $draft['status'], json_encode($draft['body']));

        $placed = $this->order($this->customer, $this->product, 1, ['shippingAddressId' => $active->getId()] + $types);
        self::assertSame(201, $placed['status'], json_encode($placed['body']));
    }

    /**
     * A placed order keeps the delivery address it was placed with: the country that
     * decided the tax and decides the delivery charge, and the address fields for the
     * DHL booking. Editing or deleting the address row afterwards changes neither.
     */
    public function testAPlacedOrderKeepsTheDeliveryAddressItWasPlacedWith(): void
    {
        $country = $this->makeCountry('T10', '10.00');
        $address = $this->makeAddress($this->company, 'Placed Street 1', $country)->setName('Goods In')->setPhone('+43 1 234');
        $this->em->flush();

        $placed = $this->order($this->customer, $this->product, 1, ['shippingAddressId' => $address->getId()]);
        self::assertSame(201, $placed['status'], json_encode($placed['body']));
        $orderId = (int) $placed['body']['id'];

        $row = $this->orderRow($orderId);
        self::assertSame($country->getId(), (int) $row['shipping_country_id']);
        $snapshot = json_decode((string) $row['shipping_address_snapshot'], true);
        self::assertSame('Placed Street 1', $snapshot['street']);
        self::assertSame('Goods In', $snapshot['name']);
        self::assertSame('+43 1 234', $snapshot['phone']);
        self::assertSame($country->getCode(), $snapshot['countryCode']);

        // The customer moves the address to another country, then deletes it.
        $elsewhere = $this->makeCountry('T25', '25.00');
        $this->em->flush();
        $conn = $this->em->getConnection();
        $conn->executeStatement('UPDATE address SET street = :s, country_id = :c WHERE id = :id', ['s' => 'Moved Street 9', 'c' => $elsewhere->getId(), 'id' => $address->getId()]);
        $conn->executeStatement('DELETE FROM address WHERE id = :id', ['id' => $address->getId()]);

        $this->em->clear();
        $order = $this->em->find(Order::class, $orderId);
        self::assertSame($country->getId(), $order->getShippingCountry()?->getId());
        self::assertNotNull(
            self::getContainer()->get(DeliveryCostCalculator::class)->forOrder($order),
            'the delivery charge still has the country the order was placed with'
        );

        // An administrator's save leaves it as placed.
        $saved = $this->request('PATCH', '/api/v1/orders/' . $orderId, $this->admin, ['status' => 'in_process']);
        self::assertSame(200, $saved['status'], json_encode($saved['body']));
        $after = $this->orderRow($orderId);
        self::assertSame($row['shipping_address_snapshot'], $after['shipping_address_snapshot']);
        self::assertSame($row['shipping_address'], $after['shipping_address']);
        self::assertEquals(10.0, $this->itemRow($orderId)['tax_percent']);
    }

    // --- single-client checkout ---------------------------------------------------

    public function testCheckoutForTheOwnCompanyCreatesOnePricedOrder(): void
    {
        $delivery = $this->makeAddress($this->company, 'Checkout Street 1', $this->makeCountry('T20', '20.00'));
        $this->makeAddress($this->company, 'Invoice Street 2', null, false, true);
        $this->makeClientPrice($this->company, $this->product, 80.0);
        $this->em->flush();

        $r = $this->request('POST', '/api/v1/orders/checkout', $this->customer, $this->placementTypes($this->em) + [
            'isDraft' => false,
            'customerReference' => 'PO-' . $this->suffix,
            'groups' => [[
                'onBehalfOfClient' => null,
                'shippingAddressId' => $delivery->getId(),
                'items' => [['product' => $this->iri($this->product), 'quantity' => 2]],
            ]],
        ]);

        self::assertSame(201, $r['status'], json_encode($r['body']));
        self::assertMatchesRegularExpression('/^CHK-\d{8}-[A-Z0-9]+$/', (string) $r['body']['checkoutReference']);
        self::assertCount(1, $r['body']['orders']);
        $order = $r['body']['orders'][0];
        self::assertSame('new', $order['status']);
        self::assertSame($r['body']['checkoutReference'], $order['checkoutReference']);
        self::assertSame('PO-' . $this->suffix, $order['customerReference']);
        self::assertEquals(160.0, $order['totalAmount']);
        self::assertEquals(32.0, $order['totalTax']);
        self::assertEquals(80.0, $order['items'][0]['unitPrice']);
        self::assertStringContainsString('Checkout Street 1', (string) $order['shippingAddress']);
        self::assertStringContainsString('Invoice Street 2', (string) $order['billingAddress']);
        self::assertSame(160.0, $this->amountSpent($this->company));
        self::assertSame(1, $this->orderCountOf($this->customer));
    }

    public function testCheckoutAsDraftNeedsNoAddressAndDebitsNothing(): void
    {
        $r = $this->request('POST', '/api/v1/orders/checkout', $this->customer, [
            'isDraft' => true,
            'groups' => [['items' => [['product' => $this->iri($this->product), 'quantity' => 50]]]],
        ]);

        self::assertSame(201, $r['status'], json_encode($r['body']));
        self::assertSame('draft', $r['body']['orders'][0]['status']);
        self::assertEquals(5000.0, $r['body']['orders'][0]['totalAmount']);
        self::assertSame(0.0, $this->amountSpent($this->company));
    }

    public function testCheckoutOverTheLimitCreatesNothing(): void
    {
        $delivery = $this->makeAddress($this->company, 'Checkout Street 1', null);
        $this->em->flush();

        $r = $this->request('POST', '/api/v1/orders/checkout', $this->customer, $this->placementTypes($this->em) + [
            'isDraft' => false,
            'groups' => [[
                'shippingAddressId' => $delivery->getId(),
                'items' => [['product' => $this->iri($this->product), 'quantity' => 11]],
            ]],
        ]);

        self::assertSame(400, $r['status'], json_encode($r['body']));
        self::assertStringContainsString('purchase limit', (string) ($r['body']['detail'] ?? ''));
        self::assertSame(0, $this->orderCountOf($this->customer));
        self::assertSame(0.0, $this->amountSpent($this->company));
    }

    /** @return iterable<string, array{string}> */
    public static function invalidCheckoutPayloads(): iterable
    {
        yield 'empty body' => [''];
        yield 'malformed JSON' => ['{"groups": ['];
        yield 'a list instead of an object' => ['[1, 2]'];
        yield 'no groups' => ['{}'];
        yield 'empty groups' => ['{"groups": []}'];
        yield 'groups is not a list' => ['{"groups": {"a": 1}}'];
        yield 'group is not an object' => ['{"groups": ["x"]}'];
        yield 'isDraft is not a boolean' => ['{"isDraft": "yes", "groups": [{"items": []}]}'];
        yield 'no shipping address on a real order' => ['{"isDraft": false, "groups": [{"items": [{"product": "%product%", "quantity": 1}]}]}'];
        yield 'no items' => ['{"isDraft": true, "groups": [{"items": []}]}'];
        yield 'item without product' => ['{"isDraft": true, "groups": [{"items": [{"quantity": 1}]}]}'];
        yield 'quantity of zero' => ['{"isDraft": true, "groups": [{"items": [{"product": "%product%", "quantity": 0}]}]}'];
        yield 'negative quantity' => ['{"isDraft": true, "groups": [{"items": [{"product": "%product%", "quantity": -2}]}]}'];
        yield 'fractional quantity' => ['{"isDraft": true, "groups": [{"items": [{"product": "%product%", "quantity": 1.5}]}]}'];
        yield 'quantity as text' => ['{"isDraft": true, "groups": [{"items": [{"product": "%product%", "quantity": "many"}]}]}'];
        yield 'unknown product' => ['{"isDraft": true, "groups": [{"items": [{"product": "/api/v1/products/999999999", "quantity": 1}]}]}'];
        yield 'product is not an IRI' => ['{"isDraft": true, "groups": [{"items": [{"product": 12, "quantity": 1}]}]}'];
        yield 'IRI of another resource' => ['{"isDraft": true, "groups": [{"items": [{"product": "/api/v1/clients/%client%", "quantity": 1}]}]}'];
        yield 'shipping address id as text' => ['{"isDraft": true, "groups": [{"shippingAddressId": "abc", "items": [{"product": "%product%", "quantity": 1}]}]}'];
        yield 'unknown shipping address' => ['{"isDraft": true, "groups": [{"shippingAddressId": 999999999, "items": [{"product": "%product%", "quantity": 1}]}]}'];
        yield 'same client twice' => ['{"isDraft": true, "groups": [{"items": [{"product": "%product%", "quantity": 1}]}, {"items": [{"product": "%product%", "quantity": 1}]}]}'];
    }

    #[DataProvider('invalidCheckoutPayloads')]
    public function testInvalidCheckoutPayloadIsABadRequestAndCreatesNothing(string $body): void
    {
        $body = strtr($body, [
            '%product%' => $this->iri($this->product),
            '%client%' => (string) $this->company->getId(),
        ]);

        $r = $this->request('POST', '/api/v1/orders/checkout', $this->customer, null, $body);

        self::assertSame(400, $r['status'], json_encode($r['body']));
        self::assertSame(0, $this->orderCountOf($this->customer));
        self::assertSame(0.0, $this->amountSpent($this->company));
    }

    public function testCheckoutNeedsAuthentication(): void
    {
        $payload = ['isDraft' => true, 'groups' => [['items' => [['product' => $this->iri($this->product), 'quantity' => 1]]]]];

        self::assertSame(401, $this->request('POST', '/api/v1/orders/checkout', null, $payload)['status']);
    }

    public function testFinanceUserCannotCheckOut(): void
    {
        // ROLE_FINANCE only receives e-mails and has no session at all: 401.
        $finance = $this->makeUser('finance', ['ROLE_FINANCE'], $this->company);
        $delivery = $this->makeAddress($this->company, 'Checkout Street 1', null);
        $this->em->flush();

        $r = $this->request('POST', '/api/v1/orders/checkout', $finance, [
            'isDraft' => false,
            'groups' => [[
                'shippingAddressId' => $delivery->getId(),
                'items' => [['product' => $this->iri($this->product), 'quantity' => 2]],
            ]],
        ]);

        self::assertSame(401, $r['status'], json_encode($r['body']));
        self::assertSame(0, $this->orderCountOf($finance));
        self::assertSame(0.0, $this->amountSpent($this->company));
    }

    // --- helpers ------------------------------------------------------------------

    /**
     * Places an order as $as: with its company's delivery address and available types,
     * unless $extra says otherwise.
     *
     * @return array{status:int, body:array<mixed>}
     */
    private function order(User $as, Product $product, int $quantity, array $extra = []): array
    {
        $company = $as->getClient();

        return $this->request('POST', '/api/v1/orders', $as, $extra + [
            'isDraft' => false,
            'items' => [['product' => $this->iri($product), 'quantity' => $quantity]],
        ] + ($company !== null ? $this->placement($this->em, $company) : []));
    }

    private function makeClientPrice(Client $client, Product $product, float $price): ClientProductPrice
    {
        $custom = (new ClientProductPrice())->setClient($client)->setProduct($product)->setPrice($price);
        $this->em->persist($custom);

        return $custom;
    }

    private function makeDiscount(string $name, string $adjustmentPercent): Discount
    {
        $discount = (new Discount())
            ->setName($name . ' -' . $this->suffix)
            ->setAdjustmentPercent($adjustmentPercent);
        $discount->addClient($this->company);
        $this->em->persist($discount);

        return $discount;
    }

    /** @return array<string, mixed> */
    private function itemRow(int $orderId): array
    {
        return $this->em->getConnection()->fetchAssociative('SELECT * FROM order_item WHERE order_ref_id = :id', ['id' => $orderId]) ?: [];
    }
}
