<?php

declare(strict_types=1);

namespace App\Tests\Unit\Serializer;

use App\Entity\Client;
use App\Entity\ClientProductPrice;
use App\Entity\Product;
use App\Entity\User;
use App\Security\ClientAgentAuthorization;
use App\Serializer\ProductDiscountNormalizer;
use App\Service\DiscountResolver;
use App\Service\PriceAdjuster;
use App\Service\PriceCalculator;
use App\Service\PricingClientResolver;
use App\Service\ResolvedAdjustments;
use App\Service\ResolvedDiscount;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

final class ProductDiscountNormalizerTest extends TestCase
{
    private Client $company;
    private ?Client $resolvedFor = null;
    private int $resolverCalls = 0;
    /** @var array<string, mixed> context the inner normalizer was called with */
    private array $innerContext = [];

    protected function setUp(): void
    {
        $this->company = (new Client())->setId(5)->setName('Customer');
        $this->resolvedFor = null;
        $this->resolverCalls = 0;
        $this->innerContext = [];
    }

    public function testNoAdjustmentKeepsThePriceAndAddsEmptyDiscountFields(): void
    {
        $data = $this->normalize(ResolvedAdjustments::none(), ['id' => 1, 'name' => 'Blade', 'price' => 100.0]);

        self::assertSame([
            'id' => 1,
            'name' => 'Blade',
            'price' => 100.0,
            'hasCustomerPrice' => false,
            'hasDiscount' => false,
            'campaignDiscountPercent' => 0,
            'discountedPrice' => null,
            'discountSource' => null,
        ], $data);
        self::assertSame($this->company, $this->resolvedFor, 'priced for the current user\'s company');
    }

    public function testTheCustomersOwnPriceIsShownAgainstTheRegularPrice(): void
    {
        // Old shop: "Your price 80.00", "Regular price 100.00"; the order charges 80.00.
        $data = $this->normalize(ResolvedAdjustments::none(), ['price' => 100.0], 100.0, 80.0);

        self::assertSame(100.0, $data['price']);
        self::assertTrue($data['hasCustomerPrice']);
        self::assertTrue($data['hasDiscount']);
        self::assertSame(80.0, $data['discountedPrice']);
        self::assertSame(20.0, $data['campaignDiscountPercent']);
        self::assertSame('customer_price', $data['discountSource']);
    }

    public function testADiscountComesOnTopOfTheCustomersOwnPrice(): void
    {
        // Same chain as the order line: 80.00 - round(8.00) = 72.00 against the catalogue price.
        $data = $this->normalize(new ResolvedAdjustments(null, new ResolvedDiscount(-10.0, null, 'campaign')), ['price' => 100.0], 100.0, 80.0);

        self::assertSame(100.0, $data['price']);
        self::assertSame(72.0, $data['discountedPrice']);
        self::assertSame(28.0, $data['campaignDiscountPercent']);
        self::assertSame('campaign', $data['discountSource']);
    }

    public function testACustomerPriceAboveTheCatalogueIsTheShownPrice(): void
    {
        $data = $this->normalize(ResolvedAdjustments::none(), ['price' => 100.0], 100.0, 120.0);

        self::assertSame(120.0, $data['price'], 'The order charges 120.00.');
        self::assertTrue($data['hasCustomerPrice']);
        self::assertFalse($data['hasDiscount']);
        self::assertNull($data['discountedPrice']);
    }

    public function testPercentageDiscountShowsBadgeAndDiscountedPrice(): void
    {
        $data = $this->normalize(
            new ResolvedAdjustments(null, new ResolvedDiscount(-15.0, null, 'campaign')),
            ['price' => 200.0]
        );

        self::assertSame(200.0, $data['price'], 'the regular price stays');
        self::assertTrue($data['hasDiscount']);
        self::assertSame(15.0, $data['campaignDiscountPercent']);
        self::assertSame(170.0, $data['discountedPrice']);
        self::assertSame('campaign', $data['discountSource']);
    }

    public function testMarkupReplacesThePriceWithoutDiscountFields(): void
    {
        $data = $this->normalize(
            new ResolvedAdjustments(new ResolvedDiscount(10.0, null, 'campaign'), null),
            ['price' => 200.0]
        );

        self::assertSame(220.0, $data['price']);
        self::assertFalse($data['hasDiscount']);
        self::assertSame(0, $data['campaignDiscountPercent']);
        self::assertNull($data['discountedPrice']);
        self::assertNull($data['discountSource']);
    }

    public function testMarkupThenDiscountShowsTheDiscountAgainstTheRaisedPrice(): void
    {
        $data = $this->normalize(
            new ResolvedAdjustments(new ResolvedDiscount(10.0, null, 'campaign'), new ResolvedDiscount(-50.0, null, 'campaign')),
            ['price' => 200.0]
        );

        self::assertSame(220.0, $data['price']);
        self::assertTrue($data['hasDiscount']);
        self::assertSame(50.0, $data['campaignDiscountPercent']);
        self::assertSame(110.0, $data['discountedPrice']);
    }

