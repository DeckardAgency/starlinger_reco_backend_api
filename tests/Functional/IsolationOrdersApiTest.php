<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Order;
use App\Entity\OrderInfoRequest;
use App\Entity\OrderLog;
use App\Entity\TrackingEvent;
use App\Entity\User;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Tenant isolation of the order family: orders, order items, order logs, info
 * requests and their messages, tracking events, drafts, the PDF and the Excel
 * export. A user of company A reaches none of company B's records, whether by
 * collection, by id, through a filter or through an IRI in a payload. Each check
 * has a positive control on A's own record.
 */
final class IsolationOrdersApiTest extends IsolationTestCase
{
    private Order $orderA;
    private Order $draftA;
    private Order $orderB;
    private Order $draftB;
    private OrderLog $logA;
    private OrderLog $logB;
    private OrderInfoRequest $infoA;
    private TrackingEvent $eventA;
    private TrackingEvent $eventB;

    protected static function prefix(): string
    {
        return 'iso-ord';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->orderA = $this->makeOrder($this->userA);
        $this->draftA = $this->makeOrder($this->userA, true);
        $this->orderB = $this->makeOrder($this->userB);
        $this->draftB = $this->makeOrder($this->userB, true);
        $this->logA = $this->makeLog($this->orderA, $this->userA);
        $this->logB = $this->makeLog($this->orderB, $this->userB);
        $this->infoA = $this->makeInfoRequest($this->orderA);
        $this->eventA = $this->makeTrackingEvent($this->orderA);
        $this->eventB = $this->makeTrackingEvent($this->orderB);
        $this->em->flush();
    }

    // --- orders -----------------------------------------------------------------

    public function testOrderCollectionShowsOnlyTheOwnCompany(): void
    {
        foreach ($this->companyAUsers() as $label => $user) {
            $response = $this->get('/api/v1/orders?itemsPerPage=100', $user);

            self::assertSame(200, $response['status'], $label);
            $ids = $this->ids($response);
            self::assertContains($this->orderA->getId(), $ids, $label);
            self::assertNotContains($this->orderB->getId(), $ids, $label);
            self::assertNotContains($this->draftB->getId(), $ids, $label);
        }

        // Control: the admin does see B's order.
        $admin = $this->get('/api/v1/orders?user.email=' . urlencode($this->userB->getEmail()), $this->admin);
        self::assertContains($this->orderB->getId(), $this->ids($admin));
    }

    /**
     * An order keeps the company it was placed for. Moving its user to another company
     * moves none of the orders: the old company keeps them, the new one (the moved user
     * included) does not get them, and a new contact cannot move the order either.
     */
    public function testAMovedUserTakesNoOrdersAlong(): void
    {
        $moved = $this->request('PATCH', $this->iri('users', $this->userA), $this->admin, ['client' => $this->iri('clients', $this->clientB)]);
        self::assertSame(200, $moved['status'], json_encode($moved['body']));
        self::assertSame($this->clientB->getId(), (int) $this->dbValue('SELECT client_id FROM user WHERE id = :id', ['id' => $this->userA->getId()]));

        $order = $this->iri('orders', $this->orderA);
        $number = (string) $this->orderA->getOrderNumber();
        self::assertSame(200, $this->get($order, $this->adminA)['status'], 'company A keeps its order');
        self::assertContains($this->orderA->getId(), $this->ids($this->get('/api/v1/orders?itemsPerPage=100', $this->adminA)));
        self::assertStringContainsString($number, $this->spreadsheetText($this->get('/api/orders/export/excel', $this->adminA)['raw']));

        foreach (['company B' => $this->adminB, 'the moved user' => $this->userA] as $label => $user) {
            self::assertSame(404, $this->get($order, $user)['status'], $label);
            self::assertNotContains($this->orderA->getId(), $this->ids($this->get('/api/v1/orders?itemsPerPage=100', $user)), $label);
            self::assertStringNotContainsString($number, $this->spreadsheetText($this->get('/api/orders/export/excel', $user)['raw']), $label);
        }

        // An administrator may correct the contact, but only within the order's company.
        $foreign = $this->request('PATCH', $order, $this->admin, ['user' => $this->iri('users', $this->userB)]);
        self::assertSame(400, $foreign['status'], json_encode($foreign['body']));
        self::assertSame($this->clientA->getId(), (int) $this->dbValue('SELECT client_id FROM `order` WHERE id = :id', ['id' => $this->orderA->getId()]));
        $own = $this->request('PATCH', $order, $this->admin, ['user' => $this->iri('users', $this->adminA)]);
        self::assertSame(200, $own['status'], json_encode($own['body']));
        self::assertSame($this->clientA->getId(), (int) $this->dbValue('SELECT client_id FROM `order` WHERE id = :id', ['id' => $this->orderA->getId()]));
    }

