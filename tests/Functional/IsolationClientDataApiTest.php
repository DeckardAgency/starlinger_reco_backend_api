<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ClientProductPrice;
use App\Entity\User;
use App\Entity\UserInvitation;

/**
 * Tenant isolation of the data that hangs directly on a company: addresses, users,
 * invitations, client-specific prices and the company record itself. A user of
 * company A can neither read, list, change nor delete company B's rows, and cannot
 * attach new rows to company B through a client IRI in the payload or the URL.
 */
final class IsolationClientDataApiTest extends IsolationTestCase
{
    private ClientProductPrice $priceA;
    private ClientProductPrice $priceB;
    private UserInvitation $invitationA;
    private UserInvitation $invitationB;

    protected static function prefix(): string
    {
        return 'iso-cli';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->priceA = $this->makeClientPrice($this->clientA, 71.0);
        $this->priceB = $this->makeClientPrice($this->clientB, 43.21);
        $this->invitationA = $this->makeInvitation($this->clientA, 'invited-a');
        $this->invitationB = $this->makeInvitation($this->clientB, 'invited-b');
        $this->em->flush();
    }

    // --- addresses ----------------------------------------------------------------

    public function testAddressCollectionsShowOnlyTheOwnCompany(): void
    {
        foreach ($this->companyAUsers() as $label => $user) {
            $list = $this->get('/api/v1/addresses', $user);
            self::assertSame(200, $list['status'], $label);
            self::assertContains($this->addressA->getId(), $this->ids($list), $label);
            self::assertNotContains($this->addressB->getId(), $this->ids($list), $label);

            $filtered = $this->get('/api/v1/addresses?client.id=' . $this->clientB->getId(), $user);
            self::assertSame(200, $filtered['status'], $label);
            self::assertSame([], $this->ids($filtered), $label);

            $street = $this->get('/api/v1/addresses?street=' . urlencode('B Street 2'), $user);
            self::assertSame([], $this->ids($street), $label);

            $nested = $this->get('/api/v1/clients/' . $this->clientB->getId() . '/addresses', $user);
            self::assertContains($nested['status'], [200, 403, 404], $label);
            self::assertNotContains($this->addressB->getId(), $this->ids($nested), $label);
            self::assertStringNotContainsString('B Street 2', $nested['raw'], $label);

            $ownNested = $this->get('/api/v1/clients/' . $this->clientA->getId() . '/addresses', $user);
            self::assertSame([$this->addressA->getId()], $this->ids($ownNested), $label . ' control');

            self::assertSame(404, $this->get($this->iri('addresses', $this->addressB), $user)['status'], $label);
            self::assertSame(200, $this->get($this->iri('addresses', $this->addressA), $user)['status'], $label . ' control');
        }
    }

    public function testAddressOfAnotherCompanyCannotBeChangedOrDeleted(): void
    {
        $url = $this->iri('addresses', $this->addressB);
        foreach (['user' => $this->userA, 'client admin' => $this->adminA] as $label => $user) {
            self::assertSame(404, $this->request('PATCH', $url, $user, ['city' => 'Hijacked'])['status'], $label);
            // No resource offers PUT.
            self::assertSame(405, $this->request('PUT', $url, $user, ['street' => 'Hijacked 1', 'city' => 'Hijacked'])['status'], $label);
            self::assertSame(404, $this->request('DELETE', $url, $user)['status'], $label);
        }
        self::assertSame('Testtown', $this->dbValue('SELECT city FROM address WHERE id = :id', ['id' => $this->addressB->getId()]));

        // Control: the own address can be edited.
        $own = $this->request('PATCH', $this->iri('addresses', $this->addressA), $this->userA, ['city' => 'Changed']);
        self::assertSame(200, $own['status'], json_encode($own['body']));
        self::assertSame('Changed', $this->dbValue('SELECT city FROM address WHERE id = :id', ['id' => $this->addressA->getId()]));
    }

