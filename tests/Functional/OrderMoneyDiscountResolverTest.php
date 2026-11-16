<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Client;
use App\Entity\Discount;
use App\Entity\Product;
use App\Entity\ProductDiscount;
use App\Service\DiscountResolver;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * DiscountResolver against the database: who a discount applies to (listed
 * clients, active flag, product types) and which value wins (product link before
 * client-wide, lowest id within a tier, one markup plus one discount).
 *
 * Only discounts that list this test's own clients can match, so rows already in
 * the database do not influence the results.
 */
final class OrderMoneyDiscountResolverTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private DiscountResolver $resolver;
    private string $suffix;
    private Client $company;
    private Client $other;
    private Product $spare;
    private Product $service;
    private Product $untyped;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->resolver = self::getContainer()->get(DiscountResolver::class);
        $this->suffix = 'omr' . bin2hex(random_bytes(4));

        $this->company = (new Client())->setName('Resolver A -' . $this->suffix)->setCode('RA-' . $this->suffix);
        $this->other = (new Client())->setName('Resolver B -' . $this->suffix)->setCode('RB-' . $this->suffix);
        $this->em->persist($this->company);
        $this->em->persist($this->other);

        $this->spare = $this->makeProduct('spare', 'spare_part');
        $this->service = $this->makeProduct('service', 'service');
        $this->untyped = $this->makeProduct('untyped', null);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->em) && $this->em->isOpen()) {
                $conn = $this->em->getConnection();
                $like = '%-' . $this->suffix;
                $conn->executeStatement(
                    'DELETE pd FROM product_discount pd JOIN discount d ON pd.discount_id = d.id WHERE d.name LIKE :s',
                    ['s' => $like]
                );
                $conn->executeStatement(
                    'DELETE dc FROM discount_client dc JOIN discount d ON dc.discount_id = d.id WHERE d.name LIKE :s',
                    ['s' => $like]
                );
                $conn->executeStatement('DELETE FROM discount WHERE name LIKE :s', ['s' => $like]);
                $conn->executeStatement('DELETE FROM product WHERE slug LIKE :s', ['s' => $like]);
                $conn->executeStatement('DELETE FROM client WHERE code LIKE :s', ['s' => $like]);
            }
        } finally {
            parent::tearDown();
        }
    }

    public function testGuestGetsNoAdjustment(): void
    {
        $this->makeDiscount('Ten off', '-10.0000', [$this->company]);
        $this->em->flush();

        self::assertTrue($this->resolver->resolveAdjustments($this->spare, null)->isEmpty());
    }

    public function testOnlyListedClientsGetTheDiscount(): void
    {
        $this->makeDiscount('Ten off', '-10.0000', [$this->company]);
        $this->makeDiscount('Nobody', '-90.0000', []);
        $this->em->flush();

        $mine = $this->resolver->resolveAdjustments($this->spare, $this->company);
        self::assertNull($mine->markup);
        self::assertSame(-10.0, $mine->discount?->percent);
        self::assertNull($mine->discount?->fixedPrice);

        self::assertTrue($this->resolver->resolveAdjustments($this->spare, $this->other)->isEmpty());
    }

    public function testInactiveDiscountIsIgnored(): void
    {
        $this->makeDiscount('Switched off', '-50.0000', [$this->company])->setIsActive(false);
        $inactiveLinked = $this->makeDiscount('Switched off link', '-60.0000', [$this->company])->setIsActive(false);
        $this->em->flush();
        $this->link($this->spare, $inactiveLinked);
        $this->em->flush();

        self::assertTrue($this->resolver->resolveAdjustments($this->spare, $this->company)->isEmpty());
    }

    public function testProductTypeRestriction(): void
    {
        $this->makeDiscount('Spares only', '-15.0000', [$this->company])->setProductTypes(['spare_part']);
        $this->em->flush();

        self::assertSame(-15.0, $this->resolver->resolveAdjustments($this->spare, $this->company)->discount?->percent);
        self::assertTrue($this->resolver->resolveAdjustments($this->service, $this->company)->isEmpty());
        self::assertTrue(
            $this->resolver->resolveAdjustments($this->untyped, $this->company)->isEmpty(),
            'A product without a type never matches a type-restricted discount.'
        );
    }

    public function testProductTypeRestrictionAlsoAppliesToLinkedDiscounts(): void
    {
        $linked = $this->makeDiscount('Linked spares only', '-15.0000', [$this->company])->setProductTypes(['spare_part']);
        $this->em->flush();
        $this->link($this->spare, $linked);
        $this->link($this->service, $linked);
        $this->em->flush();

        self::assertSame(-15.0, $this->resolver->resolveAdjustments($this->spare, $this->company)->discount?->percent);
        self::assertTrue($this->resolver->resolveAdjustments($this->service, $this->company)->isEmpty());
    }

    public function testLinkedDiscountAppliesOnlyToItsProducts(): void
    {
        $linked = $this->makeDiscount('Linked', '-30.0000', [$this->company]);
        $this->em->flush();
        $this->link($this->spare, $linked);
        $this->em->flush();

        self::assertSame(-30.0, $this->resolver->resolveAdjustments($this->spare, $this->company)->discount?->percent);
        self::assertTrue(
            $this->resolver->resolveAdjustments($this->service, $this->company)->isEmpty(),
            'A discount with product links is not client-wide.'
        );
    }

    public function testLinkValuePrecedenceIsFixedPriceThenRebateThenDiscountPercent(): void
    {
        $linked = $this->makeDiscount('Linked', '-30.0000', [$this->company]);
        $this->em->flush();
        $this->link($this->spare, $linked)->setDiscountPriceBase('55.0000')->setRebate('-5.0000');
        $this->link($this->service, $linked)->setRebate('-5.0000');
        $this->link($this->untyped, $linked);
        $this->em->flush();

        $fixed = $this->resolver->resolveAdjustments($this->spare, $this->company)->discount;
        self::assertSame(55.0, $fixed?->fixedPrice);
        self::assertSame(0.0, $fixed?->percent);

        $rebate = $this->resolver->resolveAdjustments($this->service, $this->company)->discount;
        self::assertNull($rebate?->fixedPrice);
        self::assertSame(-5.0, $rebate?->percent);

        self::assertSame(-30.0, $this->resolver->resolveAdjustments($this->untyped, $this->company)->discount?->percent);
    }

    public function testOneMarkupAndOneDiscountAreResolvedTogether(): void
    {
        $this->makeDiscount('Markup wide', '8.0000', [$this->company]);
        $this->makeDiscount('Second markup wide', '50.0000', [$this->company]);
        $linked = $this->makeDiscount('Linked off', '-12.0000', [$this->company]);
        $this->makeDiscount('Wide off', '-40.0000', [$this->company]);
        $this->em->flush();
        $this->link($this->spare, $linked);
        $this->em->flush();

        $both = $this->resolver->resolveAdjustments($this->spare, $this->company);
        self::assertSame(8.0, $both->markup?->percent, 'The first client-wide markup by id.');
        self::assertSame(-12.0, $both->discount?->percent, 'The product link beats the client-wide discount.');

        $wideOnly = $this->resolver->resolveAdjustments($this->service, $this->company);
        self::assertSame(8.0, $wideOnly->markup?->percent);
        self::assertSame(-40.0, $wideOnly->discount?->percent);
    }

    public function testLinkedMarkupBeatsClientWideMarkup(): void
    {
        $this->makeDiscount('Markup wide', '8.0000', [$this->company]);
        $linked = $this->makeDiscount('Markup linked', '20.0000', [$this->company]);
        $this->em->flush();
        $this->link($this->spare, $linked);
        $this->em->flush();

        self::assertSame(20.0, $this->resolver->resolveAdjustments($this->spare, $this->company)->markup?->percent);
        self::assertSame(8.0, $this->resolver->resolveAdjustments($this->service, $this->company)->markup?->percent);
    }

    public function testResultsAreCachedUntilReset(): void
    {
        self::assertTrue($this->resolver->resolveAdjustments($this->spare, $this->company)->isEmpty());

        $this->makeDiscount('Late', '-10.0000', [$this->company]);
        $this->em->flush();

        self::assertTrue(
            $this->resolver->resolveAdjustments($this->spare, $this->company)->isEmpty(),
            'The active discounts are loaded once per request.'
        );

        $this->resolver->reset();
        self::assertSame(-10.0, $this->resolver->resolveAdjustments($this->spare, $this->company)->discount?->percent);
    }

    private function makeProduct(string $tag, ?string $type): Product
    {
        $product = (new Product())
            ->setName('Resolver ' . $tag . ' -' . $this->suffix)
            ->setSlug('resolver-' . $tag . '-' . $this->suffix)
            ->setPartNo('RS-' . $tag . '-' . $this->suffix)
            ->setPrice(100.0)
            ->setProductType($type);
        $this->em->persist($product);

        return $product;
    }

    /** @param Client[] $clients */
    private function makeDiscount(string $name, string $adjustmentPercent, array $clients): Discount
    {
        $discount = (new Discount())->setName($name . ' -' . $this->suffix)->setAdjustmentPercent($adjustmentPercent);
        foreach ($clients as $client) {
            $discount->addClient($client);
        }
        $this->em->persist($discount);

        return $discount;
    }

    private function link(Product $product, Discount $discount): ProductDiscount
    {
        $link = (new ProductDiscount())->setProductId($product->getId())->setDiscountId($discount->getId());
        $this->em->persist($link);

        return $link;
    }
}