    /**
     * Drafts are personal: a colleague, the client admin included, neither sees nor
     * changes, submits or deletes another user's draft. Starlinger admins do.
     */
    public function testDraftsArePersonal(): void
    {
        $draft = $this->iri('orders', $this->draftA);
        $line = (int) $this->dbValue('SELECT id FROM order_item WHERE order_ref_id = :o', ['o' => $this->draftA->getId()]);

        $colleague = $this->adminA; // the client admin of the same company
        self::assertNotContains($this->draftA->getId(), $this->ids($this->get('/api/v1/orders?isDraft=true', $colleague)));
        self::assertSame(404, $this->get($draft, $colleague)['status']);
        self::assertSame(404, $this->get('/api/v1/order_items/' . $line, $colleague)['status']);
        self::assertSame(404, $this->request('PATCH', $draft, $colleague, ['notes' => 'Mine now'])['status']);
        self::assertSame(404, $this->request('PATCH', $draft, $colleague, ['isDraft' => false])['status']);
        self::assertSame(404, $this->request('DELETE', $draft, $colleague)['status']);
        self::assertSame(404, $this->request('POST', $draft . '/submit', $colleague, [])['status']);
        self::assertStringNotContainsString(
            (string) $this->draftA->getOrderNumber(),
            $this->spreadsheetText($this->get('/api/orders/export/excel?isDraft=true', $colleague)['raw'])
        );
        self::assertSame('draft', $this->dbValue('SELECT status FROM `order` WHERE id = :id', ['id' => $this->draftA->getId()]));
        self::assertNull($this->dbValue('SELECT notes FROM `order` WHERE id = :id', ['id' => $this->draftA->getId()]));

        // Its creator does.
        self::assertContains($this->draftA->getId(), $this->ids($this->get('/api/v1/orders?isDraft=true', $this->userA)));
        self::assertSame(200, $this->request('PATCH', $draft, $this->userA, ['notes' => 'Still mine'])['status']);
        // So does a Starlinger admin.
        self::assertSame(200, $this->request('PATCH', $draft, $this->admin, ['notes' => 'Checked by Starlinger'])['status']);
        self::assertSame(204, $this->request('DELETE', $draft, $this->admin)['status']);
    }

    public function testACompanyWithOrdersCannotBeDeleted(): void
    {
        $response = $this->request('DELETE', $this->iri('clients', $this->clientA), $this->admin);

        self::assertSame(409, $response['status'], json_encode($response['body']));
        self::assertStringContainsString('Switch it off instead', (string) ($response['body']['detail'] ?? ''));
        self::assertSame(1, (int) $this->dbValue('SELECT COUNT(*) FROM client WHERE id = :id', ['id' => $this->clientA->getId()]));
    }

    public function testOrderFiltersCannotReachAnotherCompany(): void
    {
        $filters = [
            'user.email' => [$this->userB->getEmail(), $this->userA->getEmail()],
            'user.client.code' => [$this->clientB->getCode(), $this->clientA->getCode()],
            'client.code' => [$this->clientB->getCode(), $this->clientA->getCode()],
            'client.id' => [(string) $this->clientB->getId(), (string) $this->clientA->getId()],
            'orderNumber' => [$this->orderB->getOrderNumber(), $this->orderA->getOrderNumber()],
        ];

        foreach ($filters as $filter => [$foreign, $own]) {
            foreach ($this->companyAUsers() as $label => $user) {
                $response = $this->get('/api/v1/orders?' . $filter . '=' . urlencode($foreign), $user);
                self::assertSame(200, $response['status'], "$filter as $label");
                self::assertSame([], $this->ids($response), "$filter as $label must not return B's orders");
                self::assertSame(0, $response['body']['totalItems'] ?? null, "$filter as $label");
            }

            $control = $this->get('/api/v1/orders?' . $filter . '=' . urlencode($own), $this->userA);
            self::assertContains($this->orderA->getId(), $this->ids($control), "$filter control");
        }
    }