    public function testAddressCannotBeAttachedToAnotherCompany(): void
    {
        $payload = [
            'street' => 'Planted 9 ' . $this->key,
            'city' => 'Testtown',
            'postalCode' => '2000',
            'isDelivery' => true,
            'client' => $this->iri('clients', $this->clientB),
        ];

        foreach (['user' => $this->userA, 'client admin' => $this->adminA] as $label => $user) {
            $create = $this->request('POST', '/api/v1/addresses', $user, $payload);
            self::assertContains($create['status'], [201, 400, 403], $label . ': ' . json_encode($create['body']));

            $nested = $this->request('POST', '/api/v1/clients/' . $this->clientB->getId() . '/addresses', $user, $payload);
            self::assertContains($nested['status'], [403, 404], $label . ': ' . json_encode($nested['body']));

            $move = $this->request('PATCH', $this->iri('addresses', $this->addressA), $user, [
                'client' => $this->iri('clients', $this->clientB),
            ]);
            self::assertContains($move['status'], [200, 400, 403], $label . ': ' . json_encode($move['body']));
        }

        self::assertSame(1, (int) $this->dbValue(
            'SELECT COUNT(*) FROM address WHERE client_id = :c',
            ['c' => $this->clientB->getId()]
        ), 'company B must still have exactly its own address');
        self::assertSame($this->clientA->getId(), (int) $this->dbValue(
            'SELECT client_id FROM address WHERE id = :id',
            ['id' => $this->addressA->getId()]
        ));
    }

    public function testCustomerLoginWithoutACompanyCannotWriteAnAddress(): void
    {
        $orphans = [
            'user without company' => $this->makeUser('orphan-user', ['ROLE_CLIENT'], null),
            'client admin without company' => $this->makeUser('orphan-cadmin', ['ROLE_CLIENT_ADMIN'], null),
        ];
        $this->em->flush();

        $payload = [
            'street' => 'Planted 7 ' . $this->key,
            'city' => 'Testtown',
            'postalCode' => '2000',
            'isDelivery' => true,
            'isBilling' => true,
            'client' => $this->iri('clients', $this->clientB),
        ];

        foreach ($orphans as $label => $user) {
            // Without a company no client IRI resolves (400); without one in the body the processor refuses (403).
            $named = $this->request('POST', '/api/v1/addresses', $user, $payload);
            self::assertSame(400, $named['status'], $label . ': ' . json_encode($named['body']));
            $unnamed = $this->request('POST', '/api/v1/addresses', $user, array_diff_key($payload, ['client' => true]));
            self::assertSame(403, $unnamed['status'], $label . ': ' . json_encode($unnamed['body']));
        }

        self::assertSame(0, (int) $this->dbValue(
            'SELECT COUNT(*) FROM address WHERE street = :s',
            ['s' => 'Planted 7 ' . $this->key]
        ), 'no address may be planted into another company');
    }

    // --- users --------------------------------------------------------------------

    public function testUserCollectionShowsOnlyTheOwnCompany(): void
    {
        foreach (['client admin' => $this->adminA] as $label => $user) {
            $list = $this->get('/api/v1/users?itemsPerPage=100', $user);
            self::assertSame(200, $list['status'], $label);
            self::assertContains($this->userA->getId(), $this->ids($list), $label);
            self::assertNotContains($this->userB->getId(), $this->ids($list), $label);
            self::assertNotContains($this->adminB->getId(), $this->ids($list), $label);
            self::assertNotContains($this->admin->getId(), $this->ids($list), $label . ': staff accounts are not listed');

            $filters = [
                'client.id=' . $this->clientB->getId(),
                'client.code=' . $this->clientB->getCode(),
                'email=' . urlencode($this->userB->getEmail()),
                'search=' . urlencode($this->userB->getEmail()),
                'roles=ROLE_ADMIN',
                'noClient=true',
            ];
            foreach ($filters as $filter) {
                $filtered = $this->get('/api/v1/users?itemsPerPage=100&' . $filter, $user);
                self::assertSame(200, $filtered['status'], "$filter as $label");
                self::assertSame(
                    [],
                    array_values(array_intersect($this->ids($filtered), [$this->userB->getId(), $this->adminB->getId(), $this->admin->getId()])),
                    "$filter as $label"
                );
                self::assertStringNotContainsString($this->userB->getEmail(), $filtered['raw'], "$filter as $label");
            }
        }

        // Control: the admin finds B's user through the same filter.
        $admin = $this->get('/api/v1/users?email=' . urlencode($this->userB->getEmail()), $this->admin);
        self::assertSame([$this->userB->getId()], $this->ids($admin));
    }

