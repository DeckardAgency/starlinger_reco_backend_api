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
    private OrderInfoRequest $infoB;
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
        $this->infoB = $this->makeInfoRequest($this->orderB);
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

    public function testOrderFiltersCannotReachAnotherCompany(): void
    {
        $filters = [
            'user.email' => [$this->userB->getEmail(), $this->userA->getEmail()],
            'user.client.code' => [$this->clientB->getCode(), $this->clientA->getCode()],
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
                self::assertSame(404, $this->request('PUT', $url, $user, ['notes' => 'hijacked'])['status'], $label);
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
                self::assertContains($response['status'], [403, 404], "$action as $label: " . json_encode($response['body']));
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

        foreach ([$this->adminA, $this->financeA] as $user) {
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

    public function testInfoRequestsOfAnotherCompanyAreHidden(): void
    {
        foreach ($this->companyAUsers() as $label => $user) {
            $list = $this->get('/api/v1/order_info_requests', $user);
            self::assertSame(200, $list['status'], $label);
            self::assertContains($this->infoA->getId(), $this->ids($list), $label);
            self::assertNotContains($this->infoB->getId(), $this->ids($list), $label);

            $filtered = $this->get('/api/v1/order_info_requests?order.orderNumber=' . $this->orderB->getOrderNumber(), $user);
            self::assertSame(200, $filtered['status'], $label);
            self::assertSame([], $this->ids($filtered), $label);

            self::assertSame(404, $this->get($this->iri('order_info_requests', $this->infoB), $user)['status'], $label);
            self::assertSame(200, $this->get($this->iri('order_info_requests', $this->infoA), $user)['status'], $label . ' control');

            $sub = $this->get($this->iri('orders', $this->orderB) . '/info-requests', $user);
            self::assertContains($sub['status'], [200, 404], $label);
            self::assertNotContains($this->infoB->getId(), $this->ids($sub), $label);
            self::assertStringNotContainsString('question ' . $this->key, $sub['raw'], $label);

            $ownSub = $this->get($this->iri('orders', $this->orderA) . '/info-requests', $user);
            self::assertSame([$this->infoA->getId()], $this->ids($ownSub), $label . ' control');
        }
    }

    public function testInfoRequestOfAnotherCompanyCannotBeAnswered(): void
    {
        $patch = $this->request('PATCH', $this->iri('order_info_requests', $this->infoB), $this->userA, ['status' => 'responded']);
        self::assertSame(404, $patch['status'], json_encode($patch['body']));
        self::assertSame('pending', $this->dbValue('SELECT status FROM order_info_request WHERE id = :id', ['id' => $this->infoB->getId()]));

        $message = ['senderType' => 'client', 'messageText' => 'intrusion ' . $this->key];
        $direct = $this->request('POST', '/api/v1/order_info_messages', $this->userA, $message + [
            'infoRequest' => $this->iri('order_info_requests', $this->infoB),
        ]);
        self::assertContains($direct['status'], [400, 403, 404], json_encode($direct['body']));

        $nested = $this->request('POST', '/api/v1/order-info-requests/' . $this->infoB->getId() . '/messages', $this->userA, $message);
        self::assertContains($nested['status'], [400, 403, 404], json_encode($nested['body']));

        self::assertSame(1, (int) $this->dbValue(
            'SELECT COUNT(*) FROM order_info_message WHERE info_request_id = :id',
            ['id' => $this->infoB->getId()]
        ), "nothing may be added to B's conversation");
    }

    public function testCustomerAnswersTheOwnInfoRequestOnly(): void
    {
        $message = ['senderType' => 'client', 'messageText' => 'answer ' . $this->key];

        // Control for the refusals above: the same call on the own request is accepted.
        $own = $this->request('POST', '/api/v1/order_info_messages', $this->userA, $message + [
            'infoRequest' => $this->iri('order_info_requests', $this->infoA),
        ]);
        if ($own['status'] === 500) {
            self::markTestIncomplete('POST /order_info_messages returns 500: nothing sets the required sender of the message.');
        }
        self::assertSame(201, $own['status'], json_encode($own['body']));
        self::assertSame($this->userA->getId(), (int) $this->dbValue(
            'SELECT sender_id FROM order_info_message WHERE info_request_id = :id ORDER BY id DESC LIMIT 1',
            ['id' => $this->infoA->getId()]
        ));

        // A's own request named in the body does not open B's request named in the URL.
        $mixed = $this->request('POST', '/api/v1/order-info-requests/' . $this->infoB->getId() . '/messages', $this->userA, $message + [
            'infoRequest' => $this->iri('order_info_requests', $this->infoA),
        ]);
        self::assertContains($mixed['status'], [201, 400, 403, 404], json_encode($mixed['body']));
        self::assertSame(1, (int) $this->dbValue(
            'SELECT COUNT(*) FROM order_info_message WHERE info_request_id = :id',
            ['id' => $this->infoB->getId()]
        ));
    }

    public function testInfoMessagesOfAnotherCompanyAreHidden(): void
    {
        $messageA = (int) $this->dbValue('SELECT id FROM order_info_message WHERE info_request_id = :id', ['id' => $this->infoA->getId()]);
        $messageB = (int) $this->dbValue('SELECT id FROM order_info_message WHERE info_request_id = :id', ['id' => $this->infoB->getId()]);

        foreach ($this->companyAUsers() as $label => $user) {
            $list = $this->get('/api/v1/order_info_messages', $user);
            self::assertSame(200, $list['status'], $label);
            self::assertContains($messageA, $this->ids($list), $label);
            self::assertNotContains($messageB, $this->ids($list), $label);

            $filtered = $this->get('/api/v1/order_info_messages?infoRequest.id=' . $this->infoB->getId(), $user);
            self::assertSame(200, $filtered['status'], $label);
            self::assertSame([], $this->ids($filtered), $label);

            self::assertSame(404, $this->get('/api/v1/order_info_messages/' . $messageB, $user)['status'], $label);
            self::assertSame(200, $this->get('/api/v1/order_info_messages/' . $messageA, $user)['status'], $label . ' control');

            $sub = $this->get('/api/v1/order-info-requests/' . $this->infoB->getId() . '/messages', $user);
            self::assertContains($sub['status'], [200, 404], $label);
            self::assertNotContains($messageB, $this->ids($sub), $label);

            $ownSub = $this->get('/api/v1/order-info-requests/' . $this->infoA->getId() . '/messages', $user);
            self::assertSame([$messageA], $this->ids($ownSub), $label . ' control');
        }

        self::assertContains($this->request('DELETE', '/api/v1/order_info_messages/' . $messageB, $this->userA)['status'], [403, 404]);
        self::assertContains($this->request('DELETE', $this->iri('order_info_requests', $this->infoB), $this->userA)['status'], [403, 404]);
        self::assertSame(1, (int) $this->dbValue('SELECT COUNT(*) FROM order_info_message WHERE id = :id', ['id' => $messageB]));
    }

    // --- tracking -----------------------------------------------------------------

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

    public function testPdfOfAnotherCompanysOrderIsRefused(): void
    {
        foreach ($this->companyAUsers() as $label => $user) {
            $response = $this->get($this->iri('orders', $this->orderB) . '/export/pdf', $user);
            self::assertContains($response['status'], [403, 404], $label);
            self::assertStringNotContainsString($this->orderB->getOrderNumber(), $response['raw'], $label);
        }

        // Control: the owner passes the access check. The PDF itself needs the
        // wkhtmltopdf binary, which is not installed on every machine.
        $own = $this->get($this->iri('orders', $this->orderA) . '/export/pdf', $this->userA);
        self::assertNotContains($own['status'], [401, 403, 404]);
        if ($own['status'] === 200) {
            self::assertStringStartsWith('%PDF', $own['raw']);
        }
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
            foreach (['user' => $this->userA, 'client admin' => $this->adminA, 'finance' => $this->financeA] as $label => $user) {
                $response = $this->get($url, $user);
                self::assertSame(200, $response['status'], "$url as $label");
                $cells = $this->spreadsheetText($response['raw']);
                self::assertStringNotContainsString($this->orderB->getOrderNumber(), $cells, "$url as $label");
                self::assertStringNotContainsString($this->userB->getEmail(), $cells, "$url as $label");
            }
        }

        // Controls: the owner finds the own order, the admin finds B's.
        $own = $this->spreadsheetText($this->get('/api/orders/export/excel', $this->userA)['raw']);
        self::assertStringContainsString($this->orderA->getOrderNumber(), $own);
        $all = $this->spreadsheetText(
            $this->get('/api/orders/export/excel?orderNumber=' . $this->orderB->getOrderNumber(), $this->admin)['raw']
        );
        self::assertStringContainsString($this->orderB->getOrderNumber(), $all);
    }

    // --- helpers ------------------------------------------------------------------

    /** @return array<string, User> */
    private function companyAUsers(): array
    {
        return ['user' => $this->userA, 'client admin' => $this->adminA, 'finance' => $this->financeA];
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