    public function testArchivedFilterSeparatesArchivedOrdersWithinTheOwnCompany(): void
    {
        $archivedA = $this->makeOrder($this->userA)->setIsArchived(true);
        $archivedB = $this->makeOrder($this->userB)->setIsArchived(true);
        $this->em->flush();

        foreach ($this->companyAUsers() as $label => $user) {
            $archived = $this->ids($this->get('/api/v1/orders?isArchived=true&itemsPerPage=100', $user));
            self::assertContains($archivedA->getId(), $archived, $label);
            self::assertNotContains($this->orderA->getId(), $archived, $label);
            self::assertNotContains($archivedB->getId(), $archived, $label);

            $current = $this->ids($this->get('/api/v1/orders?isArchived=false&isDraft=false&itemsPerPage=100', $user));
            self::assertContains($this->orderA->getId(), $current, $label);
            self::assertNotContains($archivedA->getId(), $current, $label);
            self::assertNotContains($this->draftA->getId(), $current, $label);
            self::assertNotContains($this->orderB->getId(), $current, $label);
        }
    }

    public function testSearchFindsOrdersByNumberReferenceAndCompanyNameWithinTheOwnCompany(): void
    {
        $this->orderA->setCustomerReference('PO-A-' . $this->key);
        $this->orderB->setCustomerReference('PO-B-' . $this->key);
        $this->em->flush();

        $terms = [
            'order number' => [$this->orderA->getOrderNumber(), $this->orderB->getOrderNumber()],
            'customer reference' => ['PO-A-' . $this->key, 'PO-B-' . $this->key],
            'company name' => ['Isolation A ' . $this->key, 'Isolation B ' . $this->key],
        ];

        foreach ($terms as $what => [$own, $foreign]) {
            foreach ($this->companyAUsers() as $label => $user) {
                $found = $this->ids($this->get('/api/v1/orders?isDraft=false&search=' . urlencode($own), $user));
                self::assertSame([$this->orderA->getId()], $found, "$what as $label");

                $hidden = $this->get('/api/v1/orders?search=' . urlencode($foreign), $user);
                self::assertSame(0, $hidden['body']['totalItems'] ?? null, "$what as $label must not reach B's orders");
            }

            // Control: the admin finds B's order with the same term.
            $admin = $this->ids($this->get('/api/v1/orders?isDraft=false&search=' . urlencode($foreign), $this->admin));
            self::assertSame([$this->orderB->getId()], $admin, $what);
        }

        // A term shared by both companies stays inside the caller's company.
        $shared = $this->ids($this->get('/api/v1/orders?isDraft=false&search=' . urlencode($this->key), $this->userA));
        self::assertSame([$this->orderA->getId()], $shared);
    }

    public function testOrderItemOfAnotherCompanyIsNotFound(): void
    {
        foreach ($this->companyAUsers() as $label => $user) {
            self::assertSame(404, $this->get($this->iri('orders', $this->orderB), $user)['status'], $label);
            self::assertSame(404, $this->get($this->iri('orders', $this->draftB), $user)['status'], $label);
            self::assertSame(200, $this->get($this->iri('orders', $this->orderA), $user)['status'], $label . ' control');
        }
    }

    public function testOrderOfAnotherCompanyCannotBeModifiedOrDeleted(): void
    {
        foreach (['user' => $this->userA, 'client admin' => $this->adminA] as $label => $user) {
            foreach ([$this->orderB, $this->draftB] as $order) {
                $url = $this->iri('orders', $order);
                self::assertSame(404, $this->request('PATCH', $url, $user, ['notes' => 'hijacked'])['status'], $label);
                self::assertSame(405, $this->request('PUT', $url, $user, ['notes' => 'hijacked'])['status'], $label);
                self::assertSame(404, $this->request('DELETE', $url, $user)['status'], $label);
            }
        }

        self::assertSame(2, (int) $this->dbValue('SELECT COUNT(*) FROM `order` WHERE user_id = :u', ['u' => $this->userB->getId()]));
        self::assertNull($this->dbValue('SELECT notes FROM `order` WHERE id = :id', ['id' => $this->draftB->getId()]));

        // Control: the same edit works on the own draft.
        $own = $this->request('PATCH', $this->iri('orders', $this->draftA), $this->userA, ['notes' => 'mine']);
        self::assertSame(200, $own['status'], json_encode($own['body']));
        self::assertSame('mine', $this->dbValue('SELECT notes FROM `order` WHERE id = :id', ['id' => $this->draftA->getId()]));
    }