    /**
     * Only those who manage users list them: a customer reads its own record, not its
     * colleagues', neither through the user list nor through the company record.
     */
    public function testACustomerReadsNoColleagueRecords(): void
    {
        self::assertSame(403, $this->get('/api/v1/users', $this->userA)['status']);
        self::assertSame(403, $this->get($this->iri('users', $this->adminA), $this->userA)['status']);
        self::assertSame(200, $this->get($this->iri('users', $this->userA), $this->userA)['status'], 'the own record');

        $company = $this->get($this->iri('clients', $this->clientA), $this->userA);
        self::assertSame(200, $company['status']);
        self::assertArrayNotHasKey('users', $company['body']);
        self::assertStringNotContainsString($this->adminA->getEmail(), $company['raw']);

        // The client admin manages the company's users and sees them in both places.
        $managed = $this->get($this->iri('clients', $this->clientA), $this->adminA);
        self::assertSame(200, $managed['status']);
        self::assertContains($this->userA->getId(), array_map(static fn (array $u): int => (int) $u['id'], $managed['body']['users'] ?? []));
    }

    /**
     * Finance receives its company's order e-mails and nothing else: a token issued
     * to it (before a role change, say) reads nothing of the company.
     */
    public function testFinanceAccountReadsNothingOfItsCompany(): void
    {
        $urls = [
            '/api/v1/users',
            '/api/v1/orders',
            '/api/orders/export/excel',
            '/api/v1/addresses',
            '/api/v1/client_product_prices',
            '/api/v1/support_tickets',
            $this->iri('clients', $this->clientA),
            '/api/dashboard/performance-overview',
        ];
        foreach ($urls as $url) {
            self::assertSame(401, $this->get($url, $this->financeA)['status'], $url);
        }
    }

    public function testUserOfAnotherCompanyCannotBeReadChangedOrDeleted(): void
    {
        $url = $this->iri('users', $this->userB);

        foreach ($this->companyAUsers() as $label => $user) {
            self::assertContains($this->get($url, $user)['status'], [403, 404], $label);
            self::assertContains($this->request('PATCH', $url, $user, ['firstName' => 'Hijacked'])['status'], [403, 404], $label);
            self::assertSame(405, $this->request('PUT', $url, $user, ['firstName' => 'Hijacked'])['status'], $label);
            self::assertContains($this->request('DELETE', $url, $user)['status'], [403, 404], $label);
        }
        // The client admin, who may manage users, gets a plain "not found".
        self::assertSame(404, $this->get($url, $this->adminA)['status']);
        self::assertSame(404, $this->request('PATCH', $url, $this->adminA, ['isActive' => false])['status']);
        self::assertSame(404, $this->request('PATCH', $url, $this->adminA, ['plainPassword' => 'Taken-Over-1'])['status']);

        self::assertSame('Test', $this->dbValue('SELECT first_name FROM user WHERE id = :id', ['id' => $this->userB->getId()]));
        self::assertSame(1, (int) $this->dbValue('SELECT is_active FROM user WHERE id = :id', ['id' => $this->userB->getId()]));
        self::assertSame('not-used-in-tests', $this->dbValue('SELECT password FROM user WHERE id = :id', ['id' => $this->userB->getId()]));

        // Control: the client admin manages a colleague.
        $own = $this->request('PATCH', $this->iri('users', $this->userA), $this->adminA, ['firstName' => 'Renamed']);
        self::assertSame(200, $own['status'], json_encode($own['body']));
        self::assertSame(200, $this->get($this->iri('users', $this->userA), $this->adminA)['status']);
    }

    public function testClientAdminCannotCreateOrMoveUsersIntoAnotherCompany(): void
    {
        $email = 'planted-' . $this->key . '@example.test';
        $create = $this->request('POST', '/api/v1/users', $this->adminA, [
            'email' => $email,
            'plainPassword' => 'Planted-User-1',
            'firstName' => 'Planted',
            'lastName' => 'User',
            'roles' => ['ROLE_CLIENT'],
            'client' => $this->iri('clients', $this->clientB),
        ]);
        self::assertContains($create['status'], [201, 400, 403], json_encode($create['body']));
        $plantedClient = $this->dbValue('SELECT client_id FROM user WHERE email = :e', ['e' => $email]);
        self::assertContains($plantedClient, [false, $this->clientA->getId()], 'the new user must not land in company B');

        $move = $this->request('PATCH', $this->iri('users', $this->userA), $this->adminA, [
            'client' => $this->iri('clients', $this->clientB),
        ]);
        // Another company's IRI does not resolve for a customer: it answers like a missing id.
        self::assertSame(400, $move['status'], json_encode($move['body']));
        self::assertSame($this->clientA->getId(), (int) $this->dbValue('SELECT client_id FROM user WHERE id = :id', ['id' => $this->userA->getId()]));

        $escalate = $this->request('PATCH', $this->iri('users', $this->userA), $this->adminA, ['roles' => ['ROLE_ADMIN']]);
        self::assertSame(403, $escalate['status'], json_encode($escalate['body']));
        self::assertStringNotContainsString('ROLE_ADMIN', (string) $this->dbValue('SELECT roles FROM user WHERE id = :id', ['id' => $this->userA->getId()]));

        // Control: a user for the own company is created.
        $ownEmail = 'colleague-' . $this->key . '@example.test';
        $own = $this->request('POST', '/api/v1/users', $this->adminA, [
            'email' => $ownEmail,
            'plainPassword' => 'Colleague-User-1',
            'firstName' => 'New',
            'lastName' => 'Colleague',
            'roles' => ['ROLE_CLIENT'],
            'client' => $this->iri('clients', $this->clientA),
        ]);
        self::assertSame(201, $own['status'], json_encode($own['body']));
        self::assertSame($this->clientA->getId(), (int) $this->dbValue('SELECT client_id FROM user WHERE email = :e', ['e' => $ownEmail]));
    }

