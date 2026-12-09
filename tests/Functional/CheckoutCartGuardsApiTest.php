<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Address;
use App\Entity\Client;
use App\Entity\Product;
use App\Entity\User;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * What `POST /orders/checkout` guards for the webshop cart:
 *  - the customer pays what the checkout showed (`groups[].expectedTotal`), else 409
 *    with what the cart costs now, and nothing is placed or debited;
 *  - lines that can no longer be ordered are named all at once (422), also inactive
 *    and deleted products, which used to fail as "unknown resource";
 *  - one cart (`cartKey`) becomes orders once: a repeated checkout returns them.
 */
final class CheckoutCartGuardsApiTest extends WebTestCase
{
    use OrderPlacementFixtures;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private string $suffix;

    private Client $company;
    private Client $agentCompany;
    private Client $customerB;
    private Client $customerC;
    private User $customer;
    private User $colleague;
    private User $agent;
    private Address $bDelivery;
    private Address $cDelivery;
    private Product $product;
    private Product $other;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->suffix = bin2hex(random_bytes(4));

        $this->company = $this->makeClient('CO', '1000.00');
        $this->agentCompany = $this->makeClient('AG', null)->setIsClientAgent(true);
        $this->customerB = $this->makeClient('B', '1000.00');
        $this->customerC = $this->makeClient('C', '1000.00');
        $this->agentCompany->addManagedClient($this->customerB);
        $this->agentCompany->addManagedClient($this->customerC);
        $this->bDelivery = $this->makeAddress($this->customerB);
        $this->cDelivery = $this->makeAddress($this->customerC);

        $this->customer = $this->makeUser('customer', ['ROLE_CLIENT'], $this->company);
        $this->colleague = $this->makeUser('colleague', ['ROLE_CLIENT'], $this->company);
        $this->agent = $this->makeUser('agent', ['ROLE_USER_CLIENT_AGENT', 'ROLE_CLIENT'], $this->agentCompany);