    public function testDraftEndpointsRefuseAnotherCompanysDraft(): void
    {
        foreach (['user' => $this->userA, 'client admin' => $this->adminA] as $label => $user) {
            foreach (['save-draft', 'submit'] as $action) {
                $response = $this->request('POST', $this->iri('orders', $this->draftB) . '/' . $action, $user, []);
                self::assertSame(404, $response['status'], "$action as $label: " . json_encode($response['body']));
                // Exactly like an id that does not exist.
                $missing = $this->request('POST', '/api/v1/orders/2147483000/' . $action, $user, []);
                self::assertSame(404, $missing['status'], "$action of a missing order as $label");
            }
        }
        self::assertSame('draft', $this->dbValue('SELECT status FROM `order` WHERE id = :id', ['id' => $this->draftB->getId()]));
        self::assertSame(1, (int) $this->dbValue('SELECT is_draft FROM `order` WHERE id = :id', ['id' => $this->draftB->getId()]));

        // Control: the owner saves the own draft.
        $own = $this->request('POST', $this->iri('orders', $this->draftA) . '/save-draft', $this->userA, []);
        self::assertContains($own['status'], [200, 201], json_encode($own['body']));
    }

    public function testDraftListIsPersonal(): void
    {
        $mine = $this->get('/api/v1/drafts', $this->userA);
        self::assertSame(200, $mine['status']);
        self::assertSame([$this->draftA->getId()], $this->ids($mine));

        foreach ([$this->adminA] as $user) {
            $other = $this->get('/api/v1/drafts', $user);
            self::assertSame(200, $other['status']);
            self::assertNotContains($this->draftB->getId(), $this->ids($other));
        }
    }

    // --- payload references -------------------------------------------------------

    public function testOrderCannotBeCreatedForAUserOfAnotherCompany(): void
    {
        $response = $this->request('POST', '/api/v1/orders', $this->userA, [
            'isDraft' => true,
            'user' => $this->iri('users', $this->userB),
            'items' => [['product' => $this->iri('products', $this->product), 'quantity' => 1]],
        ]);

        // Either refused outright or bound to the caller; never attributed to B's user.
        self::assertContains($response['status'], [201, 400, 403, 404, 422], json_encode($response['body']));
        self::assertSame(2, (int) $this->dbValue('SELECT COUNT(*) FROM `order` WHERE user_id = :u', ['u' => $this->userB->getId()]));
        if ($response['status'] === 201) {
            self::assertSame(
                $this->userA->getId(),
                (int) $this->dbValue('SELECT user_id FROM `order` WHERE id = :id', ['id' => $response['body']['id']])
            );
        }
    }

    public function testOwnDraftCannotBeReassignedToAUserOfAnotherCompany(): void
    {
        $response = $this->request('PATCH', $this->iri('orders', $this->draftA), $this->userA, [
            'user' => $this->iri('users', $this->userB),
        ]);

        self::assertContains($response['status'], [400, 403, 404, 422], json_encode($response['body']));
        self::assertSame(
            $this->userA->getId(),
            (int) $this->dbValue('SELECT user_id FROM `order` WHERE id = :id', ['id' => $this->draftA->getId()])
        );
    }