    public function testUserAndClientExportsAreNotAvailableToCustomers(): void
    {
        foreach ($this->companyAUsers() as $label => $user) {
            foreach (['/api/users/export/excel', '/api/clients/export/excel'] as $url) {
                $response = $this->get($url, $user);
                self::assertSame(403, $response['status'], "$url as $label");
                self::assertStringNotContainsString($this->userB->getEmail(), $response['raw']);
            }
        }
    }

    // --- invitations ----------------------------------------------------------------

    public function testInvitationOfAnotherCompanyCannotBeReadOrRevoked(): void
    {
        $url = $this->iri('user_invitations', $this->invitationB);

        self::assertSame(404, $this->get($url, $this->adminA)['status']);
        self::assertSame(404, $this->request('DELETE', $url, $this->adminA)['status']);
        foreach ([$this->userA] as $user) {
            self::assertContains($this->get($url, $user)['status'], [403, 404]);
            self::assertContains($this->request('DELETE', $url, $user)['status'], [403, 404]);
            self::assertSame(403, $this->get($this->iri('user_invitations', $this->invitationA), $user)['status']);
        }
        self::assertSame(1, (int) $this->dbValue('SELECT COUNT(*) FROM user_invitation WHERE id = :id', ['id' => $this->invitationB->getId()]));

        // Control: the own invitation is readable and revocable, and never shows its token.
        $own = $this->get($this->iri('user_invitations', $this->invitationA), $this->adminA);
        self::assertSame(200, $own['status']);
        self::assertArrayNotHasKey('token', $own['body']);
        self::assertSame(204, $this->request('DELETE', $this->iri('user_invitations', $this->invitationA), $this->adminA)['status']);
    }

    public function testInvitationCannotBeIssuedForAnotherCompany(): void
    {
        $email = 'planted-invite-' . $this->key . '@example.test';
        $response = $this->request('POST', '/api/v1/user_invitations', $this->adminA, [
            'email' => $email,
            'firstName' => 'Planted',
            'lastName' => 'Invite',
            'roles' => ['ROLE_CLIENT'],
            'client' => $this->iri('clients', $this->clientB),
        ]);

        self::assertContains($response['status'], [201, 400, 403], json_encode($response['body']));
        $client = $this->dbValue('SELECT client_id FROM user_invitation WHERE email = :e', ['e' => $email]);
        self::assertContains($client, [false, $this->clientA->getId()], 'the invitation must not belong to company B');
        self::assertSame(1, (int) $this->dbValue(
            'SELECT COUNT(*) FROM user_invitation WHERE client_id = :c',
            ['c' => $this->clientB->getId()]
        ));
    }

    // --- client-specific prices -------------------------------------------------------

    public function testClientPricesOfAnotherCompanyAreHidden(): void
    {
        foreach ($this->companyAUsers() as $label => $user) {
            $list = $this->get('/api/v1/client_product_prices', $user);
            self::assertSame(200, $list['status'], $label);
            self::assertSame([$this->priceA->getId()], $this->ids($list), $label);

            $filtered = $this->get('/api/v1/client_product_prices?client.code=' . $this->clientB->getCode(), $user);
            self::assertSame(200, $filtered['status'], $label);
            self::assertSame([], $this->ids($filtered), $label);

            self::assertSame(404, $this->get($this->iri('client_product_prices', $this->priceB), $user)['status'], $label);
            self::assertSame(200, $this->get($this->iri('client_product_prices', $this->priceA), $user)['status'], $label . ' control');

            foreach (['PATCH', 'PUT', 'DELETE'] as $method) {
                $write = $this->request($method, $this->iri('client_product_prices', $this->priceB), $user, $method === 'DELETE' ? null : ['price' => 1.0]);
                self::assertContains($write['status'], $method === 'PUT' ? [405] : [403, 404], "$method as $label");
            }
        }
        self::assertSame(43.21, (float) $this->dbValue('SELECT price FROM client_product_price WHERE id = :id', ['id' => $this->priceB->getId()]));
    }

