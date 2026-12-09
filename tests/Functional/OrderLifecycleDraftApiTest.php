<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Client;
use App\Entity\Product;
use App\Entity\User;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Draft orders: creating, listing (/drafts), saving (/orders/{id}/save-draft) and
 * submitting (/orders/{id}/submit). A draft is priced but never counts against
 * the budget; submitting it applies the same rules as placing an order directly.
 */
final class OrderLifecycleDraftApiTest extends WebTestCase
{
    use OrderLifecycleFixtures;

    private Client $company;
    private User $customer;
    private User $colleague;
    private Product $product;

    protected function setUp(): void
    {
        $this->bootFixtures('old');

        $this->company = $this->makeClient('CO', '1000.00');
        $this->customer = $this->makeUser('customer', ['ROLE_CLIENT'], $this->company);
        $this->colleague = $this->makeUser('colleague', ['ROLE_CLIENT'], $this->company);
        $this->product = $this->makeProduct('A', 100.0);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        try {
            $this->removeFixtures();
        } finally {
            parent::tearDown();
        }
    }

    // --- create -------------------------------------------------------------------

    public function testDraftIsPricedButNotDebited(): void
    {
        $r = $this->createDraft($this->customer, 3);

        self::assertSame(201, $r['status'], json_encode($r['body']));
        self::assertSame('draft', $r['body']['status']);
        self::assertEquals(300.0, $r['body']['totalAmount']);
        self::assertEquals(100.0, $r['body']['items'][0]['unitPrice']);
        self::assertSame(1, (int) $this->orderRow((int) $r['body']['id'])['is_draft']);
        self::assertSame(0.0, $this->amountSpent($this->company));
    }

    public function testEmptyDraftIsAllowedButAnEmptyOrderIsNot(): void
    {
        $draft = $this->request('POST', '/api/v1/orders', $this->customer, ['isDraft' => true, 'items' => []]);
        self::assertSame(201, $draft['status'], json_encode($draft['body']));
        self::assertEquals(0.0, $draft['body']['totalAmount']);

        $order = $this->request('POST', '/api/v1/orders', $this->customer, ['isDraft' => false, 'items' => []]);
        self::assertSame(400, $order['status'], json_encode($order['body']));
        self::assertSame(1, $this->orderCountOf($this->customer), 'Only the draft exists.');
    }

    public function testDraftMayExceedThePurchaseLimit(): void
    {
        $r = $this->createDraft($this->customer, 50); // 5000 against a limit of 1000

        self::assertSame(201, $r['status'], json_encode($r['body']));
        self::assertSame(0.0, $this->amountSpent($this->company));
    }

    // --- list ---------------------------------------------------------------------

    public function testDraftListHoldsOnlyTheCallersOwnDrafts(): void
    {
        $mine = (int) $this->createDraft($this->customer, 1)['body']['id'];
        $theirs = (int) $this->createDraft($this->colleague, 1)['body']['id'];
        $submitted = $this->request('POST', '/api/v1/orders', $this->customer, [
            'isDraft' => false,
            'items' => [['product' => $this->iri($this->product), 'quantity' => 1]],
        ] + $this->placement($this->em, $this->company));
        self::assertSame(201, $submitted['status'], json_encode($submitted['body']));

        $r = $this->request('GET', '/api/v1/drafts', $this->customer);

        self::assertSame(200, $r['status'], json_encode($r['body']));
        $ids = array_map(static fn (array $m): int => (int) $m['id'], $r['body']['member'] ?? []);
        self::assertSame([$mine], $ids);
        self::assertNotContains($theirs, $ids);
        foreach ($r['body']['member'] as $member) {
            self::assertSame('draft', $member['status']);
        }
    }

    public function testDraftListNeedsAuthentication(): void
    {
        self::assertSame(401, $this->request('GET', '/api/v1/drafts', null)['status']);
    }

    // --- save ---------------------------------------------------------------------