    public function testShippingAddressOfAnotherCompanyIsNotUsed(): void
    {
        $payload = [
            'isDraft' => true,
            'items' => [['product' => $this->iri('products', $this->product), 'quantity' => 1]],
        ];

        $foreign = $this->request('POST', '/api/v1/orders', $this->userA, $payload + ['shippingAddressId' => $this->addressB->getId()]);
        self::assertContains($foreign['status'], [201, 400, 403, 422], json_encode($foreign['body']));
        if ($foreign['status'] === 201) {
            self::assertNull($foreign['body']['shippingAddressId'] ?? null, "B's address must be dropped");
            self::assertStringNotContainsString('B Street 2', (string) ($foreign['body']['shippingAddress'] ?? ''));
        }
        self::assertSame(0, (int) $this->dbValue(
            'SELECT COUNT(*) FROM `order` WHERE user_id = :u AND shipping_address_id = :a',
            ['u' => $this->userA->getId(), 'a' => $this->addressB->getId()]
        ));

        // Control: the own address is accepted and copied onto the order.
        $own = $this->request('POST', '/api/v1/orders', $this->userA, $payload + ['shippingAddressId' => $this->addressA->getId()]);
        self::assertSame(201, $own['status'], json_encode($own['body']));
        self::assertSame($this->addressA->getId(), $own['body']['shippingAddressId'] ?? null);
        self::assertStringContainsString('A Street 1', (string) ($own['body']['shippingAddress'] ?? ''));
    }

    public function testOrderCannotBePlacedOnBehalfOfAnotherCompany(): void
    {
        foreach (['user' => $this->userA, 'client admin' => $this->adminA] as $label => $user) {
            $response = $this->request('POST', '/api/v1/orders', $user, [
                'isDraft' => true,
                'onBehalfOfClient' => $this->iri('clients', $this->clientB),
                'items' => [[
                    'product' => $this->iri('products', $this->product),
                    'quantity' => 1,
                    'onBehalfOfClient' => $this->iri('clients', $this->clientB),
                ]],
            ]);
            self::assertContains($response['status'], [201, 400, 403], $label . ': ' . json_encode($response['body']));
        }

        self::assertSame(0, (int) $this->dbValue(
            'SELECT COUNT(*) FROM `order` WHERE on_behalf_of_client_id = :c',
            ['c' => $this->clientB->getId()]
        ));
        self::assertSame(0, (int) $this->dbValue(
            'SELECT COUNT(*) FROM order_item WHERE on_behalf_of_client_id = :c',
            ['c' => $this->clientB->getId()]
        ));
    }

    // --- order items --------------------------------------------------------------

    public function testOrderItemsOfAnotherCompanyAreHidden(): void
    {
        $itemA = (int) $this->dbValue('SELECT id FROM order_item WHERE order_ref_id = :o', ['o' => $this->orderA->getId()]);
        $itemB = (int) $this->dbValue('SELECT id FROM order_item WHERE order_ref_id = :o', ['o' => $this->orderB->getId()]);

        foreach ($this->companyAUsers() as $label => $user) {
            $list = $this->get('/api/v1/order_items?itemsPerPage=100', $user);
            self::assertSame(200, $list['status'], $label);
            self::assertContains($itemA, $this->ids($list), $label);
            self::assertNotContains($itemB, $this->ids($list), $label);

            self::assertSame(404, $this->get('/api/v1/order_items/' . $itemB, $user)['status'], $label);
            self::assertSame(200, $this->get('/api/v1/order_items/' . $itemA, $user)['status'], $label . ' control');
        }
    }

    public function testLineOfAPlacedOrderCannotBeMovedIntoAnotherOrder(): void
    {
        $placedLine = (int) $this->dbValue('SELECT id FROM order_item WHERE order_ref_id = :o', ['o' => $this->orderA->getId()]);
        $draftLine = (int) $this->dbValue('SELECT id FROM order_item WHERE order_ref_id = :o', ['o' => $this->draftA->getId()]);
        $placedIri = '/api/v1/order_items/' . $placedLine;

        // A colleague's new draft, by bare IRI and by nested "@id"; an admin as well.
        foreach (['colleague' => $this->adminA, 'admin' => $this->admin] as $label => $user) {
            foreach ([$placedIri, ['@id' => $placedIri]] as $item) {
                $create = $this->request('POST', '/api/v1/orders', $user, ['isDraft' => true, 'items' => [$item]]);
                self::assertSame(403, $create['status'], $label . ': ' . json_encode($create['body']));
            }
        }

        // The owner's own draft. A bare IRI loads the line and is refused; an "id" entry does
        // not load it (it becomes a new line without a product and fails validation).
        $draftUrl = $this->iri('orders', $this->draftA);
        $attempts = [[403, [$placedIri]], [422, [['id' => $placedLine]]], [422, [['id' => $placedIri]]]];
        foreach ($attempts as [$expected, $items]) {
            $patch = $this->request('PATCH', $draftUrl, $this->userA, ['items' => $items]);
            self::assertSame($expected, $patch['status'], json_encode($items) . ': ' . json_encode($patch['body']));
        }

        self::assertSame($this->orderA->getId(), (int) $this->dbValue(
            'SELECT order_ref_id FROM order_item WHERE id = :i',
            ['i' => $placedLine]
        ), 'the line must stay in the placed order');
        self::assertSame(1, (int) $this->dbValue(
            'SELECT COUNT(*) FROM order_item WHERE order_ref_id = :o',
            ['o' => $this->orderA->getId()]
        ));

        // Control: naming the draft's own line keeps working.
        $own = $this->request('PATCH', $draftUrl, $this->userA, ['items' => ['/api/v1/order_items/' . $draftLine]]);
        self::assertSame(200, $own['status'], json_encode($own['body']));
        self::assertSame($this->draftA->getId(), (int) $this->dbValue(
            'SELECT order_ref_id FROM order_item WHERE id = :i',
            ['i' => $draftLine]
        ));
    }

