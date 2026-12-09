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
 * `GET /products?search=` searches like the old shop (ProductSearchFilter): part
 * numbers first and on their own when the term looks like one, then name, then
 * descriptions, any single word only as the fallback; best matches first, then
 * the default order.
 *
 * Every fixture carries a random letters-only token, so the searches see only this
 * test's products and whether a term looks like a part number never depends on chance.
 */
final class ProductSearchApiTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    /** Lower-case letters only. */
    private string $token;
    private User $customer;
    private User $admin;
    private int $made = 0;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->token = 'qx' . substr(str_shuffle('abcdefghijklmnopqrstuvwxyz'), 0, 8);

        $company = (new Client())->setName('Search ' . $this->token)->setCode('PS-' . $this->token);
        $this->em->persist($company);
        $this->customer = $this->makeUser('customer', ['ROLE_CLIENT'], $company);
        $this->admin = $this->makeUser('admin', ['ROLE_ADMIN'], null);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->em) && $this->em->isOpen()) {
                $conn = $this->em->getConnection();
                $conn->executeStatement('DELETE FROM product WHERE slug LIKE :s', ['s' => 'ps-' . $this->token . '-%']);
                $conn->executeStatement('DELETE FROM user WHERE email LIKE :s', ['s' => '%-' . $this->token]);
                $conn->executeStatement('DELETE FROM client WHERE code = :c', ['c' => 'PS-' . $this->token]);
            }
        } finally {
            parent::tearDown();
        }
    }

    public function testAPartNumberIsFoundWithoutOrWithOtherSeparators(): void
    {
        $T = strtoupper($this->token);
        $exact = $this->product('Granulating knife', ['partNo' => $T . '-01002']);
        $longer = $this->product('Granulating knife, long', ['partNo' => $T . '-010025']);
        // Mentions the part number in its name: not shown while part numbers match.
        $this->product('Spacer for ' . $T . '-01002', ['partNo' => 'SP-' . $T]);
        $this->em->flush();

        foreach ([$T . '-01002', $T . '01002', $this->token . '01002', $T . ' 01002', $T . '.01002', ' ' . $this->token . '/01002 '] as $term) {
            self::assertSame([$exact->getId(), $longer->getId()], $this->search($term), $term);
        }

        $byNewest = $this->get('/api/v1/products?search=' . $T . '01002&order[id]=desc')['member'];
        self::assertSame([$longer->getId(), $exact->getId()], array_column($byNewest, 'id'), 'a picked sort applies to part-number hits too');
    }

    public function testTheCatalogueCodeCountsLikeThePartNumber(): void
    {
        $part = $this->product('Seal kit', ['partNo' => 'SK-' . $this->token, 'catalogCode' => strtoupper($this->token) . '-77777']);
        $this->em->flush();

        self::assertSame([$part->getId()], $this->search($this->token . '77777'));
        self::assertSame([$part->getId()], $this->search($this->token . '-777'), 'catalogue code prefix');
    }

    public function testAPartNumberLikeTermWithoutPartNumberHitsSearchesTheNames(): void
    {
        $adapter = $this->product('Adapter ' . strtoupper($this->token) . '-99999', ['partNo' => 'AD-' . $this->token]);
        $this->em->flush();

        self::assertSame([$adapter->getId()], $this->search($this->token . '-99999'));
    }

    public function testAHiddenPartDoesNotHideTheShopsResults(): void
    {
        $T = strtoupper($this->token);
        $inactive = $this->product('Old knife', ['partNo' => $T . '-55555', 'isActive' => false]);
        $adapter = $this->product('Adapter for ' . $T . '-55555');
        $this->em->flush();

        // The customer never sees the inactive part, so its part number does not count.
        self::assertSame([$adapter->getId()], $this->search($T . '-55555', $this->customer));
        self::assertSame([$inactive->getId()], $this->search($T . '-55555', $this->admin));
    }

    public function testHitsAreRankedLikeTheOldShopThenAvailableAndNewestFirst(): void
    {
        $ranked = $this->rankingFixtures();

        self::assertSame($ranked, $this->search($this->token . ' blade'));
        self::assertSame($ranked, $this->search(strtoupper($this->token) . '   BLADE'), 'case and spacing do not matter');
    }

    public function testPagesFollowTheRankedOrder(): void
    {
        $ranked = $this->rankingFixtures();

        $pages = [];
        for ($page = 1; $page <= 4; ++$page) {
            $response = $this->get('/api/v1/products?search=' . urlencode($this->token . ' blade') . '&itemsPerPage=2&page=' . $page);
            self::assertSame(count($ranked), $response['totalItems']);
            $pages = [...$pages, ...array_column($response['member'], 'id')];
        }

        self::assertSame($ranked, $pages);
    }

    public function testAnExplicitSortReplacesTheRank(): void
    {
        $ranked = $this->rankingFixtures();
        $prices = [];
        foreach ($ranked as $id) {
            $prices[$id] = (float) $this->em->find(Product::class, $id)->getPrice();
        }
        asort($prices);

        $sorted = array_column($this->get('/api/v1/products?search=' . urlencode($this->token . ' blade') . '&order[price]=asc&itemsPerPage=50')['member'], 'id');

        self::assertSame(array_keys($prices), $sorted);
    }

    public function testAnyWordIsOnlyTheFallback(): void
    {
        $ranked = $this->rankingFixtures();
        $anyWord = $this->em->getRepository(Product::class)->findOneBy(['slug' => 'ps-' . $this->token . '-any-word']);

        self::assertNotContains($anyWord->getId(), $ranked, 'a word in the name and another in a description is not a hit while better ones exist');

        // Nothing has both words: every product with the token is the answer.
        $fallback = $this->search($this->token . ' gizmo');
        self::assertEqualsCanonicalizing([...$ranked, $anyWord->getId()], $fallback);
    }

    public function testAnUnderscoreInTheTermIsText(): void
    {
        $T = strtoupper($this->token);
        $underscore = $this->product('Gasket ' . $T . '_X');
        $this->product('Gasket ' . $T . 'AX');
        $this->em->flush();

        self::assertSame([$underscore->getId()], $this->search('gasket ' . $this->token . '_x'));
    }

    public function testTheSearchTextIsNotPartOfTheApi(): void
    {
        $part = $this->product('Housing', ['searchText' => 'blade ' . $this->token]);
        $this->em->flush();

        self::assertSame([$part->getId()], $this->search($this->token . ' blade'));
        $read = $this->request('/api/v1/products/' . $part->getId(), $this->admin);
        self::assertSame(200, $read['status']);
        self::assertArrayNotHasKey('searchText', $read['body']);
    }

    /**
     * Products for the term "<token> blade", and their expected order: rank first
     * (name starts with, name contains, every word in the name, descriptions), then
     * available before unavailable, newer before older.
     *
     * @return list<int>
     */
    private function rankingFixtures(): array
    {
        $T = strtoupper($this->token);
        $startsOld = $this->product($T . ' blade holder', ['created' => '2024-01-01', 'price' => 40.0]);
        $startsSwappedNew = $this->product('Blade ' . $T . ' cover', ['created' => '2024-06-01', 'price' => 20.0]);
        $startsUnavailable = $this->product($T . ' blade guard', ['created' => '2025-01-01', 'inStock' => false, 'price' => 70.0]);
        $contains = $this->product('Spare ' . $T . ' blade', ['created' => '2023-01-01', 'price' => 10.0]);
        $everyWord = $this->product('Blade for ' . $T . ' rotor', ['created' => '2023-01-01', 'price' => 50.0]);
        $technical = $this->product('Housing', ['created' => '2023-02-01', 'technicalDescription' => '<p>Holds the ' . $T . ' blade.</p>', 'price' => 30.0]);
        $searchText = $this->product('Cover', ['created' => '2023-03-01', 'searchText' => 'BLADE, ' . $T . ' TYPE', 'price' => 60.0]);
        $this->product($T . ' washer', ['slug' => 'any-word', 'shortDescription' => 'Fits any blade', 'price' => 5.0]);
        $this->product('Blade without token', ['slug' => 'no-token', 'price' => 1.0]);
        $this->em->flush();

        return array_map(static fn (Product $p) => (int) $p->getId(), [
            $startsSwappedNew, $startsOld, $startsUnavailable,
            $contains,
            $everyWord,
            $searchText, $technical,
        ]);
    }

    /**
     * @param array{partNo?: string, catalogCode?: string, shortDescription?: string, technicalDescription?: string,
     *              searchText?: string, isActive?: bool, inStock?: bool, created?: string, price?: float, slug?: string} $fields
     */
    private function product(string $name, array $fields = []): Product
    {
        $slug = 'ps-' . $this->token . '-' . ($fields['slug'] ?? (string) ++$this->made);
        $p = (new Product())
            ->setName($name)
            ->setSlug($slug)
            ->setPartNo($fields['partNo'] ?? 'P' . $this->made . '-' . $this->token)
            ->setCatalogCode($fields['catalogCode'] ?? null)
            ->setShortDescription($fields['shortDescription'] ?? null)
            ->setTechnicalDescription($fields['technicalDescription'] ?? null)
            ->setSearchText($fields['searchText'] ?? null)
            ->setIsActive($fields['isActive'] ?? true)
            ->setInStock($fields['inStock'] ?? true)
            ->setPrice($fields['price'] ?? 10.0)
            ->setCreatedAt(new \DateTimeImmutable($fields['created'] ?? '2024-03-01'));
        $this->em->persist($p);

        return $p;
    }

    /** @return list<int> ids in the order the API returns them */
    private function search(string $term, ?User $as = null): array
    {
        return array_column($this->get('/api/v1/products?search=' . urlencode($term) . '&itemsPerPage=50', $as)['member'], 'id');
    }

    /** @return array{member: list<array<string, mixed>>, totalItems: int} */
    private function get(string $url, ?User $as = null): array
    {
        $response = $this->request($url, $as ?? $this->customer);
        self::assertSame(200, $response['status'], $url . ': ' . json_encode($response['body']));

        return ['member' => $response['body']['member'] ?? [], 'totalItems' => $response['body']['totalItems'] ?? -1];
    }

    /** @return array{status: int, body: array<mixed>} */
    private function request(string $url, User $as): array
    {
        $this->client->request('GET', $url, [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($as),
            'HTTP_ACCEPT' => 'application/ld+json',
        ]);
        $response = $this->client->getResponse();
        $body = json_decode($response->getContent() ?: 'null', true);

        return ['status' => $response->getStatusCode(), 'body' => is_array($body) ? $body : []];
    }

    /** @param string[] $roles */
    private function makeUser(string $tag, array $roles, ?Client $company): User
    {
        $user = (new User())
            ->setEmail('ps-' . $tag . '-' . $this->token)
            ->setFirstName('Search')
            ->setLastName(ucfirst($tag));
        $user->setPassword('not-used');
        $user->setRoles($roles);
        if ($company !== null) {
            $user->setClient($company);
        }
        $this->em->persist($user);

        return $user;
    }
}
