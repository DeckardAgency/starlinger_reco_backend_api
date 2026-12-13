<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Address;
use App\Entity\Client;
use App\Entity\Order;
use App\Entity\User;

/**
 * Scope of a client agent: the agent company G manages company M and nothing else.
 * The agent reads M's delivery addresses, prices products for M and checks out for
 * M. Company B (base fixture, not managed) stays out of reach on every one of those
 * paths, and a user who only carries the agent role without an agent company gains
 * nothing. Orders, users and prices of M itself remain M's own.
 */
final class IsolationAgentScopeApiTest extends IsolationTestCase
{
    private Client $agentCompany;
    private Client $managed;
    private User $agent;
    private User $roleOnly;
    private User $userM;
    private Address $addressG;
    private Address $addressM;
    private Order $orderOfM;
    private Order $orderOfB;
    private Order $orderForM;

    protected static function prefix(): string
    {
        return 'iso-agt';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->agentCompany = $this->makeClient('G');
        $this->agentCompany->setIsClientAgent(true);
        $this->managed = $this->makeClient('M');
        $this->agentCompany->addManagedClient($this->managed);

        // A real agent is also a webshop user (ROLE_CLIENT).
        $this->agent = $this->makeUser('agent', ['ROLE_USER_CLIENT_AGENT', 'ROLE_CLIENT'], $this->agentCompany);
        // Carries the role, but company A is not an agent company and manages nobody.
        $this->roleOnly = $this->makeUser('role-only', ['ROLE_USER_CLIENT_AGENT', 'ROLE_CLIENT'], $this->clientA);
        $this->userM = $this->makeUser('user-m', ['ROLE_CLIENT'], $this->managed);

        $this->addressG = $this->makeAddress($this->agentCompany, 'G Street 3');
        $this->addressM = $this->makeAddress($this->managed, 'M Street 4');

        $this->orderOfM = $this->makeOrder($this->userM);
        $this->orderOfB = $this->makeOrder($this->userB);
        $this->orderForM = $this->makeOrder($this->agent, false, $this->managed);
        $this->makeClientPrice($this->managed, 55.55);
        $this->makeClientPrice($this->clientB, 43.21);

        $this->em->flush();
    }

    public function testManagedClientsListNamesExactlyTheManagedCompanies(): void
    {
        $response = $this->get('/api/v1/agent/managed-clients', $this->agent);

        self::assertSame(200, $response['status']);
        self::assertSame([$this->managed->getId()], $this->ids($response));
        self::assertSame(1, $response['body']['totalItems'] ?? null);

        self::assertSame(403, $this->get('/api/v1/agent/managed-clients', $this->roleOnly)['status']);
        self::assertSame(403, $this->get('/api/v1/agent/managed-clients', $this->userM)['status']);
    }

    public function testAgentReadsAddressesOfOwnAndManagedCompaniesOnly(): void
    {
        $list = $this->get('/api/v1/addresses', $this->agent);
        self::assertSame(200, $list['status']);
        $ids = $this->ids($list);
        sort($ids);
        $expected = [$this->addressG->getId(), $this->addressM->getId()];
        sort($expected);
        self::assertSame($expected, $ids);

        self::assertSame(200, $this->get($this->iri('addresses', $this->addressM), $this->agent)['status']);
        self::assertSame(404, $this->get($this->iri('addresses', $this->addressB), $this->agent)['status']);
        self::assertSame(404, $this->get($this->iri('addresses', $this->addressA), $this->agent)['status']);

        self::assertSame([], $this->ids($this->get('/api/v1/addresses?client.id=' . $this->clientB->getId(), $this->agent)));
        self::assertSame(
            [$this->addressM->getId()],
            $this->ids($this->get('/api/v1/addresses?client.id=' . $this->managed->getId(), $this->agent))
        );

        $nestedB = $this->get('/api/v1/clients/' . $this->clientB->getId() . '/addresses', $this->agent);
        self::assertNotContains($this->addressB->getId(), $this->ids($nestedB));
        $nestedM = $this->get('/api/v1/clients/' . $this->managed->getId() . '/addresses', $this->agent);
        self::assertSame([$this->addressM->getId()], $this->ids($nestedM));
    }

    public function testAgentCannotWriteAddressesOfTheManagedCompany(): void
    {
        $url = $this->iri('addresses', $this->addressM);

        self::assertSame(404, $this->request('PATCH', $url, $this->agent, ['city' => 'Hijacked'])['status']);
        self::assertSame(404, $this->request('DELETE', $url, $this->agent)['status']);
        $create = $this->request('POST', '/api/v1/addresses', $this->agent, [
            'street' => 'Planted 9 ' . $this->key,
            'city' => 'Testtown',
            'client' => $this->iri('clients', $this->managed),
        ]);
        self::assertContains($create['status'], [201, 400, 403], json_encode($create['body']));

        self::assertSame('Testtown', $this->dbValue('SELECT city FROM address WHERE id = :id', ['id' => $this->addressM->getId()]));
        self::assertSame(1, (int) $this->dbValue('SELECT COUNT(*) FROM address WHERE client_id = :c', ['c' => $this->managed->getId()]));
    }