    public function testDeletingAUserWithOrdersAnswers409WithTheWayOut(): void
    {
        $answer = $this->request('DELETE', $this->iri('users', $this->userA), $this->admin);

        self::assertSame(409, $answer['status'], json_encode($answer['body']));
        self::assertStringContainsString('Deactivate the account instead', (string) ($answer['body']['detail'] ?? ''));
        self::assertSame(1, (int) $this->dbValue('SELECT COUNT(*) FROM user WHERE id = :id', ['id' => $this->userA->getId()]));

        // The way out works: deactivation is a PATCH the admin app now offers.
        self::assertSame(200, $this->request('PATCH', $this->iri('users', $this->userA), $this->admin, ['isActive' => false])['status']);
    }

    public function testDeletingAnOrderLeavesARecordOfIt(): void
    {
        $answer = $this->request('DELETE', $this->iri('orders', $this->orderA), $this->admin);
        self::assertSame(204, $answer['status'], json_encode($answer['body']));

        $records = array_values(array_filter(
            self::getContainer()->get('monolog.handler.audit_test')->getRecords(),
            static fn ($record): bool => $record->message === 'order.deleted'
        ));
        self::assertCount(1, $records);
        self::assertSame($this->orderA->getId(), $records[0]->context['order_id']);
        self::assertSame('new', $records[0]->context['status']);
        self::assertFalse($records[0]->context['is_draft']);
        self::assertSame($this->clientA->getId(), $records[0]->context['client_id']);
        self::assertSame($this->admin->getId(), $records[0]->context['actor']['id']);
    }

    // --- order logs ---------------------------------------------------------------

    public function testOrderLogsOfAnotherCompanyAreHidden(): void
    {
        foreach ($this->companyAUsers() as $label => $user) {
            $list = $this->get('/api/v1/order_logs', $user);
            self::assertSame(200, $list['status'], $label);
            self::assertContains($this->logA->getId(), $this->ids($list), $label);
            self::assertNotContains($this->logB->getId(), $this->ids($list), $label);

            self::assertSame(404, $this->get($this->iri('order_logs', $this->logB), $user)['status'], $label);
            self::assertSame(200, $this->get($this->iri('order_logs', $this->logA), $user)['status'], $label . ' control');
        }
    }

    // --- info requests and messages -------------------------------------------------

    public function testInformationRequestsAreNotExposedByTheApi(): void
    {
        $messageA = (int) $this->dbValue('SELECT id FROM order_info_message WHERE info_request_id = :id', ['id' => $this->infoA->getId()]);
        $urls = [
            '/api/v1/order_info_requests',
            '/api/v1/order_info_requests/' . $this->infoA->getId(),
            '/api/v1/orders/' . $this->orderA->getId() . '/info-requests',
            '/api/v1/order_info_messages',
            '/api/v1/order_info_messages/' . $messageA,
            '/api/v1/order-info-requests/' . $this->infoA->getId() . '/messages',
        ];

        foreach (['owner' => $this->userA, 'admin' => $this->admin] as $label => $user) {
            foreach ($urls as $url) {
                self::assertSame(404, $this->get($url, $user)['status'], "$url as $label");
            }
            $post = $this->request('POST', '/api/v1/order_info_messages', $user, ['messageText' => 'reply ' . $this->key]);
            self::assertContains($post['status'], [404, 405], $label);

            // The stored rows do not leak through the order either.
            $order = $this->get($this->iri('orders', $this->orderA), $user);
            self::assertSame(200, $order['status'], $label);
            self::assertArrayNotHasKey('infoRequests', $order['body'], $label);
            self::assertStringNotContainsString('question ' . $this->key, $order['raw'], $label);
        }
        self::assertSame(1, (int) $this->dbValue('SELECT COUNT(*) FROM order_info_message WHERE info_request_id = :id', ['id' => $this->infoA->getId()]));
    }

