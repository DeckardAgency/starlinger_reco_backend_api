<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use ApiPlatform\Metadata\GetCollection;
use App\Entity\Client;
use App\Entity\Product;
use App\Entity\User;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Collection filters with hostile input: SQL metacharacters, very long strings, wrong
 * types and arrays where a scalar is expected. A filter may ignore the value (200) or
 * refuse it (400); it must never fail with a 500, and a quote in a search term is text,
 * not SQL.
 *
 * The filter parameters are read from the API metadata, so a filter added to a resource
 * is covered without touching this test. Fixtures carry a unique per-run suffix and are
 * deleted in tearDown.
 */
final class FilterRobustnessApiTest extends WebTestCase
{
    /** Search filters that call trim() on the raw query value. */

    private const ADMINS = 40;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private string $suffix;
    /** @var list<User> rotated so that no single account nears the API rate limit */
    private array $admins = [];
    /** @var list<int> */
    private array $userIds = [];
    private int $requests = 0;
    private int $companyId;
    private int $productId;
    /** A product that contains none of the words of the injection terms. */
    private int $otherProductId;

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
        $company = (new Client())->setName("FR O'Brien & Sons " . $this->suffix)->setCode('FR-' . $this->suffix);
        $this->em->persist($company);

        for ($i = 0; $i < self::ADMINS; ++$i) {
            $admin = (new User())
                ->setEmail('fr-admin' . $i . '-' . $this->suffix . '@example.test')
                ->setFirstName('Filter')
                ->setLastName('Admin');
            $admin->setPassword('not-used-in-tests');
            $admin->setRoles(['ROLE_ADMIN']);
            $this->em->persist($admin);
            $this->admins[] = $admin;
        }

        $customer = (new User())
            ->setEmail('fr-customer-' . $this->suffix . '@example.test')
            ->setFirstName("D'Arcy")
            ->setLastName('FR ' . $this->suffix);
        $customer->setPassword('not-used-in-tests');
        $customer->setRoles(['ROLE_CLIENT']);
        $customer->setClient($company);
        $this->em->persist($customer);

        $product = (new Product())
            ->setName("FR 5' Bolt 100% " . $this->suffix)
            ->setSlug('fr-bolt-' . $this->suffix)
            ->setPartNo('FR-' . $this->suffix)
            ->setPrice(10.0);
        $this->em->persist($product);
        $other = (new Product())
            ->setName('FR Washer plate')
            ->setSlug('fr-washer-' . $this->suffix)
            ->setPartNo('FRW-' . $this->suffix)
            ->setPrice(10.0);
        $this->em->persist($other);
        $this->em->flush();