    public function testAgentCannotActForASwitchedOffCompany(): void
    {
        self::assertSame([$this->managed->getId()], $this->ids($this->get('/api/v1/agent/managed-clients', $this->agent)), 'control');

        $this->em->getConnection()->executeStatement(
            'UPDATE client SET is_active = 0 WHERE id = :id',
            ['id' => $this->managed->getId()]
        );

        self::assertSame([], $this->ids($this->get('/api/v1/agent/managed-clients', $this->agent)), 'no longer offered');
        $priced = $this->get($this->iri('products', $this->product) . '?forClient=' . $this->managed->getId(), $this->agent);
        self::assertSame(403, $priced['status'], json_encode($priced['body']));
        $checkout = $this->checkout($this->agent, $this->managed, $this->addressM);
        self::assertSame(403, $checkout['status'], json_encode($checkout['body']));
        self::assertSame(1, $this->ordersPlacedBy($this->agent), 'only the fixture order exists');
    }

    public function testRoleWithoutAnAgentCompanySeesOnlyItsOwnCompany(): void
    {
        $list = $this->get('/api/v1/addresses', $this->roleOnly);
        self::assertSame([$this->addressA->getId()], $this->ids($list));
        self::assertSame(404, $this->get($this->iri('addresses', $this->addressM), $this->roleOnly)['status']);

        $priced = $this->get($this->iri('products', $this->product) . '?forClient=' . $this->managed->getId(), $this->roleOnly);
        self::assertSame(403, $priced['status']);

        // Without an agent company the managed company's IRI does not resolve (400, like a missing id).
        $checkout = $this->checkout($this->roleOnly, $this->managed, $this->addressM);
        self::assertSame(400, $checkout['status'], json_encode($checkout['body']));
        self::assertSame(0, $this->ordersPlacedBy($this->roleOnly));
    }

    public function testAgentSeesOnlyOrdersPlacedByItsOwnCompany(): void
    {
        $list = $this->get('/api/v1/orders?itemsPerPage=100', $this->agent);
        self::assertSame(200, $list['status']);
        self::assertSame([$this->orderForM->getId()], $this->ids($list));

        self::assertSame(200, $this->get($this->iri('orders', $this->orderForM), $this->agent)['status']);
        self::assertSame(404, $this->get($this->iri('orders', $this->orderOfB), $this->agent)['status']);
        self::assertSame(404, $this->get($this->iri('orders', $this->orderOfM), $this->agent)['status']);

        foreach (['user.client.code=' . $this->clientB->getCode(), 'user.client.code=' . $this->managed->getCode()] as $filter) {
            self::assertSame([], $this->ids($this->get('/api/v1/orders?' . $filter, $this->agent)), $filter);
        }

        self::assertSame(404, $this->request('PATCH', $this->iri('orders', $this->orderOfM), $this->agent, ['notes' => 'x'])['status']);
        self::assertSame(404, $this->request('PATCH', $this->iri('orders', $this->orderOfB), $this->agent, ['notes' => 'x'])['status']);
    }

    public function testTheCustomerSeesWhatItsAgentOrderedForIt(): void
    {
        $list = $this->ids($this->get('/api/v1/orders?itemsPerPage=100', $this->userM));
        self::assertContains($this->orderForM->getId(), $list);
        self::assertContains($this->orderOfM->getId(), $list);
        self::assertSame(200, $this->get($this->iri('orders', $this->orderForM), $this->userM)['status']);

        // The company an order belongs to is a filter of its own.
        self::assertSame(
            [$this->orderForM->getId()],
            $this->ids($this->get('/api/v1/orders?client.code=' . urlencode((string) $this->managed->getCode()), $this->agent))
        );
        // Also by id, for a company without an abas customer number.
        self::assertSame(
            [$this->orderForM->getId()],
            $this->ids($this->get('/api/v1/orders?client.id=' . $this->managed->getId(), $this->agent))
        );
    }

    public function testAgentDoesNotSeeUsersOrPricesOfOtherCompanies(): void
    {
        // The user list is for those who manage users.
        self::assertSame(403, $this->get('/api/v1/users?itemsPerPage=100', $this->agent)['status']);
        foreach (['client.id=' . $this->managed->getId(), 'client.id=' . $this->clientB->getId()] as $filter) {
            self::assertSame(403, $this->get('/api/v1/users?' . $filter, $this->agent)['status'], $filter);
        }
        self::assertContains($this->get($this->iri('users', $this->userM), $this->agent)['status'], [403, 404]);
        self::assertContains($this->get($this->iri('users', $this->userB), $this->agent)['status'], [403, 404]);

        $prices = $this->get('/api/v1/client_product_prices', $this->agent);
        self::assertSame(200, $prices['status']);
        self::assertSame([], $this->ids($prices));
        self::assertSame(403, $this->get('/api/v1/client/' . $this->clientB->getId() . '/products', $this->agent)['status']);

        self::assertSame(404, $this->get($this->iri('clients', $this->clientB), $this->agent)['status'], 'answers like a missing id');
        $clients = $this->get('/api/v1/clients', $this->agent);
        self::assertNotContains($this->clientB->getId(), $this->ids($clients));
        self::assertNotContains($this->clientA->getId(), $this->ids($clients));
    }