    public function testSaveDraftStampsTheSaveTimeAndKeepsItADraft(): void
    {
        $id = (int) $this->createDraft($this->customer, 2)['body']['id'];
        $this->em->getConnection()->executeStatement(
            'UPDATE `order` SET last_saved_at = :t WHERE id = :id',
            ['t' => '2020-01-01 00:00:00', 'id' => $id]
        );

        $r = $this->request('POST', '/api/v1/orders/' . $id . '/save-draft', $this->customer, []);

        self::assertContains($r['status'], [200, 201], json_encode($r['body']));
        $row = $this->orderRow($id);
        self::assertSame('draft', $row['status']);
        self::assertSame(1, (int) $row['is_draft']);
        self::assertGreaterThan('2020-01-01 00:00:00', $row['last_saved_at']);
        self::assertEquals(200.0, $row['total_amount'], 'Saving does not touch the lines.');
        self::assertSame(0.0, $this->amountSpent($this->company));
    }

    public function testSaveDraftIsLimitedToTheOwnersDrafts(): void
    {
        $id = (int) $this->createDraft($this->customer, 1)['body']['id'];

        // A colleague's draft answers like a missing order.
        $colleague = $this->request('POST', '/api/v1/orders/' . $id . '/save-draft', $this->colleague, []);
        self::assertSame(404, $colleague['status'], json_encode($colleague['body']));

        $unknown = $this->request('POST', '/api/v1/orders/999999999/save-draft', $this->customer, []);
        self::assertSame(404, $unknown['status'], json_encode($unknown['body']));

        $anonymous = $this->request('POST', '/api/v1/orders/' . $id . '/save-draft', null, []);
        self::assertSame(401, $anonymous['status']);
    }

    public function testSaveDraftCannotReopenASubmittedOrder(): void
    {
        $order = $this->makeOrder($this->customer, $this->product, 'shipped', 2);
        $this->em->flush();
        $this->setAmountSpent($this->company, 200.0);

        $r = $this->request('POST', '/api/v1/orders/' . $order->getId() . '/save-draft', $this->customer, []);

        self::assertSame(403, $r['status'], json_encode($r['body']));
        $row = $this->orderRow((int) $order->getId());
        self::assertSame('shipped', $row['status']);
        self::assertSame(0, (int) $row['is_draft']);
        self::assertSame(200.0, $this->amountSpent($this->company));
    }

    // --- submit -------------------------------------------------------------------

    public function testSubmitTurnsTheDraftIntoANewOrderAndDebitsOnce(): void
    {
        $id = (int) $this->createDraft($this->customer, 3)['body']['id'];

        $r = $this->request('POST', '/api/v1/orders/' . $id . '/submit', $this->customer, []);

        self::assertContains($r['status'], [200, 201], json_encode($r['body']));
        self::assertSame('new', $r['body']['status']);
        self::assertSame($id, (int) $r['body']['id'], 'The draft itself becomes the order.');
        self::assertSame(0, (int) $this->orderRow($id)['is_draft']);
        self::assertEquals(300.0, $r['body']['totalAmount']);
        self::assertSame(300.0, $this->amountSpent($this->company));

        // A second submit is refused and does not debit again.
        $again = $this->request('POST', '/api/v1/orders/' . $id . '/submit', $this->customer, []);
        self::assertSame(403, $again['status'], json_encode($again['body']));
        self::assertSame(300.0, $this->amountSpent($this->company));
        self::assertSame(1, $this->orderCountOf($this->customer));
    }

    public function testSubmitUsesThePricesOfTheDayOfSubmission(): void
    {
        $id = (int) $this->createDraft($this->customer, 2)['body']['id'];
        $this->em->getConnection()->executeStatement(
            'UPDATE product SET price = 120 WHERE id = :id',
            ['id' => $this->product->getId()]
        );

        $r = $this->request('POST', '/api/v1/orders/' . $id . '/submit', $this->customer, []);

        self::assertContains($r['status'], [200, 201], json_encode($r['body']));
        self::assertEquals(240.0, $r['body']['totalAmount']);
        self::assertEquals(120.0, $this->em->getConnection()->fetchOne('SELECT unit_price FROM order_item WHERE order_ref_id = :id', ['id' => $id]));
        self::assertSame(240.0, $this->amountSpent($this->company));
    }

    public function testEmptyDraftCannotBeSubmitted(): void
    {
        $draft = $this->request('POST', '/api/v1/orders', $this->customer, ['isDraft' => true, 'items' => []]);
        $id = (int) $draft['body']['id'];

        $r = $this->request('POST', '/api/v1/orders/' . $id . '/submit', $this->customer, []);

        self::assertSame(400, $r['status'], json_encode($r['body']));
        self::assertSame('draft', $this->orderRow($id)['status']);
        self::assertSame(0.0, $this->amountSpent($this->company));
    }

