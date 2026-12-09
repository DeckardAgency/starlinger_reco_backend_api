<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Client;
use App\Entity\Product;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The shop's product list: the old shop's default order ("Latest first": available
 * parts first, then newest), the shop's sort options through `order[...]`, and the
 * product-group filter applied by the API, so that totals and pages are right.
 *
 * The fixtures sit in product groups of their own (random ids: product_group_id is
 * a plain column), so each request sees only this test's products.
 */
final class ProductListingApiTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private string $suffix;
    private User $customer;
    /** @var list<int> */
    private array $groups;
    private int $made = 0;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->suffix = bin2hex(random_bytes(4));
        $first = random_int(1_000_000_000, 2_000_000_000);
        $this->groups = [$first, $first + 1, $first + 2];

        $company = (new Client())->setName('Listing ' . $this->suffix)->setCode('PL-' . $this->suffix);
        $this->em->persist($company);
        $this->customer = (new User())
            ->setEmail('pl-customer-' . $this->suffix)
            ->setFirstName('Listing')
            ->setLastName('Customer');
        $this->customer->setPassword('not-used');
        $this->customer->setRoles(['ROLE_CLIENT']);
        $this->customer->setClient($company);
        $this->em->persist($this->customer);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->em) && $this->em->isOpen()) {
                $conn = $this->em->getConnection();
                $conn->executeStatement('DELETE FROM product WHERE slug LIKE :s', ['s' => 'pl-' . $this->suffix . '-%']);
                $conn->executeStatement('DELETE FROM user WHERE email = :e', ['e' => 'pl-customer-' . $this->suffix]);
                $conn->executeStatement('DELETE FROM client WHERE code = :c', ['c' => 'PL-' . $this->suffix]);
            }
        } finally {
            parent::tearDown();
        }
    }

    public function testTheDefaultOrderIsAvailableFirstThenNewest(): void
    {
        $old = $this->product('2023-01-01', price: 30.0);
        $new = $this->product('2024-06-01', price: 10.0);
        $sameTimeFirst = $this->product('2024-01-01', price: 20.0);
        $sameTimeSecond = $this->product('2024-01-01', price: 50.0);
        $newestUnavailable = $this->product('2025-01-01', inStock: false, price: 40.0);
        $this->em->flush();

        self::assertSame(
            $this->ids($new, $sameTimeSecond, $sameTimeFirst, $old, $newestUnavailable),
            $this->list('productGroupId=' . $this->groups[0]),
        );
    }

    public function testTheShopsSortOptions(): void
    {
        $old = $this->product('2023-01-01', price: 30.0);
        $new = $this->product('2024-06-01', price: 10.0);
        $sameTimeFirst = $this->product('2024-01-01', price: 20.0);
        $sameTimeSecond = $this->product('2024-01-01', price: 50.0);
        $oldestUnavailable = $this->product('2022-01-01', inStock: false, price: 40.0);
        $this->em->flush();
        $group = 'productGroupId=' . $this->groups[0];

        self::assertSame(
            $this->ids($old, $sameTimeFirst, $sameTimeSecond, $new, $oldestUnavailable),
            $this->list($group . '&order[inStock]=desc&order[createdAt]=asc&order[id]=asc'),
            'Oldest first: still available parts first',
        );
        self::assertSame(
            $this->ids($new, $sameTimeFirst, $old, $oldestUnavailable, $sameTimeSecond),
            $this->list($group . '&order[price]=asc&order[id]=asc'),
            'Price low to high',
        );
        self::assertSame(
            $this->ids($sameTimeSecond, $oldestUnavailable, $old, $sameTimeFirst, $new),
            $this->list($group . '&order[price]=desc&order[id]=desc'),
            'Price high to low',
        );
    }

    public function testTheGroupFilterCountsAndPagesOnTheServer(): void
    {
        [$a, $b, $other] = $this->groups;
        $inA = [$this->product('2024-01-01', group: $a), $this->product('2024-02-01', group: $a), $this->product('2024-03-01', group: $a)];
        $inB = [$this->product('2024-04-01', group: $b), $this->product('2024-05-01', group: $b)];
        $this->product('2024-06-01', group: $other);
        $this->em->flush();

        $seen = [];
        for ($page = 1; $page <= 3; ++$page) {
            $response = $this->get(sprintf('productGroupId[]=%d&productGroupId[]=%d&itemsPerPage=2&page=%d', $a, $b, $page));
            self::assertSame(5, $response['totalItems']);
            $seen = [...$seen, ...array_column($response['member'], 'id')];
        }

        self::assertSame($this->ids(...array_reverse([...$inA, ...$inB])), $seen, 'every part of both groups once, newest first');
        self::assertSame(3, $this->get('productGroupId=' . $a)['totalItems']);
    }

    private function product(string $created, bool $inStock = true, float $price = 10.0, ?int $group = null): Product
    {
        $n = ++$this->made;
        $product = (new Product())
            ->setName('Listing part ' . $n . ' ' . $this->suffix)
            ->setSlug('pl-' . $this->suffix . '-' . $n)
            ->setPartNo('PL-' . $n . '-' . $this->suffix)
            ->setPrice($price)
            ->setInStock($inStock)
            ->setProductGroupId($group ?? $this->groups[0])
            ->setCreatedAt(new \DateTimeImmutable($created));
        $this->em->persist($product);

        return $product;
    }

    /** @return list<int> */
    private function ids(Product ...$products): array
    {
        return array_map(static fn (Product $p) => (int) $p->getId(), $products);
    }

    /** @return list<int> */
    private function list(string $query): array
    {
        return array_column($this->get($query . '&itemsPerPage=50')['member'], 'id');
    }

    /** @return array{member: list<array<string, mixed>>, totalItems: int} */
    private function get(string $query): array
    {
        $this->client->request('GET', '/api/v1/products?' . $query, [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($this->customer),
            'HTTP_ACCEPT' => 'application/ld+json',
        ]);
        $response = $this->client->getResponse();
        $body = json_decode($response->getContent() ?: 'null', true);
        self::assertSame(200, $response->getStatusCode(), $query . ': ' . $response->getContent());

        return ['member' => $body['member'] ?? [], 'totalItems' => $body['totalItems'] ?? -1];
    }
}