        $this->product = $this->makeProduct('p', 10.0);
        $this->other = $this->makeProduct('o', 2.5);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->em) && $this->em->isOpen()) {
                $this->removePlacementFixtures($this->em);
                $conn = $this->em->getConnection();
                $like = '%-' . $this->suffix;
                $conn->executeStatement(
                    'DELETE oi FROM order_item oi JOIN `order` o ON oi.order_ref_id = o.id
                     JOIN user u ON o.user_id = u.id WHERE u.email LIKE :s',
                    ['s' => $like]
                );
                $conn->executeStatement('DELETE o FROM `order` o JOIN user u ON o.user_id = u.id WHERE u.email LIKE :s', ['s' => $like]);
                $conn->executeStatement('DELETE FROM user WHERE email LIKE :s', ['s' => $like]);
                $conn->executeStatement('DELETE FROM product WHERE slug LIKE :s', ['s' => $like]);
                $conn->executeStatement('DELETE a FROM address a JOIN client c ON a.client_id = c.id WHERE c.code LIKE :s', ['s' => $like]);
                $conn->executeStatement(
                    'DELETE cam FROM client_agent_managed_clients cam
                     JOIN client c ON (cam.agent_client_id = c.id OR cam.managed_client_id = c.id)
                     WHERE c.code LIKE :s',
                    ['s' => $like]
                );
                $conn->executeStatement('DELETE FROM client WHERE code LIKE :s', ['s' => $like]);
            }
        } finally {
            parent::tearDown();
        }
    }

    // --- a. the total the checkout showed -----------------------------------

    public function testAnOrderThatCostsMoreThanShownIsNotPlaced(): void
    {
        // The cart showed 3 x 9,00 (the price when the product went into the cart).
        $r = $this->checkout($this->customer, [$this->ownGroup([[$this->product, 3]], 27.0)]);

        self::assertSame(409, $r['status'], 'Body: ' . json_encode($r['body']));
        self::assertSame('Your cart has been changed. Please review it before payment.', $r['body']['detail'] ?? null);
        $group = $r['body']['groups'][0] ?? [];
        self::assertSame(0, $group['index'] ?? null);
        self::assertSame(27.0, (float) ($group['expectedTotal'] ?? 0));
        self::assertSame(30.0, (float) ($group['total'] ?? 0));
        self::assertSame(30.0, (float) ($group['itemsTotal'] ?? 0));
        self::assertSame($this->product->getId(), $group['items'][0]['productId'] ?? null);
        self::assertSame(10.0, (float) ($group['items'][0]['unitPrice'] ?? 0));
        self::assertSame($this->company->getId(), $group['client']['id'] ?? null);

        self::assertSame(0, $this->orderCountFor($this->customer), 'Nothing is placed.');
        self::assertSame(0.0, $this->spentOf($this->company), 'Nothing is debited.');

        // Placed once the checkout shows (and sends) the price of today.
        $r = $this->checkout($this->customer, [$this->ownGroup([[$this->product, 3]], 30.0)]);
        self::assertSame(201, $r['status'], 'Body: ' . json_encode($r['body']));
        self::assertSame(30.0, $this->spentOf($this->company));
    }

    public function testHalfACentIsNoChange(): void
    {
        $r = $this->checkout($this->customer, [$this->ownGroup([[$this->product, 1], [$this->other, 3]], 17.504)]);
        self::assertSame(201, $r['status'], 'Body: ' . json_encode($r['body']));

        $r = $this->checkout($this->customer, [$this->ownGroup([[$this->product, 1], [$this->other, 3]], 17.49)]);
        self::assertSame(409, $r['status'], 'Body: ' . json_encode($r['body']));
    }

    /** Every changed order of an agent's checkout is reported in one answer, and none is placed. */
    public function testEveryChangedGroupIsReportedAndNoneIsPlaced(): void
    {
        $r = $this->checkout($this->agent, [
            $this->customerGroup($this->customerB, $this->bDelivery, [[$this->product, 1]], 10.0),   // as shown
            $this->customerGroup($this->customerC, $this->cDelivery, [[$this->other, 2]], 4.0),      // shown 2,00 each
        ]);

        self::assertSame(409, $r['status'], 'Body: ' . json_encode($r['body']));
        self::assertSame([1], array_column($r['body']['groups'] ?? [], 'index'), 'Only the changed order is listed.');
        self::assertSame(5.0, (float) ($r['body']['groups'][0]['total'] ?? 0));
        self::assertSame(0, $this->orderCountFor($this->agent), 'The unchanged order is not placed either.');
        self::assertSame(0.0, $this->spentOf($this->customerB));
        self::assertSame(0.0, $this->spentOf($this->customerC));
    }

    /** API callers that send no expectedTotal are not checked (POST /orders never is). */
    public function testWithoutExpectedTotalNothingIsCompared(): void
    {
        $r = $this->checkout($this->customer, [$this->ownGroup([[$this->product, 2]], null)]);
        self::assertSame(201, $r['status'], 'Body: ' . json_encode($r['body']));
    }

    // --- b. lines that can no longer be ordered ------------------------------

    public function testEveryUnavailableLineOfEveryGroupIsNamedAtOnce(): void
    {
        $inactive = $this->makeProduct('inactive', 5.0)->setIsActive(false);
        $soldOut = $this->makeProduct('soldout', 5.0)->setInStock(false);
        $gone = $this->makeProduct('gone', 5.0);
        $this->em->flush();
        $goneId = (int) $gone->getId();
        $this->em->remove($gone);
        $this->em->flush();

        $r = $this->checkout($this->agent, [
            $this->customerGroup($this->customerB, $this->bDelivery, [[$this->product, 1], [$inactive, 1]], null),
            $this->customerGroup($this->customerC, $this->cDelivery, [[$soldOut, 2], [$goneId, 1], [$inactive, 1]], null),
        ]);

        self::assertSame(422, $r['status'], 'Body: ' . json_encode($r['body']));
        self::assertSame(
            [$inactive->getId(), $soldOut->getId(), $goneId],
            array_column($r['body']['unavailableProducts'] ?? [], 'productId'),
            'Each product once, in cart order; the deleted one by its id.'
        );
        self::assertSame('inactive-' . $this->suffix, $r['body']['unavailableProducts'][0]['partNo'] ?? null);
        self::assertSame(['productId' => $goneId, 'partNo' => null, 'name' => null], $r['body']['unavailableProducts'][2] ?? null);
        self::assertSame(
            sprintf('These products are no longer available: inactive-%1$s, soldout-%1$s, #%2$d.', $this->suffix, $goneId),
            $r['body']['detail'] ?? null
        );
        self::assertSame(0, $this->orderCountFor($this->agent));
    }

    /** A draft may keep an out-of-stock line (the shop blocks placing it), not a product that is gone. */
    public function testDraftsKeepOutOfStockLinesButNotInactiveOnes(): void
    {
        $inactive = $this->makeProduct('inactive', 5.0)->setIsActive(false);
        $soldOut = $this->makeProduct('soldout', 5.0)->setInStock(false);
        $this->em->flush();

        $draft = $this->checkout($this->customer, [$this->ownGroup([[$soldOut, 1]], null)], ['isDraft' => true]);
        self::assertSame(201, $draft['status'], 'Body: ' . json_encode($draft['body']));

        $draft = $this->checkout($this->customer, [$this->ownGroup([[$inactive, 1]], null)], ['isDraft' => true]);
        self::assertSame(422, $draft['status'], 'Body: ' . json_encode($draft['body']));
        self::assertSame([$inactive->getId()], array_column($draft['body']['unavailableProducts'] ?? [], 'productId'));
    }

    // --- c. one order per cart -----------------------------------------------

    public function testTheSameCartIsPlacedOnce(): void
    {
        $key = '4f9c1b52-7d0e-4c38-9a51-0b6c2f9e8d17';
        $messagesBefore = $this->messengerCount();

        $first = $this->checkout($this->customer, [$this->ownGroup([[$this->product, 2]], 20.0)], ['cartKey' => $key]);
        self::assertSame(201, $first['status'], 'Body: ' . json_encode($first['body']));
        $messagesAfterFirst = $this->messengerCount();
        self::assertGreaterThan($messagesBefore, $messagesAfterFirst);

        // The response got lost and the customer clicks again: the same order comes back,
        // even though the price changed meanwhile (nothing is placed, so nothing to compare).
        $this->product->setPrice(11.0);
        $this->em->flush();
        $again = $this->checkout($this->customer, [$this->ownGroup([[$this->product, 2]], 20.0)], ['cartKey' => strtoupper($key)]);

        self::assertSame(200, $again['status'], 'Body: ' . json_encode($again['body']));
        self::assertSame($first['body']['checkoutReference'], $again['body']['checkoutReference']);
        self::assertSame(array_column($first['body']['orders'], 'id'), array_column($again['body']['orders'], 'id'));
        self::assertSame(2, $again['body']['orders'][0]['items'][0]['quantity'] ?? null, 'Same shape as a placed checkout.');
        self::assertSame(1, $this->orderCountFor($this->customer));
        self::assertSame(20.0, $this->spentOf($this->company), 'Debited once.');
        self::assertSame($messagesAfterFirst, $this->messengerCount(), 'No second confirmation.');
        self::assertSame($key, $this->em->getConnection()->fetchOne(
            'SELECT cart_key FROM `order` WHERE id = :id',
            ['id' => $first['body']['orders'][0]['id']]
        ));

        // The key belongs to the user's cart: a colleague's cart is a different cart.
        $colleague = $this->checkout($this->colleague, [$this->ownGroup([[$this->product, 1]], 11.0)], ['cartKey' => $key]);
        self::assertSame(201, $colleague['status'], 'Body: ' . json_encode($colleague['body']));
    }

    /** One checkout may create several orders (one per customer); all of them come back. */
    public function testAnAgentsCartComesBackWithAllItsOrders(): void
    {
        $key = '0d3e7a61-2b4c-4f8e-b1a9-6c5d4e3f2a10';
        $groups = [
            $this->customerGroup($this->customerB, $this->bDelivery, [[$this->product, 1]], 10.0),
            $this->customerGroup($this->customerC, $this->cDelivery, [[$this->other, 2]], 5.0),
        ];

        $first = $this->checkout($this->agent, $groups, ['cartKey' => $key]);
        self::assertSame(201, $first['status'], 'Body: ' . json_encode($first['body']));
        $again = $this->checkout($this->agent, $groups, ['cartKey' => $key]);

        self::assertSame(200, $again['status'], 'Body: ' . json_encode($again['body']));
        self::assertCount(2, $again['body']['orders']);
        self::assertSame(array_column($first['body']['orders'], 'id'), array_column($again['body']['orders'], 'id'));
        self::assertSame(2, $this->orderCountFor($this->agent));
    }

    /** Saving a draft charges nothing, so drafts are not tied to the cart. */
    public function testDraftsIgnoreTheCartKey(): void
    {
        $key = '9a8b7c6d-5e4f-4a3b-8c2d-1e0f9a8b7c6d';
        $draft = [$this->ownGroup([[$this->product, 1]], null)];

        self::assertSame(201, $this->checkout($this->customer, $draft, ['isDraft' => true, 'cartKey' => $key])['status']);
        self::assertSame(201, $this->checkout($this->customer, $draft, ['isDraft' => true, 'cartKey' => $key])['status']);
        self::assertSame(2, $this->orderCountFor($this->customer));
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM `order` WHERE cart_key = :k',
            ['k' => $key]
        ));
    }

    /** A checkout of the same cart still running (another tab) holds the lock: this one waits, then gives up. */
    public function testACartBeingPlacedIsNotPlacedTwice(): void
    {
        $key = '5b1d2c3e-4f5a-4b6c-9d7e-8f9a0b1c2d3e';
        $other = DriverManager::getConnection($this->em->getConnection()->getParams());
        $lock = 'reco_checkout_' . $this->customer->getId() . '_' . md5($key);
        self::assertSame(1, (int) $other->fetchOne('SELECT GET_LOCK(?, 0)', [$lock]));

        try {
            $r = $this->checkout($this->customer, [$this->ownGroup([[$this->product, 1]], 10.0)], ['cartKey' => $key]);
            self::assertSame(409, $r['status'], 'Body: ' . json_encode($r['body']));
            self::assertSame('This order is already being placed. Please check your orders before you try again.', $r['body']['detail'] ?? null);
            self::assertSame(0, $this->orderCountFor($this->customer));
        } finally {
            $other->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);
            $other->close();
        }

        $r = $this->checkout($this->customer, [$this->ownGroup([[$this->product, 1]], 10.0)], ['cartKey' => $key]);
        self::assertSame(201, $r['status'], 'Body: ' . json_encode($r['body']));
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT IS_FREE_LOCK(?)', [$lock]), 'Released after the checkout.');
    }

    public function testTheCartKeyMustBeAUuid(): void
    {
        $r = $this->checkout($this->customer, [$this->ownGroup([[$this->product, 1]], 10.0)], ['cartKey' => 'my-cart']);
        self::assertSame(400, $r['status'], 'Body: ' . json_encode($r['body']));
        self::assertSame('"cartKey" must be a UUID or null.', $r['body']['detail'] ?? null);
    }

    // --- helpers ------------------------------------------------------------

    /**
     * @param list<array{0: Product|int, 1: int}> $lines
     *
     * @return array<string, mixed>
     */
    private function ownGroup(array $lines, ?float $expectedTotal): array
    {
        return [
            'onBehalfOfClient' => null,
            'shippingAddressId' => $this->placement($this->em, $this->company)['shippingAddressId'],
            'items' => $this->items($lines),
        ] + ($expectedTotal !== null ? ['expectedTotal' => $expectedTotal] : []);
    }

    /**
     * @param list<array{0: Product|int, 1: int}> $lines
     *
     * @return array<string, mixed>
     */
    private function customerGroup(Client $customer, Address $delivery, array $lines, ?float $expectedTotal): array
    {
        return [
            'onBehalfOfClient' => '/api/v1/clients/' . $customer->getId(),
            'shippingAddressId' => $delivery->getId(),
            'items' => $this->items($lines),
        ] + ($expectedTotal !== null ? ['expectedTotal' => $expectedTotal] : []);
    }

    /**
     * @param list<array{0: Product|int, 1: int}> $lines
     *
     * @return list<array{product: string, quantity: int}>
     */
    private function items(array $lines): array
    {
        return array_map(
            static fn (array $l): array => [
                'product' => '/api/v1/products/' . ($l[0] instanceof Product ? $l[0]->getId() : $l[0]),
                'quantity' => $l[1],
            ],
            $lines
        );
    }

    /**
     * @param list<array<string, mixed>> $groups
     * @param array<string, mixed>       $extra
     *
     * @return array{status: int, body: array<mixed>}
     */
    private function checkout(User $as, array $groups, array $extra = []): array
    {
        return $this->request('POST', '/api/v1/orders/checkout', $as, ['groups' => $groups] + $extra + $this->placementTypes($this->em));
    }

    private function makeClient(string $tag, ?string $limit): Client
    {
        $c = (new Client())->setName('Guard ' . $tag . ' ' . $this->suffix)->setCode($tag . '-' . $this->suffix);
        if ($limit !== null) {
            $c->setPurchaseLimit($limit);
            $c->setAmountSpent('0.00');
        }
        $this->em->persist($c);

        return $c;
    }

    private function makeAddress(Client $client): Address
    {
        $a = (new Address())
            ->setClient($client)
            ->setStreet('Guard Street 1')
            ->setCity('Guardtown')
            ->setPostalCode('1000')
            ->setIsDelivery(true);
        $this->em->persist($a);

        return $a;
    }

    /** @param string[] $roles */
    private function makeUser(string $tag, array $roles, Client $client): User
    {
        $u = (new User())
            ->setEmail($tag . '-' . $this->suffix)
            ->setFirstName('Test')->setLastName(ucfirst($tag));
        $u->setPassword('not-used');
        $u->setRoles($roles);
        $u->setClient($client);
        $this->em->persist($u);

        return $u;
    }

    private function makeProduct(string $tag, float $price): Product
    {
        $p = (new Product())
            ->setName(ucfirst($tag) . ' ' . $this->suffix)
            ->setSlug($tag . '-' . $this->suffix)
            ->setPartNo($tag . '-' . $this->suffix)
            ->setPrice($price);
        $this->em->persist($p);

        return $p;
    }

    private function orderCountFor(User $user): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM `order` WHERE user_id = :id', ['id' => $user->getId()]);
    }

    private function spentOf(Client $client): float
    {
        return (float) $this->em->getConnection()->fetchOne('SELECT COALESCE(amount_spent, 0) FROM client WHERE id = :id', ['id' => $client->getId()]);
    }

    private function messengerCount(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM messenger_messages');
    }

    /** @return array{status: int, body: array<mixed>} */
    private function request(string $method, string $url, User $as, ?array $json = null): array
    {
        $server = [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($as),
            'HTTP_ACCEPT' => 'application/ld+json',
        ];
        $content = null;
        if ($json !== null) {
            $server['CONTENT_TYPE'] = 'application/ld+json';
            $content = json_encode($json, JSON_THROW_ON_ERROR);
        }
        $this->client->request($method, $url, [], [], $server, $content);
        $response = $this->client->getResponse();
        $body = json_decode($response->getContent() ?: 'null', true);

        return ['status' => $response->getStatusCode(), 'body' => is_array($body) ? $body : []];
    }
}
