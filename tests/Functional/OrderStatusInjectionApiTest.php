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
 * Coverage against order-status injection:
 *  - A customer cannot create an order in an arbitrary downstream status
 *    (e.g. "delivered"): the server forces new orders to draft/new, so the
 *    workflow, payment states and notifications can't be skipped.
 *  - A garbage status string is rejected by validation (Assert\Choice).
 *  - On an existing order a customer can only do what the webshop offers: edit and
 *    submit a draft, and (un)archive anything. No status injection through PATCH,
 *    no editing and no deleting once the order is past draft.
 *
 * Builds its own fixtures with a unique per-run suffix and cleans them up.
 */
final class OrderStatusInjectionApiTest extends WebTestCase
{
    use OrderPlacementFixtures;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private string $suffix;

    private Client $clientA;
    private User $customer;
    private Product $product;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);

        $this->suffix = bin2hex(random_bytes(4));

        $this->clientA = (new Client())
            ->setName('Order Test ' . $this->suffix)
            ->setCode('OT-' . $this->suffix);
        $this->em->persist($this->clientA);

        $this->customer = (new User())
            ->setEmail('customer-' . $this->suffix)
            ->setFirstName('Test')
            ->setLastName('Customer');
        $this->customer->setPassword('not-used');
        $this->customer->setRoles(['ROLE_CLIENT']);
        $this->customer->setClient($this->clientA);
        $this->em->persist($this->customer);

        $this->product = (new Product())
            ->setName('Test Product ' . $this->suffix)
            ->setSlug('test-product-' . $this->suffix)
            ->setPrice(9.99);
        $this->em->persist($this->product);

        $this->em->flush();
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->em) && $this->em->isOpen()) {
                $this->removePlacementFixtures($this->em);
                $conn = $this->em->getConnection();
                $like = '%-' . $this->suffix;
                // FK-safe order: order_item -> order -> user -> product -> client.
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

    public function testCustomerCannotCreateOrderInArbitraryStatus(): void
    {
        $response = $this->post('/api/v1/orders', [
            'isDraft' => true,
            'status' => 'delivered', // valid enum value, but a customer must not set it on create
            'items' => [[
                'product' => '/api/v1/products/' . $this->product->getId(),
                'quantity' => 1,
            ]],
        ]);

        self::assertSame(201, $response['status'], 'Order create should succeed. Body: ' . json_encode($response['body']));
        $status = $response['body']['status'] ?? null;
        // The injected downstream status must be overridden to a safe create status.
        // (Sending an explicit status flips isDraft off, so it resolves to "new".)
        self::assertNotSame('delivered', $status, 'A customer must not be able to create a "delivered" order.');
        self::assertContains($status, ['draft', 'new'], 'Create status must be forced to draft/new.');
    }

    public function testInvalidStatusIsRejected(): void
    {
        $response = $this->post('/api/v1/orders', [
            'isDraft' => true,
            'status' => 'totally_not_a_status',
            'items' => [[
                'product' => '/api/v1/products/' . $this->product->getId(),
                'quantity' => 1,
            ]],
        ]);

        self::assertSame(422, $response['status'], 'A garbage status string must fail validation.');
    }

    // --- existing orders: status injection through PATCH -----------------------

    public function testCustomerCannotDriveWorkflowTransitionsThroughPatch(): void
    {
        // Every one of these is a valid workflow transition, so checking only for
        // "is there a transition?" is not enough: they are admin actions.
        $transitions = [
            ['new', 'in_process'],
            ['new', 'waiting_for_payment'],
            ['new', 'canceled'],
            ['waiting_for_payment', 'paid'],
            ['ready_for_shipment', 'shipped'],
            ['shipped', 'delivered'],
            ['delivered', 'paid'],
        ];

        foreach ($transitions as [$from, $to]) {
            $orderId = $this->createSubmittedOrder($from);

            $response = $this->patch('/api/v1/orders/' . $orderId, ['status' => $to, 'cancellationReason' => 'because']);

            self::assertSame(403, $response['status'], "$from -> $to: " . json_encode($response['body']));
            self::assertSame($from, $this->statusOf($orderId), "$from -> $to must not be applied");
        }
    }

    public function testCustomerCannotTurnASubmittedOrderBackIntoADraft(): void
    {
        $orderId = $this->createSubmittedOrder('shipped');

        self::assertSame(403, $this->patch('/api/v1/orders/' . $orderId, ['isDraft' => true])['status']);
        self::assertSame(403, $this->patch('/api/v1/orders/' . $orderId, ['status' => 'draft'])['status']);
        self::assertSame(403, $this->post('/api/v1/orders/' . $orderId . '/save-draft', [])['status']);
        self::assertSame(403, $this->post('/api/v1/orders/' . $orderId . '/submit', [])['status']);

        self::assertSame('shipped', $this->statusOf($orderId));
    }

    public function testCustomerCannotCancelADraftIntoAnotherStatus(): void
    {
        $orderId = $this->createDraft();

        $response = $this->patch('/api/v1/orders/' . $orderId, ['status' => 'delivered']);

        self::assertSame(403, $response['status'], json_encode($response['body']));
        self::assertSame('draft', $this->statusOf($orderId));
    }

    // --- existing orders: edit / delete after submit ------------------------------

    public function testCustomerCannotEditASubmittedOrder(): void
    {
        $orderId = $this->createSubmittedOrder('new');
        $before = $this->snapshot($orderId);

        $attempts = [
            'items replaced' => ['items' => [['product' => '/api/v1/products/' . $this->product->getId(), 'quantity' => 50]]],
            'items emptied' => ['items' => []],
            'shipping address' => ['shippingAddress' => 'Somewhere else 1, 1010 Vienna'],
            'billing address' => ['billingAddress' => 'Someone else, 1010 Vienna'],
            'customer reference' => ['customerReference' => 'changed'],
            'notes' => ['notes' => 'changed'],
            'tracking number' => ['trackingNumber' => 'JD0000000000'],
            'archive + smuggled field' => ['isArchived' => true, 'notes' => 'smuggled'],
        ];
        foreach ($attempts as $label => $payload) {
            $response = $this->patch('/api/v1/orders/' . $orderId, $payload);
            self::assertSame(403, $response['status'], $label . ': ' . json_encode($response['body']));
            self::assertSame($before, $this->snapshot($orderId), $label . ' must leave the order untouched');
        }
    }

    public function testCustomerCannotDeleteASubmittedOrder(): void
    {
        $orderId = $this->createSubmittedOrder('new');

        $response = $this->send('DELETE', '/api/v1/orders/' . $orderId);

        self::assertSame(403, $response['status'], json_encode($response['body']));
        self::assertSame('new', $this->statusOf($orderId), 'the order must still exist');
    }

    // --- the legitimate webshop flows still work -----------------------------------

    public function testCustomerCanArchiveAndUnarchiveASubmittedOrderWithoutRepricing(): void
    {
        $orderId = $this->createSubmittedOrder('delivered');
        // The catalogue price moves after the order was placed: archiving must not
        // re-price the order.
        $this->em->getConnection()->executeStatement('UPDATE product SET price = 99.99 WHERE id = :id', ['id' => $this->product->getId()]);
        $before = $this->snapshot($orderId);

        $archive = $this->patch('/api/v1/orders/' . $orderId, ['isArchived' => true]);
        self::assertSame(200, $archive['status'], json_encode($archive['body']));
        self::assertTrue($archive['body']['isArchived'] ?? null);

        $unarchive = $this->patch('/api/v1/orders/' . $orderId, ['isArchived' => false]);
        self::assertSame(200, $unarchive['status'], json_encode($unarchive['body']));
        self::assertFalse($unarchive['body']['isArchived'] ?? null);

        self::assertSame($before, $this->snapshot($orderId), 'status, total and line prices are unchanged');
    }

    public function testCustomerCanEditSubmitAndDeleteTheirDrafts(): void
    {
        // Edit a draft,
        $draftId = $this->createDraft();
        $edit = $this->patch('/api/v1/orders/' . $draftId, [
            'customerReference' => 'PO-1',
            'items' => [['product' => '/api/v1/products/' . $this->product->getId(), 'quantity' => 3]],
        ]);
        self::assertSame(200, $edit['status'], json_encode($edit['body']));
        self::assertSame('draft', $this->statusOf($draftId));
        self::assertSame(3, (int) $this->em->getConnection()->fetchOne('SELECT SUM(quantity) FROM order_item WHERE order_ref_id = :id', ['id' => $draftId]));

        // submit it (PATCH isDraft=false),
        $submit = $this->patch('/api/v1/orders/' . $draftId, ['isDraft' => false]);
        self::assertSame(200, $submit['status'], json_encode($submit['body']));
        self::assertSame('new', $this->statusOf($draftId));

        // submit another one through the dedicated endpoint,
        $secondId = $this->createDraft();
        $submit = $this->post('/api/v1/orders/' . $secondId . '/submit', []);
        self::assertContains($submit['status'], [200, 201], json_encode($submit['body']));
        self::assertSame('new', $this->statusOf($secondId));

        // and delete a draft.
        $thirdId = $this->createDraft();
        self::assertSame(204, $this->send('DELETE', '/api/v1/orders/' . $thirdId)['status']);
        self::assertFalse($this->statusOf($thirdId), 'the draft is gone');
    }

    public function testAdminKeepsFullControlOverSubmittedOrders(): void
    {
        $admin = (new User())
            ->setEmail('admin-' . $this->suffix)
            ->setFirstName('Test')
            ->setLastName('Admin');
        $admin->setPassword('not-used');
        $admin->setRoles(['ROLE_ADMIN']);
        $this->em->persist($admin);
        $this->em->flush();

        $orderId = $this->createSubmittedOrder('new');

        $response = $this->patch('/api/v1/orders/' . $orderId, ['status' => 'in_process', 'notes' => 'handled'], $admin);
        self::assertSame(200, $response['status'], json_encode($response['body']));
        self::assertSame('in_process', $this->statusOf($orderId));

        self::assertSame(204, $this->send('DELETE', '/api/v1/orders/' . $orderId, null, 'application/ld+json', $admin)['status']);
    }

    // --- helpers ------------------------------------------------------------------

    private function createDraft(): int
    {
        $response = $this->post('/api/v1/orders', [
            'isDraft' => true,
            'items' => [['product' => '/api/v1/products/' . $this->product->getId(), 'quantity' => 1]],
        ]);
        self::assertSame(201, $response['status'], json_encode($response['body']));
        self::assertSame('draft', $response['body']['status'] ?? null);

        return (int) $response['body']['id'];
    }

    /** A submitted order of the customer, moved to $status the way an admin would have. */
    private function createSubmittedOrder(string $status): int
    {
        $response = $this->post('/api/v1/orders', [
            'isDraft' => false,
            'items' => [['product' => '/api/v1/products/' . $this->product->getId(), 'quantity' => 2]],
        ]);
        self::assertSame(201, $response['status'], json_encode($response['body']));
        $orderId = (int) $response['body']['id'];

        if ($status !== 'new') {
            $this->em->getConnection()->executeStatement('UPDATE `order` SET status = :s WHERE id = :id', ['s' => $status, 'id' => $orderId]);
        }

        return $orderId;
    }

    private function statusOf(int $orderId): string|false
    {
        return $this->em->getConnection()->fetchOne('SELECT status FROM `order` WHERE id = :id', ['id' => $orderId]);
    }

    /** @return array<string, mixed> everything a customer must not be able to alter after submitting */
    private function snapshot(int $orderId): array
    {
        $conn = $this->em->getConnection();

        return [
            'order' => $conn->fetchAssociative(
                'SELECT status, is_draft, total_amount, notes, customer_reference, shipping_address, billing_address, tracking_number, user_id
                 FROM `order` WHERE id = :id',
                ['id' => $orderId]
            ),
            'items' => $conn->fetchAllAssociative(
                'SELECT product_id, quantity, unit_price, subtotal FROM order_item WHERE order_ref_id = :id ORDER BY id',
                ['id' => $orderId]
            ),
        ];
    }

    /** @return array{status:int, body:array<mixed>} */
    private function patch(string $url, array $json, ?User $as = null): array
    {
        return $this->send('PATCH', $url, $json, 'application/merge-patch+json', $as);
    }

    /** @return array{status:int, body:array<mixed>} */
    /** POST as the customer; an order carries the company's delivery address and types. */
    private function post(string $url, array $json): array
    {
        if ($url === '/api/v1/orders') {
            $json += $this->placement($this->em, $this->clientA);
        }

        return $this->send('POST', $url, $json);
    }

    /** @return array{status:int, body:array<mixed>} */
    private function send(string $method, string $url, ?array $json = null, string $contentType = 'application/ld+json', ?User $as = null): array
    {
        // A rejected write leaves its changes on the managed entity; never let them
        // ride along into the next request of the same test.
        $this->em->clear();

        $this->client->request($method, $url, [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::getContainer()
                ->get(JWTTokenManagerInterface::class)->create($as ?? $this->customer),
            'HTTP_ACCEPT' => 'application/ld+json',
            'CONTENT_TYPE' => $contentType,
        ], $json !== null ? json_encode($json, JSON_THROW_ON_ERROR) : null);

        $response = $this->client->getResponse();
        $body = json_decode($response->getContent() ?: 'null', true);

        return ['status' => $response->getStatusCode(), 'body' => is_array($body) ? $body : []];
    }
}
