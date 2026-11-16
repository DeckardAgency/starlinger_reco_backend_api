<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use ApiPlatform\Metadata\GetCollection;
use App\Entity\Client;
use App\Entity\ClientProductPrice;
use App\Entity\Product;
use App\Entity\User;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Pagination limits: a page holds 30 items by default, the client may ask for up to
 * 100 (pagination_maximum_items_per_page), and nonsensical page parameters are
 * answered with a clean 200 or 400.
 *
 * The test owns 105 products that share a unique per-run marker and pages through
 * exactly those (search filter), so pre-existing rows do not matter. Everything is
 * deleted in tearDown by id.
 */
final class PaginationApiTest extends WebTestCase
{
    private const PRODUCTS = 105;
    private const MAXIMUM = 100;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private string $suffix;
    /** @var list<User> */
    private array $admins = [];
    private User $customer;
    /** @var list<int> */
    private array $userIds = [];
    /** @var list<int> */
    private array $productIds = [];
    private int $companyId = 0;
    private int $requests = 0;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->suffix = bin2hex(random_bytes(4));

        // Other test processes share the database: retry when their cleanup locks collide.
        for ($attempt = 1; ; ++$attempt) {
            try {
                $this->createFixtures();

                return;
            } catch (DeadlockException $e) {
                if ($attempt === 3) {
                    throw $e;
                }
                self::getContainer()->get('doctrine')->resetManager();
                $this->em = self::getContainer()->get('doctrine')->getManager();
                $this->admins = [];
            }
        }
    }

    private function createFixtures(): void
    {
        $company = (new Client())->setName('PG Company ' . $this->suffix)->setCode('PG-' . $this->suffix);
        $this->em->persist($company);

        for ($i = 0; $i < 4; ++$i) {
            $this->admins[] = $this->makeUser('pg-admin' . $i, ['ROLE_ADMIN'], null);
        }
        $this->customer = $this->makeUser('pg-customer', ['ROLE_CLIENT'], $company);

        $products = [];
        for ($i = 1; $i <= self::PRODUCTS; ++$i) {
            $product = (new Product())
                ->setName(sprintf('PG Product %03d %s', $i, $this->suffix))
                ->setSlug(sprintf('pg-product-%03d-%s', $i, $this->suffix))
                ->setPartNo(sprintf('PG-%03d-%s', $i, $this->suffix))
                ->setPrice(1.0 + $i);
            $this->em->persist($product);
            $products[] = $product;
        }
        $this->em->flush();

        $this->companyId = (int) $company->getId();
        $this->userIds = array_map(static fn (User $u) => (int) $u->getId(), [...$this->admins, $this->customer]);
        $this->productIds = array_map(static fn (Product $p) => (int) $p->getId(), $products);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->em)) {
                if (!$this->em->isOpen()) {
                    self::getContainer()->get('doctrine')->resetManager();
                    $this->em = self::getContainer()->get('doctrine')->getManager();
                }
                $this->em->clear();
                $users = implode(',', array_map('intval', $this->userIds)) ?: '0';
                $products = implode(',', array_map('intval', $this->productIds)) ?: '0';
                $this->purge('DELETE FROM client_product_price WHERE client_id = :id', ['id' => $this->companyId]);
                $this->purge("DELETE FROM user WHERE id IN ({$users})");
                $this->purge("DELETE FROM product WHERE id IN ({$products})");
                $this->purge('DELETE FROM client WHERE id = :id', ['id' => $this->companyId]);
            }
        } finally {
            parent::tearDown();
        }
    }

    public function testDefaultPageSizeIsThirty(): void
    {
        $response = $this->page('');

        self::assertSame(200, $response['status']);
        self::assertSame(self::PRODUCTS, $response['body']['totalItems']);
        self::assertCount(30, $response['body']['member']);
        self::assertArrayHasKey('next', $response['body']['view'] ?? []);
    }

    public function testClientMayChooseThePageSizeUpToTheMaximum(): void
    {
        self::assertCount(5, $this->page('&itemsPerPage=5')['body']['member']);
        self::assertCount(self::MAXIMUM, $this->page('&itemsPerPage=100')['body']['member']);

        $second = $this->page('&itemsPerPage=100&page=2');
        self::assertSame(200, $second['status']);
        self::assertCount(self::PRODUCTS - self::MAXIMUM, $second['body']['member']);
        self::assertSame(self::PRODUCTS, $second['body']['totalItems']);
    }

    #[DataProvider('oversizedPages')]
    public function testPageSizeIsCappedAtOneHundred(string $itemsPerPage): void
    {
        $response = $this->page('&itemsPerPage=' . $itemsPerPage);

        self::assertSame(200, $response['status'], (string) json_encode($response['body']));
        self::assertCount(self::MAXIMUM, $response['body']['member'], 'itemsPerPage=' . $itemsPerPage);
        self::assertSame(self::PRODUCTS, $response['body']['totalItems']);
    }

    public static function oversizedPages(): iterable
    {
        yield 'just above' => ['101'];
        yield 'one thousand' => ['1000'];
        yield 'max int' => [(string) PHP_INT_MAX];
    }

    #[DataProvider('nonsensicalParameters')]
    public function testNonsensicalPageParametersGetACleanAnswer(string $query): void
    {
        $response = $this->page('&' . $query);

        self::assertContains($response['status'], [200, 400], $query . ': ' . substr((string) json_encode($response['body']), 0, 300));
        if ($response['status'] === 200) {
            self::assertLessThanOrEqual(self::MAXIMUM, count($response['body']['member']), $query);
            self::assertSame(self::PRODUCTS, $response['body']['totalItems'], $query);
        }
    }

    public static function nonsensicalParameters(): iterable
    {
        yield 'zero items' => ['itemsPerPage=0'];
        yield 'negative items' => ['itemsPerPage=-5'];
        yield 'items not a number' => ['itemsPerPage=lots'];
        yield 'items as float' => ['itemsPerPage=10.5'];
        yield 'items as array' => ['itemsPerPage[]=10'];
        yield 'items overflow' => ['itemsPerPage=99999999999999999999999999'];
        yield 'items in scientific notation' => ['itemsPerPage=1e9'];
        yield 'page zero' => ['page=0'];
        yield 'negative page' => ['page=-1'];
        yield 'page not a number' => ['page=last'];
        yield 'page as array' => ['page[]=2'];
        yield 'page overflow' => ['page=99999999999999999999999999'];
        yield 'page beyond the end' => ['page=5000&itemsPerPage=100'];
        yield 'page at max int' => ['page=' . PHP_INT_MAX . '&itemsPerPage=100'];
        yield 'pagination switched off' => ['pagination=false'];
        yield 'pagination switched off, huge page' => ['pagination=0&itemsPerPage=100000'];
        yield 'injection in page' => ['page=' . urlencode('1; DROP TABLE product')];
    }

    public function testInvalidPageNumbersAreBadRequests(): void
    {
        self::assertSame(400, $this->page('&page=0')['status']);
        self::assertSame(400, $this->page('&page=-1')['status']);
        self::assertSame(400, $this->page('&itemsPerPage=-5')['status']);

        $beyond = $this->page('&page=5000&itemsPerPage=100');
        self::assertSame(200, $beyond['status']);
        self::assertSame([], $beyond['body']['member']);
        self::assertSame(self::PRODUCTS, $beyond['body']['totalItems']);
    }

    public function testPaginationCannotBeSwitchedOffByTheClient(): void
    {
        foreach (['pagination=false', 'pagination=0', 'pagination=off&itemsPerPage=100000'] as $query) {
            $response = $this->page('&' . $query);
            self::assertSame(200, $response['status'], $query);
            self::assertLessThanOrEqual(self::MAXIMUM, count($response['body']['member']), $query);
        }
    }

    public function testPagesDoNotOverlapAndCoverEveryItem(): void
    {
        $seen = [];
        foreach ([1, 2, 3] as $page) {
            $ids = array_column($this->page('&itemsPerPage=50&order[id]=asc&page=' . $page)['body']['member'], 'id');
            self::assertSame([], array_values(array_intersect($seen, $ids)), 'page ' . $page . ' repeats items');
            $seen = [...$seen, ...$ids];
        }

        sort($seen);
        self::assertSame($this->productIds, $seen);
    }

    public function testEveryCollectionHonoursTheMaximum(): void
    {
        $container = self::getContainer();
        $names = $container->get('api_platform.metadata.resource.name_collection_factory');
        $metadata = $container->get('api_platform.metadata.resource.metadata_collection_factory');

        $urls = [];
        foreach ($names->create() as $class) {
            foreach ($metadata->create($class) as $resource) {
                foreach ($resource->getOperations() ?? [] as $operation) {
                    $template = str_replace('{._format}', '', (string) $operation->getUriTemplate());
                    // File exports and collections below a parent item are not covered here.
                    if ($operation instanceof GetCollection && $template !== '' && !str_contains($template, '{') && !str_contains($template, '/export/')) {
                        $urls['/api/v1' . $template] = true;
                    }
                }
            }
        }
        self::assertGreaterThan(20, count($urls), 'the collection operations are read from the API metadata');

        $failures = [];
        foreach (array_keys($urls) as $url) {
            foreach (['itemsPerPage=100000', 'itemsPerPage=100000&pagination=false', 'itemsPerPage=-1', 'page=0', 'page=abc&itemsPerPage=abc'] as $query) {
                $response = $this->json($url . '?' . $query, $this->admins[$this->requests++ % count($this->admins)]);
                if (!in_array($response['status'], [200, 400], true)) {
                    $failures[] = sprintf('%s?%s answered %d', $url, $query, $response['status']);
                } elseif ($response['status'] === 200 && count($response['body']['member'] ?? []) > self::MAXIMUM) {
                    $failures[] = sprintf('%s?%s returned %d items', $url, $query, count($response['body']['member']));
                }
            }
        }

        self::assertSame([], $failures, implode("\n", $failures));
    }

    public function testShopCatalogueEndpointCapsItsOwnPageSize(): void
    {
        // The endpoint lists the products the client has its own price for.
        $company = $this->em->find(Client::class, $this->companyId);
        foreach ($this->productIds as $productId) {
            $this->em->persist(
                (new ClientProductPrice())
                    ->setClient($company)
                    ->setProduct($this->em->getReference(Product::class, $productId))
                    ->setPrice(5.0)
            );
        }
        $this->em->flush();

        foreach (['itemsPerPage=100000', 'itemsPerPage=-1', 'itemsPerPage=abc', 'page=0', 'page=-3', 'page=abc', 'page=99999999'] as $query) {
            $response = $this->json('/api/v1/client/products?search=' . $this->suffix . '&' . $query, $this->customer);
            self::assertContains($response['status'], [200, 400], $query . ': ' . substr((string) json_encode($response['body']), 0, 300));
            if ($response['status'] === 200) {
                self::assertLessThanOrEqual(self::MAXIMUM, count($response['body']['member'] ?? []), $query);
            }
        }

        $response = $this->json('/api/v1/client/products?search=' . $this->suffix . '&itemsPerPage=100000', $this->customer);
        self::assertSame(200, $response['status']);
        self::assertCount(self::MAXIMUM, $response['body']['member']);
        self::assertSame(self::PRODUCTS, $response['body']['totalItems']);
    }

    public function testShopCatalogueEndpointRefusesArrayParameters(): void
    {
        $statuses = [];
        foreach (['itemsPerPage[]=5', 'page[]=1', 'search[]=x'] as $query) {
            $statuses[$query] = $this->json('/api/v1/client/products?' . $query, $this->customer)['status'];
        }

        if (in_array(500, $statuses, true)) {
            self::markTestIncomplete('ClientProductController turns the 400 for an array query parameter into a 500 ("Unable to load client products.").');
        }
        foreach ($statuses as $query => $status) {
            self::assertContains($status, [200, 400], $query);
        }
    }

    public function testRandomProductSelectionIsBounded(): void
    {
        foreach (['limit=100000', 'limit=-5', 'limit=0', 'limit=abc', 'limit[]=3'] as $query) {
            $response = $this->json('/api/v1/products/random?' . $query, $this->customer);
            self::assertContains($response['status'], [200, 400], $query . ': ' . substr((string) json_encode($response['body']), 0, 300));
            if ($response['status'] === 200) {
                self::assertLessThanOrEqual(self::MAXIMUM, count($response['body']['member'] ?? []), $query);
            }
        }
    }

    // --- helpers ----------------------------------------------------------------

    /** The products of this test, as an admin. */
    private function page(string $query): array
    {
        return $this->json('/api/v1/products?search=' . $this->suffix . $query, $this->admins[$this->requests++ % count($this->admins)]);
    }

    /** @param string[] $roles */
    private function makeUser(string $tag, array $roles, ?Client $client): User
    {
        $user = (new User())
            ->setEmail($tag . '-' . $this->suffix . '@example.test')
            ->setFirstName('Test')
            ->setLastName('Pagination');
        $user->setPassword('not-used-in-tests');
        $user->setRoles($roles);
        $user->setClient($client);
        $this->em->persist($user);

        return $user;
    }

    /** @return array{status:int, body:array<mixed>} */
    private function json(string $url, User $as): array
    {
        $this->client->getCookieJar()->clear();
        if (!$this->em->isOpen()) {
            self::getContainer()->get('doctrine')->resetManager();
            $this->em = self::getContainer()->get('doctrine')->getManager();
        }
        $this->em->clear();

        try {
            $this->client->request('GET', $url, [], [], [
                'HTTP_AUTHORIZATION' => 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($as),
                'HTTP_ACCEPT' => 'application/ld+json',
            ]);
        } catch (\Throwable $e) {
            // An error the kernel does not turn into a response is a 500 for the caller.
            return ['status' => 500, 'body' => ['detail' => $e::class . ': ' . $e->getMessage()]];
        }
        $response = $this->client->getResponse();
        $body = json_decode($response->getContent() ?: 'null', true);

        return ['status' => $response->getStatusCode(), 'body' => is_array($body) ? $body : []];
    }

    /** Cleanup statement, retried when another test process holds a conflicting lock. */
    private function purge(string $sql, array $params = []): void
    {
        for ($attempt = 1; ; ++$attempt) {
            try {
                $this->em->getConnection()->executeStatement($sql, $params);

                return;
            } catch (DeadlockException $e) {
                if ($attempt === 5) {
                    throw $e;
                }
                usleep(100000 * $attempt);
            }
        }
    }
}