        $this->userIds = array_map(static fn (User $u) => (int) $u->getId(), [...$this->admins, $customer]);
        $this->companyId = (int) $company->getId();
        $this->productId = (int) $product->getId();
        $this->otherProductId = (int) $other->getId();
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
                $this->purge("DELETE FROM user WHERE id IN ({$users})");
                $this->purge('DELETE FROM product WHERE id IN (:a, :b)', ['a' => $this->productId ?? 0, 'b' => $this->otherProductId ?? 0]);
                $this->purge('DELETE FROM client WHERE id = :id', ['id' => $this->companyId ?? 0]);
            }
        } finally {
            parent::tearDown();
        }
    }

    public function testHostileFilterValuesNeverCauseAServerError(): void
    {
        $long = str_repeat('A', 4000);
        $values = [
            "' OR '1'='1",
            "x'; DROP TABLE `user`; --",
            '%_\\%',
            "\0null",
            $long,
            '99999999999999999999999',
            'not-a-date',
        ];

        $collections = $this->collections();
        self::assertGreaterThan(20, count($collections), 'the collection operations are read from the API metadata');

        $failures = [];
        $checked = 0;
        foreach ($collections as $url => $parameters) {
            foreach ($values as $value) {
                $queries = array_map(static fn (string $parameter) => http_build_query([$parameter => $value]), $parameters);
                $checked += count($queries);
                foreach ($this->probe($url, $queries) as $query => $status) {
                    $failures[] = sprintf('%s?%s answered %d', $url, addcslashes(substr(urldecode($query), 0, 60), "\0"), $status);
                }
            }
        }

        self::assertGreaterThan(500, $checked);
        self::assertSame([], $failures, implode("\n", array_slice($failures, 0, 40)));
    }

    public function testArraysWhereAScalarIsExpectedNeverCauseAServerError(): void
    {
        $failures = [];
        foreach ($this->collections() as $url => $parameters) {
            // "name" becomes name[]=x and name[a][b]=x; "order[name]" becomes order[name][]=x.
            foreach (['%s[]=x', '%s[a][b]=x', '%1$s[]=x&%1$s[]=%%27+OR+1%%3D1'] as $shape) {
                $queries = array_map(static fn (string $parameter) => sprintf($shape, $parameter), $parameters);
                foreach ($this->probe($url, $queries) as $query => $status) {
                    $failures[] = sprintf('%s?%s answered %d', $url, $query, $status);
                }
            }
        }

        self::assertSame([], $failures, implode("\n", array_slice($failures, 0, 40)));
    }

    public function testQuotesInASearchTermAreTextNotSql(): void
    {
        // A term with a quote finds the matching row.
        $clients = $this->members('/api/v1/clients?search=' . urlencode("O'Brien & Sons " . $this->suffix));
        self::assertSame([$this->companyId], array_column($clients, 'id'));

        $users = $this->members('/api/v1/users?search=' . urlencode("D'Arcy") . '&itemsPerPage=100');
        self::assertContains('fr-customer-' . $this->suffix . '@example.test', array_column($users, 'email'));

        $products = $this->members('/api/v1/products?search=' . urlencode("5' Bolt 100% " . $this->suffix));
        self::assertSame([$this->productId], array_column($products, 'id'));

        $injections = ["' OR '1'='1", "x' OR 1=1 -- ", "') OR ('1'='1", "%' UNION SELECT 1 -- "];

        // An always-true injection finds nothing: no row contains that text.
        foreach (['clients', 'users'] as $resource) {
            foreach ($injections as $injection) {
                $response = $this->json('/api/v1/' . $resource . '?search=' . urlencode($injection . ' ' . $this->suffix));
                self::assertSame(200, $response['status'], $resource . ' with ' . $injection);
                self::assertSame(0, $response['body']['totalItems'] ?? null, $resource . ' with ' . $injection);
            }
        }

        // The product search falls back to single words (the run's marker finds the bolt),
        // so it is asked about a product that holds none of the words: an injected
        // always-true condition would list it.
        foreach ($injections as $injection) {
            $response = $this->json('/api/v1/products?id=' . $this->otherProductId . '&search=' . urlencode($injection . ' ' . $this->suffix));
            self::assertSame(200, $response['status'], 'products with ' . $injection);
            self::assertSame(0, $response['body']['totalItems'] ?? null, 'products with ' . $injection);
        }

        // The tables are still there and the fixtures untouched.
        $this->em->clear();
        self::assertNotNull($this->em->find(Client::class, $this->companyId));
        self::assertNotNull($this->em->find(Product::class, $this->productId));
    }

    public function testPropertyFiltersDoNotMatchOnInjectedConditions(): void
    {
        $exact = $this->members('/api/v1/clients?code=' . urlencode('FR-' . $this->suffix));
        self::assertSame([$this->companyId], array_column($exact, 'id'));

        foreach (["FR-{$this->suffix}' OR '1'='1", "' OR code LIKE 'FR-%", "x' OR ''='"] as $value) {
            $response = $this->json('/api/v1/clients?code=' . urlencode($value));
            self::assertSame(200, $response['status'], $value);
            self::assertSame(0, $response['body']['totalItems'] ?? null, $value);
        }
    }

    public function testBooleanFiltersIgnoreValuesThatAreNotBooleans(): void
    {
        foreach (['hasClient', 'hasRole'] as $filter) {
            foreach (['maybe', '2', "true' OR '1'='1", 'null'] as $value) {
                $ids = array_column($this->members('/api/v1/users?itemsPerPage=100&search=' . $this->suffix . '&' . $filter . '=' . urlencode($value)), 'id');
                sort($ids);
                $expected = $this->userIds;
                sort($expected);
                self::assertSame($expected, $ids, $filter . '=' . $value . ' must not filter');
            }
        }

        $withClient = array_column($this->members('/api/v1/users?itemsPerPage=100&search=' . $this->suffix . '&hasClient=true'), 'email');
        self::assertSame(['fr-customer-' . $this->suffix . '@example.test'], $withClient);

        foreach (['maybe', "1' OR '1'='1"] as $value) {
            $ids = array_column($this->members('/api/v1/clients?search=' . $this->suffix . '&hasActiveDeliveryAddress=' . urlencode($value)), 'id');
            self::assertSame([$this->companyId], $ids, 'hasActiveDeliveryAddress=' . $value . ' must not filter');
        }
        self::assertSame([], $this->members('/api/v1/clients?search=' . $this->suffix . '&hasActiveDeliveryAddress=true'));
    }

    public function testOrderParametersAcceptOnlyDirections(): void
    {
        foreach (['sideways', "asc; DROP TABLE client", 'ASC,(SELECT 1)', ''] as $direction) {
            $response = $this->json('/api/v1/clients?search=' . $this->suffix . '&order[name]=' . urlencode($direction));
            self::assertContains($response['status'], [200, 400], 'order[name]=' . $direction);
        }

        // An unknown or nested property is ignored, not passed to the query.
        foreach (['order[password]=asc', 'order[users.password]=asc', 'order[name);--]=asc', 'order=asc'] as $query) {
            $response = $this->json('/api/v1/clients?search=' . $this->suffix . '&' . $query);
            self::assertContains($response['status'], [200, 400], $query);
        }

        $response = $this->json('/api/v1/users?search=' . $this->suffix . '&order[password]=asc&password=x&itemsPerPage=100');
        self::assertSame(200, $response['status']);
        self::assertCount(count($this->userIds), $response['body']['member'], 'filtering on a non-declared property has no effect');
    }

    public function testCustomQueryEndpointsSurviveHostileParameters(): void
    {
        $queries = [
            '/api/v1/dashboard/performance' => ['startDate', 'endDate'],
            '/api/v1/dashboard/order-status-distribution' => ['startDate', 'endDate'],
            '/api/dashboard/performance-overview' => ['startDate', 'endDate'],
            '/api/v1/delivery-cost/calculate' => ['countryId', 'weight', 'deliveryTypeId'],
            '/api/v1/client/' . $this->companyId . '/products' => ['search', 'product.name', 'product.partNo', 'page', 'itemsPerPage'],
            '/api/v1/documentations/categories' => ['search'],
        ];
        $values = ["' OR '1'='1", 'not-a-date', '2026-13-45', '-1', '1e999', str_repeat('9', 400), "\0", '%'];

        $failures = [];
        foreach ($queries as $url => $parameters) {
            foreach ($parameters as $parameter) {
                foreach ($values as $value) {
                    $status = $this->get($url . '?' . $parameter . '=' . urlencode($value));
                    if (!in_array($status, [200, 400, 404, 422], true)) {
                        $failures[$url . '?' . $parameter][] = substr($value, 0, 20) . ' => ' . $status;
                    }
                }
            }
        }

        if ($failures !== []) {
            $lines = [];
            foreach ($failures as $target => $results) {
                $lines[] = $target . ': ' . implode(', ', $results);
            }
            self::fail(implode("\n", $lines));
        }
        $this->addToAssertionCount(1);
    }

    // --- helpers ----------------------------------------------------------------

    /**
     * Every collection operation without URI variables, with its filter parameters.
     *
     * @return array<string, list<string>> URL => query parameter names
     */
    private function collections(): array
    {
        $container = self::getContainer();
        $names = $container->get('api_platform.metadata.resource.name_collection_factory');
        $metadata = $container->get('api_platform.metadata.resource.metadata_collection_factory');
        $filters = $container->get('api_platform.filter_locator');

        $collections = [];
        foreach ($names->create() as $class) {
            foreach ($metadata->create($class) as $resource) {
                foreach ($resource->getOperations() ?? [] as $operation) {
                    if (!$operation instanceof GetCollection) {
                        continue;
                    }
                    $template = str_replace('{._format}', '', (string) $operation->getUriTemplate());
                    // File exports are not paginated collections (and lower memory_limit for the process).
                    if ($template === '' || str_contains($template, '{') || str_contains($template, '/export/')) {
                        continue;
                    }

                    $parameters = [];
                    foreach ($operation->getFilters() ?? [] as $id) {
                        if ($filters->has($id)) {
                            array_push($parameters, ...array_keys($filters->get($id)->getDescription($class)));
                        }
                    }
                    // name[] is the array form of name; one of the two is enough here.
                    $parameters = array_filter($parameters, static fn (string $p) => !str_ends_with($p, '[]'));
                    $url = '/api/v1' . $template;
                    $collections[$url] = array_values(array_unique([...($collections[$url] ?? []), ...$parameters]));
                }
            }
        }
        ksort($collections);

        return $collections;
    }

    /**
     * Sends all query strings in one request; when that is not a plain 200, each one on
     * its own, so a refusal of one parameter does not hide a failure of another.
     *
     * @param list<string> $queries
     *
     * @return array<string, int> query => status, for every answer that is neither 200 nor 400
     */
    private function probe(string $url, array $queries): array
    {
        if ($queries === [] || $this->get($url . '?' . implode('&', $queries)) === 200) {
            return [];
        }

        $failures = [];
        foreach ($queries as $query) {
            $status = $this->get($url . '?' . $query);
            if (!in_array($status, [200, 400], true)) {
                $failures[$query] = $status;
            }
        }

        return $failures;
    }

    private function get(string $url): int
    {
        return $this->json($url)['status'];
    }

    /** @return list<array<string, mixed>> */
    private function members(string $url): array
    {
        $response = $this->json($url);
        self::assertSame(200, $response['status'], $url . ': ' . substr((string) json_encode($response['body']), 0, 300));

        return $response['body']['member'] ?? [];
    }

    /** @return array{status:int, body:array<mixed>} */
    private function json(string $url): array
    {
        $this->client->getCookieJar()->clear();
        if (!$this->em->isOpen()) {
            self::getContainer()->get('doctrine')->resetManager();
            $this->em = self::getContainer()->get('doctrine')->getManager();
        }
        $this->em->clear();
        $admin = $this->admins[$this->requests++ % count($this->admins)];

        try {
            $this->client->request('GET', $url, [], [], [
                'HTTP_AUTHORIZATION' => 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($admin),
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