    public function testAgentPricesProductsForManagedCompaniesOnly(): void
    {
        $url = $this->iri('products', $this->product);

        self::assertSame(200, $this->get($url . '?forClient=' . $this->managed->getId(), $this->agent)['status']);
        foreach ([$this->clientB, $this->clientA] as $foreign) {
            $response = $this->get($url . '?forClient=' . $foreign->getId(), $this->agent);
            self::assertSame(403, $response['status']);
            self::assertStringNotContainsString('43.21', $response['raw']);

            $collection = $this->get('/api/v1/products?partNo=' . $this->product->getPartNo() . '&forClient=' . $foreign->getId(), $this->agent);
            self::assertSame(403, $collection['status']);
        }
    }

    public function testAgentChecksOutForManagedCompaniesOnly(): void
    {
        // Not managed: refused like a missing id, without the company's name, nothing created.
        $foreign = $this->checkout($this->agent, $this->clientB, $this->addressB);
        self::assertSame(400, $foreign['status'], json_encode($foreign['body']));
        self::assertStringContainsString('unknown resource', $foreign['body']['detail'] ?? '');
        self::assertStringNotContainsString($this->clientB->getName(), $foreign['raw']);

        // Managed company, but another company's delivery address.
        $wrongAddress = $this->checkout($this->agent, $this->managed, $this->addressB);
        self::assertSame(400, $wrongAddress['status'], json_encode($wrongAddress['body']));

        // The plain order endpoint refuses the same delegation, again like a missing id.
        $direct = $this->request('POST', '/api/v1/orders', $this->agent, [
            'isDraft' => true,
            'onBehalfOfClient' => $this->iri('clients', $this->clientB),
            'items' => [['product' => $this->iri('products', $this->product), 'quantity' => 1]],
        ]);
        self::assertSame(400, $direct['status'], json_encode($direct['body']));
        self::assertStringNotContainsString($this->clientB->getName(), $direct['raw']);

        self::assertSame(1, $this->ordersPlacedBy($this->agent), 'only the fixture order exists');
        self::assertSame(0, (int) $this->dbValue(
            'SELECT COUNT(*) FROM `order` WHERE on_behalf_of_client_id = :c',
            ['c' => $this->clientB->getId()]
        ));

        // Control: the managed company with its own address works.
        $ok = $this->checkout($this->agent, $this->managed, $this->addressM);
        self::assertSame(201, $ok['status'], json_encode($ok['body']));
        self::assertSame(2, (int) $this->dbValue(
            'SELECT COUNT(*) FROM `order` WHERE on_behalf_of_client_id = :c AND user_id = :u',
            ['c' => $this->managed->getId(), 'u' => $this->agent->getId()]
        ));
    }

    public function testAccessEndsWhenTheCompanyIsNoLongerManaged(): void
    {
        self::assertSame(200, $this->get($this->iri('addresses', $this->addressM), $this->agent)['status']);

        $this->em->getConnection()->executeStatement(
            'DELETE FROM client_agent_managed_clients WHERE agent_client_id = :g AND managed_client_id = :m',
            ['g' => $this->agentCompany->getId(), 'm' => $this->managed->getId()]
        );

        self::assertSame(404, $this->get($this->iri('addresses', $this->addressM), $this->agent)['status']);
        self::assertSame([], $this->ids($this->get('/api/v1/agent/managed-clients', $this->agent)));
        self::assertSame(403, $this->get($this->iri('products', $this->product) . '?forClient=' . $this->managed->getId(), $this->agent)['status']);
        self::assertSame(400, $this->checkout($this->agent, $this->managed, $this->addressM)['status'], 'answers like a missing id');
        self::assertSame(1, $this->ordersPlacedBy($this->agent));

        // Nor does it keep reading the orders it placed for that customer; the customer does.
        self::assertSame(404, $this->get($this->iri('orders', $this->orderForM), $this->agent)['status']);
        self::assertSame([], $this->ids($this->get('/api/v1/orders', $this->agent)));
        self::assertSame(200, $this->get($this->iri('orders', $this->orderForM), $this->userM)['status']);
    }

    // --- helpers ------------------------------------------------------------------

    /** @return array{status:int, body:array<mixed>, raw:string} */
    private function checkout(User $as, Client $onBehalfOf, Address $shipping): array
    {
        return $this->request('POST', '/api/v1/orders/checkout', $as, $this->placementTypes($this->em) + [
            'isDraft' => false,
            'groups' => [[
                'onBehalfOfClient' => $this->iri('clients', $onBehalfOf),
                'shippingAddressId' => $shipping->getId(),
                'billingAddressId' => null,
                'items' => [['product' => $this->iri('products', $this->product), 'quantity' => 1]],
            ]],
        ], 'application/json');
    }

    private function ordersPlacedBy(User $user): int
    {
        return (int) $this->dbValue('SELECT COUNT(*) FROM `order` WHERE user_id = :u', ['u' => $user->getId()]);
    }
}