    public function testClientProductRoutesRefuseAnotherCompany(): void
    {
        foreach ($this->companyAUsers() as $label => $user) {
            $foreign = $this->get('/api/v1/client/' . $this->clientB->getId() . '/products', $user);
            self::assertSame(403, $foreign['status'], $label);
            self::assertStringNotContainsString('43.21', $foreign['raw'], $label);

            $own = $this->get('/api/v1/client/' . $this->clientA->getId() . '/products', $user);
            self::assertSame(200, $own['status'], $label . ' control');
            self::assertStringContainsString($this->product->getPartNo(), $own['raw'], $label . ' control');
            self::assertStringNotContainsString('43.21', $own['raw'], $label);

            $current = $this->get('/api/v1/client/products', $user);
            self::assertSame(200, $current['status'], $label);
            self::assertStringNotContainsString('43.21', $current['raw'], $label);

            foreach ([$this->clientA, $this->clientB] as $target) {
                $set = $this->request(
                    'POST',
                    '/api/v1/client/' . $target->getId() . '/products/' . $this->product->getId() . '/price',
                    $user,
                    ['price' => 1.0],
                    'application/json'
                );
                self::assertSame(403, $set['status'], $label . ': client prices are set by staff only');
            }
        }

        self::assertSame(43.21, (float) $this->dbValue('SELECT price FROM client_product_price WHERE id = :id', ['id' => $this->priceB->getId()]));
        self::assertSame(71.0, (float) $this->dbValue('SELECT price FROM client_product_price WHERE id = :id', ['id' => $this->priceA->getId()]));
    }

    // --- the company record -------------------------------------------------------------

    public function testCompanyRecordOfAnotherCompanyIsOutOfReach(): void
    {
        foreach ($this->companyAUsers() as $label => $user) {
            // Another company answers exactly like an id that does not exist.
            self::assertSame(404, $this->get($this->iri('clients', $this->clientB), $user)['status'], $label);
            self::assertSame(404, $this->get('/api/v1/clients/999999999', $user)['status'], $label . ' unknown id');
            self::assertSame(200, $this->get($this->iri('clients', $this->clientA), $user)['status'], $label . ' control');

            $filters = [
                'code=' . $this->clientB->getCode(),
                'name=' . urlencode($this->clientB->getName()),
                'search=' . urlencode($this->clientB->getCode()),
                'isClientAgent=false',
            ];
            foreach ($filters as $filter) {
                $list = $this->get('/api/v1/clients?' . $filter, $user);
                self::assertSame(200, $list['status'], "$filter as $label");
                self::assertNotContains($this->clientB->getId(), $this->ids($list), "$filter as $label");
            }

            // Admin-only operations refuse before the lookup: own, foreign and unknown ids all answer 403.
            foreach ([$this->clientA, $this->clientB] as $target) {
                $url = $this->iri('clients', $target);
                self::assertSame(403, $this->request('PATCH', $url, $user, ['purchaseLimit' => '999999.00'])['status'], $label);
                self::assertSame(405, $this->request('PUT', $url, $user, ['name' => 'Hijacked', 'code' => $target->getCode()])['status'], $label);
                self::assertSame(403, $this->request('DELETE', $url, $user)['status'], $label);
            }
        }

        self::assertSame('Isolation B ' . $this->key, $this->dbValue('SELECT name FROM client WHERE id = :id', ['id' => $this->clientB->getId()]));
        self::assertNull($this->dbValue('SELECT purchase_limit FROM client WHERE id = :id', ['id' => $this->clientA->getId()]));
    }

    public function testManagedClientsListIsForAgentsOnly(): void
    {
        foreach ($this->companyAUsers() as $label => $user) {
            self::assertSame(403, $this->get('/api/v1/agent/managed-clients', $user)['status'], $label);
        }
    }

    /** @return array<string, User> */
    private function companyAUsers(): array
    {
        return ['user' => $this->userA, 'client admin' => $this->adminA];
    }
}