    public function testSubmitOverThePurchaseLimitIsRejectedAndStaysADraft(): void
    {
        $id = (int) $this->createDraft($this->customer, 11)['body']['id']; // 1100 against 1000

        $r = $this->request('POST', '/api/v1/orders/' . $id . '/submit', $this->customer, []);

        self::assertSame(400, $r['status'], json_encode($r['body']));
        self::assertStringContainsString('purchase limit', (string) ($r['body']['detail'] ?? ''));
        $row = $this->orderRow($id);
        self::assertSame('draft', $row['status']);
        self::assertSame(1, (int) $row['is_draft']);
        self::assertSame(0.0, $this->amountSpent($this->company));
    }

    public function testSubmitChecksAvailabilityAtSubmissionTime(): void
    {
        foreach (['is_active = 0' => 'inactive', 'in_stock = 0' => 'out of stock'] as $change => $label) {
            $this->em->getConnection()->executeStatement(
                'UPDATE product SET is_active = 1, in_stock = 1 WHERE id = :id',
                ['id' => $this->product->getId()]
            );
            $id = (int) $this->createDraft($this->customer, 1)['body']['id'];
            $this->em->getConnection()->executeStatement(
                'UPDATE product SET ' . $change . ' WHERE id = :id',
                ['id' => $this->product->getId()]
            );

            $r = $this->request('POST', '/api/v1/orders/' . $id . '/submit', $this->customer, []);

            self::assertSame(422, $r['status'], $label . ': ' . json_encode($r['body']));
            self::assertStringContainsString('no longer available', (string) ($r['body']['detail'] ?? ''), $label);
            self::assertSame([$this->product->getId()], array_column($r['body']['unavailableProducts'] ?? [], 'productId'), $label);
            self::assertSame('draft', $this->orderRow($id)['status'], $label);
            self::assertSame(0.0, $this->amountSpent($this->company), $label);
        }
    }

    public function testOnlyTheOwnerSubmitsADraft(): void
    {
        $id = (int) $this->createDraft($this->customer, 1)['body']['id'];

        $r = $this->request('POST', '/api/v1/orders/' . $id . '/submit', $this->colleague, []);
        self::assertSame(404, $r['status'], json_encode($r['body']));
        self::assertSame(401, $this->request('POST', '/api/v1/orders/' . $id . '/submit', null, [])['status']);

        self::assertSame('draft', $this->orderRow($id)['status']);
        self::assertSame(0.0, $this->amountSpent($this->company));
    }

    public function testFinanceUserCannotCreateSaveOrSubmit(): void
    {
        $finance = $this->makeUser('finance', ['ROLE_FINANCE'], $this->company);
        $this->em->flush();
        $id = (int) $this->createDraft($this->customer, 1)['body']['id'];

        // A finance account has no session at all (it only receives e-mails): 401.
        self::assertSame(401, $this->createDraft($finance, 1)['status']);
        self::assertSame(401, $this->request('POST', '/api/v1/orders/' . $id . '/save-draft', $finance, [])['status']);
        self::assertSame(401, $this->request('POST', '/api/v1/orders/' . $id . '/submit', $finance, [])['status']);
        self::assertSame('draft', $this->orderRow($id)['status']);
    }

    // --- delete -------------------------------------------------------------------

    public function testDeletingADraftLeavesTheBudgetAlone(): void
    {
        $this->setAmountSpent($this->company, 150.0); // an unrelated open order
        $id = (int) $this->createDraft($this->customer, 2)['body']['id'];

        $r = $this->request('DELETE', '/api/v1/orders/' . $id, $this->customer);

        self::assertSame(204, $r['status'], json_encode($r['body']));
        self::assertFalse($this->orderRow($id));
        self::assertSame(150.0, $this->amountSpent($this->company));
    }

    /** @return array{status:int, body:array<mixed>} */
    private function createDraft(User $as, int $quantity): array
    {
        // A draft with everything it needs to be placed later.
        $company = $as->getClient();

        return $this->request('POST', '/api/v1/orders', $as, [
            'isDraft' => true,
            'items' => [['product' => $this->iri($this->product), 'quantity' => $quantity]],
        ] + ($company !== null ? $this->placement($this->em, $company) : []));
    }
}