    public function testTrackingEventsOfAnotherCompanyAreHidden(): void
    {
        foreach ($this->companyAUsers() as $label => $user) {
            $list = $this->get('/api/v1/tracking_events', $user);
            self::assertSame(200, $list['status'], $label);
            self::assertContains($this->eventA->getId(), $this->ids($list), $label);
            self::assertNotContains($this->eventB->getId(), $this->ids($list), $label);

            foreach (['orderRef=' . $this->orderB->getId(), 'orderRef.id=' . $this->orderB->getId(), 'orderRef=' . urlencode($this->iri('orders', $this->orderB))] as $filter) {
                $filtered = $this->get('/api/v1/tracking_events?' . $filter, $user);
                self::assertSame(200, $filtered['status'], "$filter as $label");
                self::assertSame([], $this->ids($filtered), "$filter as $label");
            }

            self::assertSame(404, $this->get($this->iri('tracking_events', $this->eventB), $user)['status'], $label);
            self::assertSame(200, $this->get($this->iri('tracking_events', $this->eventA), $user)['status'], $label . ' control');
        }
    }

    public function testTrackingCannotBeWrittenOrRefreshedByCustomers(): void
    {
        foreach ([$this->orderA, $this->orderB] as $order) {
            $create = $this->request('POST', '/api/v1/tracking_events', $this->userA, [
                'orderRef' => $this->iri('orders', $order),
                'status' => 'delivered',
                'occurredAt' => (new \DateTime())->format(DATE_ATOM),
                'source' => 'manual',
            ]);
            self::assertSame(403, $create['status'], json_encode($create['body']));

            $refresh = $this->request('POST', $this->iri('orders', $order) . '/tracking/refresh', $this->userA, []);
            self::assertSame(403, $refresh['status']);
        }
        self::assertContains($this->request('DELETE', $this->iri('tracking_events', $this->eventB), $this->userA)['status'], [403, 404]);

        self::assertSame(1, (int) $this->dbValue('SELECT COUNT(*) FROM tracking_event WHERE order_ref_id = :o', ['o' => $this->orderB->getId()]));
        self::assertSame('new', $this->dbValue('SELECT status FROM `order` WHERE id = :id', ['id' => $this->orderB->getId()]));
    }

    // --- documents ----------------------------------------------------------------

    public function testPdfIsReadableByExactlyThoseWhoMayReadTheOrder(): void
    {
        $pdfB = $this->iri('orders', $this->orderB) . '/export/pdf';
        $pdfA = $this->iri('orders', $this->orderA) . '/export/pdf';

        foreach ($this->companyAUsers() as $label => $user) {
            // Another company's order: the same answer as for the order itself.
            $foreign = $this->get($pdfB, $user);
            self::assertSame($this->get($this->iri('orders', $this->orderB), $user)['status'], $foreign['status'], $label);
            self::assertSame(404, $foreign['status'], $label);
            self::assertStringNotContainsString($this->orderB->getOrderNumber(), $foreign['raw'], $label);

            // The own company's order: everyone who reads it as JSON passes the access
            // check. The PDF itself needs the wkhtmltopdf binary, which is not
            // installed on every machine.
            self::assertSame(200, $this->get($this->iri('orders', $this->orderA), $user)['status'], $label);
            $own = $this->get($pdfA, $user);
            self::assertNotContains($own['status'], [401, 403, 404], $label);
            if ($own['status'] === 200) {
                self::assertStringStartsWith('%PDF', $own['raw'], $label);
            }
        }

        self::assertSame(401, $this->get($pdfA, null)['status']);
        self::assertNotContains($this->get($pdfB, $this->admin)['status'], [401, 403, 404]);
        self::assertSame(404, $this->get('/api/v1/orders/2147483000/export/pdf', $this->admin)['status']);
    }