    public function testFixedPriceBelowTheBaseIsADiscountWithADerivedPercent(): void
    {
        $data = $this->normalize(
            new ResolvedAdjustments(null, new ResolvedDiscount(0.0, 150.0, 'campaign')),
            ['price' => 200.0]
        );

        self::assertTrue($data['hasDiscount']);
        self::assertSame(25.0, $data['campaignDiscountPercent']);
        self::assertSame(150.0, $data['discountedPrice']);
    }

    public function testFixedPriceAboveTheBaseChangesNothing(): void
    {
        $data = $this->normalize(
            new ResolvedAdjustments(null, new ResolvedDiscount(0.0, 250.0, 'campaign')),
            ['price' => 200.0]
        );

        self::assertSame(200.0, $data['price']);
        self::assertFalse($data['hasDiscount']);
        self::assertNull($data['discountedPrice']);
    }

    public function testPriceIsTakenFromTheProductWhenTheSerializationGroupOmitsIt(): void
    {
        $data = $this->normalize(
            new ResolvedAdjustments(new ResolvedDiscount(10.0, null, 'campaign'), new ResolvedDiscount(-10.0, null, 'campaign')),
            ['id' => 1],
            80.0
        );

        self::assertArrayNotHasKey('price', $data, 'a markup must not add a price the group left out');
        self::assertSame(79.2, $data['discountedPrice']);
    }

    public function testInnerNormalizerIsCalledOnceWithTheGuardSet(): void
    {
        $product = (new Product())->setPrice(10.0);
        $normalizer = $this->normalizer(ResolvedAdjustments::none(), ['price' => 10.0]);

        self::assertTrue($normalizer->supportsNormalization($product, 'jsonld'));
        $normalizer->normalize($product, 'jsonld', ['groups' => ['product:read']]);

        self::assertSame(['product:read'], $this->innerContext['groups']);
        self::assertFalse(
            $normalizer->supportsNormalization($product, 'jsonld', $this->innerContext),
            'the nested call for the same object must fall through to the next normalizer'
        );
        self::assertTrue(
            $normalizer->supportsNormalization(new Product(), 'jsonld', $this->innerContext),
            'another product in the same graph is still decorated'
        );
        self::assertSame(1, $this->resolverCalls);
    }

    public function testOnlyProductsAreSupported(): void
    {
        $normalizer = $this->normalizer(ResolvedAdjustments::none(), []);

        self::assertFalse($normalizer->supportsNormalization(new Client()));
        self::assertFalse($normalizer->supportsNormalization(['price' => 1.0]));
        self::assertFalse($normalizer->supportsNormalization(null));
        self::assertSame([Product::class => false], $normalizer->getSupportedTypes('jsonld'), 'context dependent, so not cacheable');
    }

    /** @param array<string, mixed> $inner */
    private function normalize(ResolvedAdjustments $adjustments, array $inner, float $productPrice = 0.0, ?float $customerPrice = null): array
    {
        return $this->normalizer($adjustments, $inner, $customerPrice)->normalize((new Product())->setPrice($productPrice), 'jsonld');
    }

    /** @param array<string, mixed> $inner */
    private function normalizer(ResolvedAdjustments $adjustments, array $inner, ?float $customerPrice = null): ProductDiscountNormalizer
    {
        $prices = $this->createStub(PriceCalculator::class);
        $prices->method('getClientProductPrice')->willReturn(
            $customerPrice !== null ? (new ClientProductPrice())->setPrice($customerPrice) : null
        );

        $discounts = $this->createStub(DiscountResolver::class);
        $discounts->method('resolveAdjustments')->willReturnCallback(function (Product $product, ?Client $client) use ($adjustments) {
            ++$this->resolverCalls;
            $this->resolvedFor = $client;

            return $adjustments;
        });

        $user = (new User())->setId(1)->setEmail('user@example.test');
        $user->setClient($this->company);
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);

        // No HTTP request on the stack: the resolver falls back to the user's own company.
        $clientResolver = new PricingClientResolver(
            new RequestStack(),
            $security,
            $this->createStub(EntityManagerInterface::class),
            new ClientAgentAuthorization()
        );

        $innerNormalizer = $this->createStub(NormalizerInterface::class);
        $innerNormalizer->method('normalize')->willReturnCallback(function ($object, $format, array $context) use ($inner) {
            $this->innerContext = $context;

            return $inner;
        });

        $normalizer = new ProductDiscountNormalizer($discounts, new PriceAdjuster(), $clientResolver, $prices);
        $normalizer->setNormalizer($innerNormalizer);

        return $normalizer;
    }
}
