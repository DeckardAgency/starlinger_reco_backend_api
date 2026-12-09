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
 * The dashboard figures are tenant-scoped: admins see all clients, everyone else
 * only their own client's orders, and a non-admin without a client is refused.
 */
final class DashboardTenantIsolationApiTest extends WebTestCase
{
    use OrderPlacementFixtures;

    private const ENDPOINTS = [
        '/api/v1/dashboard/performance',
        '/api/dashboard/performance-overview',
        '/api/v1/dashboard/order-status-distribution',
    ];

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private string $suffix;
    private User $admin;
    private User $customerA;
    private User $customerB;
    private User $orphan;
    private Product $product;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->suffix = bin2hex(random_bytes(4));

        $clientA = (new Client())->setName('Dash A ' . $this->suffix)->setCode('DA-' . $this->suffix);
        $clientB = (new Client())->setName('Dash B ' . $this->suffix)->setCode('DB-' . $this->suffix);
        $this->em->persist($clientA);
        $this->em->persist($clientB);

        $this->admin = $this->makeUser('admin', ['ROLE_ADMIN'], null);
        $this->customerA = $this->makeUser('customer-a', ['ROLE_CLIENT'], $clientA);
        $this->customerB = $this->makeUser('customer-b', ['ROLE_CLIENT_ADMIN'], $clientB);
        $this->orphan = $this->makeUser('orphan', ['ROLE_CLIENT'], null);

        $this->product = (new Product())
            ->setName('Dash Product ' . $this->suffix)
            ->setSlug('dash-product-' . $this->suffix)
            ->setPrice(10.0);
        $this->em->persist($this->product);
        $this->em->flush();

        // One submitted order for A, two for B.
        $this->placeOrder($this->customerA);
        $this->placeOrder($this->customerB);
        $this->placeOrder($this->customerB);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->em) && $this->em->isOpen()) {
                $this->removePlacementFixtures($this->em);
                $conn = $this->em->getConnection();
                $like = '%-' . $this->suffix;
                $conn->executeStatement(
                    'DELETE oi FROM order_item oi
                     JOIN `order` o ON oi.order_ref_id = o.id
                     JOIN user u ON o.user_id = u.id
                     WHERE u.email LIKE :s',
                    ['s' => $like]
                );
                $conn->executeStatement(
                    'DELETE o FROM `order` o JOIN user u ON o.user_id = u.id WHERE u.email LIKE :s',
                    ['s' => $like]
                );
                $conn->executeStatement('DELETE FROM user WHERE email LIKE :s', ['s' => $like]);
                $conn->executeStatement('DELETE FROM product WHERE slug LIKE :s', ['s' => $like]);
                $conn->executeStatement('DELETE FROM client WHERE code LIKE :s', ['s' => $like]);
            }
        } finally {
            parent::tearDown();
        }
    }

    public function testCustomersOnlySeeTheirOwnClientsFigures(): void
    {
        foreach (['/api/v1/dashboard/performance', '/api/dashboard/performance-overview'] as $url) {
            $a = $this->get($url, $this->customerA);
            $b = $this->get($url, $this->customerB);
            $all = $this->get($url, $this->admin);

            self::assertSame(200, $a['status'], $url);
            self::assertSame(1, $a['body']['shopOrders']['value'] ?? null, $url . ': client A has exactly one order');
            self::assertSame(200, $b['status'], $url);
            self::assertSame(2, $b['body']['shopOrders']['value'] ?? null, $url . ': client B has exactly two orders');
            self::assertSame(200, $all['status'], $url);
            self::assertGreaterThanOrEqual(3, $all['body']['shopOrders']['value'] ?? 0, $url . ': admins see every client');
        }
    }

    public function testNonAdminWithoutAClientIsRefused(): void
    {
        foreach (self::ENDPOINTS as $url) {
            self::assertSame(403, $this->get($url, $this->orphan)['status'], $url);
            self::assertSame(200, $this->get($url, $this->admin)['status'], $url . ' (admin has no client either, and may)');
        }
    }

    // --- helpers ------------------------------------------------------------

    private function makeUser(string $tag, array $roles, ?Client $client): User
    {
        $user = (new User())
            ->setEmail($tag . '-' . $this->suffix)
            ->setFirstName('Test')
            ->setLastName(ucfirst($tag));
        $user->setPassword('not-used');
        $user->setRoles($roles);
        $user->setClient($client);
        $this->em->persist($user);

        return $user;
    }

    private function placeOrder(User $as): void
    {
        $this->client->request('POST', '/api/v1/orders', [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($as),
            'HTTP_ACCEPT' => 'application/ld+json',
            'CONTENT_TYPE' => 'application/ld+json',
        ], json_encode([
            'isDraft' => false,
            'items' => [['product' => '/api/v1/products/' . $this->product->getId(), 'quantity' => 1]],
        ] + ($as->getClient() !== null ? $this->placement($this->em, $as->getClient()) : []), JSON_THROW_ON_ERROR));
        self::assertSame(201, $this->client->getResponse()->getStatusCode(), $this->client->getResponse()->getContent() ?: '');
    }

    /** @return array{status:int, body:array<mixed>} */
    private function get(string $url, User $as): array
    {
        $this->client->request('GET', $url, [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($as),
            'HTTP_ACCEPT' => 'application/ld+json',
        ]);
        $response = $this->client->getResponse();
        $body = json_decode($response->getContent() ?: 'null', true);

        return ['status' => $response->getStatusCode(), 'body' => is_array($body) ? $body : []];
    }
}