    public function testExcelExportContainsOnlyOwnOrders(): void
    {
        $urls = [
            '/api/orders/export/excel',
            '/api/v1/orders/export/excel',
            '/api/orders/export/excel?user.client.code=' . $this->clientB->getCode(),
            '/api/orders/export/excel?user_client_code=' . $this->clientB->getCode(),
            '/api/orders/export/excel?orderNumber=' . $this->orderB->getOrderNumber(),
        ];

        foreach ($urls as $url) {
            foreach (['user' => $this->userA, 'client admin' => $this->adminA] as $label => $user) {
                $response = $this->get($url, $user);
                self::assertSame(200, $response['status'], "$url as $label");
                self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'), $url);
                $cells = $this->spreadsheetText($response['raw']);
                self::assertStringNotContainsString($this->orderB->getOrderNumber(), $cells, "$url as $label");
                self::assertStringNotContainsString($this->userB->getEmail(), $cells, "$url as $label");
            }
        }

        // Like the list: colleagues see the orders of their own company.
        foreach (['client admin' => $this->adminA] as $label => $user) {
            self::assertStringContainsString(
                $this->orderA->getOrderNumber(),
                $this->spreadsheetText($this->get('/api/orders/export/excel', $user)['raw']),
                $label
            );
        }

        // Controls: the owner finds the own order, the admin finds B's.
        $own = $this->spreadsheetText($this->get('/api/orders/export/excel', $this->userA)['raw']);
        self::assertStringContainsString($this->orderA->getOrderNumber(), $own);
        $all = $this->spreadsheetText(
            $this->get('/api/orders/export/excel?orderNumber=' . $this->orderB->getOrderNumber(), $this->admin)['raw']
        );
        self::assertStringContainsString($this->orderB->getOrderNumber(), $all);
    }

    public function testExcelExportHonoursTheArchivedAndDraftFilters(): void
    {
        $archived = $this->makeOrder($this->userA)->setIsArchived(true);
        $this->em->flush();
        $export = fn (string $query): string => $this->spreadsheetText($this->get('/api/v1/orders/export/excel' . $query, $this->userA)['raw']);

        // Without filters: submitted orders, archived or not, and no drafts.
        $all = $export('');
        self::assertStringContainsString($this->orderA->getOrderNumber(), $all);
        self::assertStringContainsString($archived->getOrderNumber(), $all);
        self::assertStringNotContainsString($this->draftA->getOrderNumber(), $all);

        $current = $export('?isArchived=false');
        self::assertStringContainsString($this->orderA->getOrderNumber(), $current);
        self::assertStringNotContainsString($archived->getOrderNumber(), $current);

        $old = $export('?isArchived=true');
        self::assertStringContainsString($archived->getOrderNumber(), $old);
        self::assertStringNotContainsString($this->orderA->getOrderNumber(), $old);

        $drafts = $export('?isDraft=true');
        self::assertStringContainsString($this->draftA->getOrderNumber(), $drafts);
        self::assertStringNotContainsString($this->orderA->getOrderNumber(), $drafts);
        self::assertStringNotContainsString($this->draftB->getOrderNumber(), $drafts);

        self::assertSame(400, $this->get('/api/v1/orders/export/excel?isArchived=perhaps', $this->userA)['status']);
        self::assertSame(400, $this->get('/api/v1/orders/export/excel?isDraft[]=true', $this->userA)['status']);
    }

    // --- helpers ------------------------------------------------------------------

    /** @return array<string, User> */
    private function companyAUsers(): array
    {
        return ['user' => $this->userA, 'client admin' => $this->adminA];
    }

    /** Every cell of every sheet of an .xlsx document, joined into one string. */
    private function spreadsheetText(string $binary): string
    {
        self::assertStringStartsWith('PK', $binary, 'expected an .xlsx document');
        $file = tempnam(sys_get_temp_dir(), 'iso-xlsx-');
        try {
            file_put_contents($file, $binary);
            $text = '';
            foreach (IOFactory::createReader('Xlsx')->load($file)->getAllSheets() as $sheet) {
                foreach ($sheet->toArray() as $row) {
                    $text .= implode('|', array_map('strval', $row)) . "\n";
                }
            }

            return $text;
        } finally {
            unlink($file);
        }
    }
}
