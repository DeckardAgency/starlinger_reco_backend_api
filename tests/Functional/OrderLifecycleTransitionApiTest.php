<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Client;
use App\Entity\Order;
use App\Entity\Product;
use App\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Order workflow transitions through PATCH /orders/{id}, per role.
 *
 * TRANSITIONS lists every transition of config/packages/workflow.yaml; the test
 * fails when the workflow gains or loses one without this table following.
 * Starlinger staff (ROLE_ADMIN) drive every transition; customers of any kind
 * may only submit their own draft. Each transition is also checked against the
 * client budget (amountSpent = open payments).
 */
final class OrderLifecycleTransitionApiTest extends WebTestCase
{
    use OrderLifecycleFixtures;

    /** transition name, from, to */
    private const TRANSITIONS = [
        ['submit', 'draft', 'new'],
        ['start_processing', 'new', 'in_process'],
        ['start_processing', 'paid', 'in_process'],
        ['await_payment', 'new', 'waiting_for_payment'],
        ['await_payment', 'in_process', 'waiting_for_payment'],
        ['await_payment', 'ready_for_shipment', 'waiting_for_payment'],
        ['await_payment', 'shipped', 'waiting_for_payment'],
        ['await_payment', 'delivered', 'waiting_for_payment'],
        ['payment_received', 'waiting_for_payment', 'paid'],
        ['payment_received', 'delivered', 'paid'],
        ['ready_to_ship', 'in_process', 'ready_for_shipment'],
        ['ready_to_ship', 'paid', 'ready_for_shipment'],
        ['ship', 'ready_for_shipment', 'shipped'],
        ['deliver', 'shipped', 'delivered'],
        ['deliver', 'paid', 'delivered'],
        ['cancel', 'draft', 'canceled'],
        ['cancel', 'new', 'canceled'],
        ['cancel', 'in_process', 'canceled'],
        ['cancel', 'waiting_for_payment', 'canceled'],
        ['cancel', 'paid', 'canceled'],
        ['cancel', 'ready_for_shipment', 'canceled'],
        ['reverse', 'delivered', 'reversal'],
        ['reverse', 'shipped', 'reversal'],
    ];

    private const UNIT_PRICE = 100.0;

    private Client $company;
    private Client $agentCompany;
    private User $admin;
    private Product $product;

    protected function setUp(): void
    {
        $this->bootFixtures('olt');

        $this->company = $this->makeClient('CO', '10000.00');
        $this->agentCompany = $this->makeClient('AG')->setIsClientAgent(true);
        $this->agentCompany->addManagedClient($this->company);
        $this->admin = $this->makeUser('admin', ['ROLE_ADMIN'], null);
        $this->product = $this->makeProduct('A', self::UNIT_PRICE);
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

    public function testTransitionTableMatchesTheWorkflowDefinition(): void
    {
        $defined = [];
        foreach (self::getContainer()->get('state_machine.order')->getDefinition()->getTransitions() as $transition) {
            foreach ($transition->getFroms() as $from) {
                foreach ($transition->getTos() as $to) {
                    $defined[] = [$transition->getName(), $from, $to];
                }
            }
        }

        $sort = static function (array $rows): array {
            $rows = array_map(static fn (array $r): string => implode(' ', $r), $rows);
            sort($rows);

            return $rows;
        };

        self::assertSame($sort($defined), $sort(self::TRANSITIONS), 'Every workflow transition needs an entry in TRANSITIONS.');
    }

    public function testOrderWithoutAShippingAddressCannotBeShipped(): void
    {
        $owner = $this->makeUser('owner', ['ROLE_CLIENT'], $this->company);
        $order = $this->makeOrder($owner, $this->product, 'ready_for_shipment')->setShippingAddress(null);
        $this->em->flush();
        $orderId = (int) $order->getId();

        // Not even an admin: the guard is a business rule, not a missing transition.
        $r = $this->patchStatus($orderId, 'shipped', $this->admin);

        self::assertSame(400, $r['status'], json_encode($r['body']));
        self::assertStringContainsString('shipping address', (string) ($r['body']['detail'] ?? ''));
        self::assertSame('ready_for_shipment', $this->orderRow($orderId)['status']);
    }

    public function testEveryStatusIsAWorkflowPlace(): void
    {
        $places = array_values(self::getContainer()->get('state_machine.order')->getDefinition()->getPlaces());

        self::assertEqualsCanonicalizing(Order::getValidStatuses(), $places);
    }

    public function testAdminMayApplyEveryTransition(): void
    {
        $owner = $this->makeUser('owner', ['ROLE_CLIENT'], $this->company);
        $this->em->flush();

        foreach (self::TRANSITIONS as [$name, $from, $to]) {
            $label = sprintf('%s (%s to %s)', $name, $from, $to);
            $wasPaid = $from === 'paid';
            $order = $this->makeOrder($owner, $this->product, $from, 1, $wasPaid);
            $this->em->flush();
            $orderId = (int) $order->getId();

            // The ledger as it stands for an order in this state.
            $openBefore = ($from === 'draft' || $wasPaid) ? 0.0 : self::UNIT_PRICE;
            $this->setAmountSpent($this->company, $openBefore);

            $r = $this->patchStatus($orderId, $to, $this->admin);

            self::assertSame(200, $r['status'], $label . ': ' . json_encode($r['body']));
            self::assertSame($to, $r['body']['status'] ?? null, $label);
            $row = $this->orderRow($orderId);
            self::assertSame($to, $row['status'], $label);
            self::assertSame($to === 'draft' ? 1 : 0, (int) $row['is_draft'], $label);

            $expectedOpen = match (true) {
                $name === 'submit' => self::UNIT_PRICE,
                $from === 'draft' => 0.0,
                $wasPaid => 0.0,
                in_array($to, ['canceled', 'reversal', 'paid'], true) => 0.0,
                default => self::UNIT_PRICE,
            };
            self::assertSame($expectedOpen, $this->amountSpent($this->company), $label . ': open payments of the client');

            if ($to === 'paid') {
                self::assertNotNull($row['paid_at'], $label . ': paidAt is stamped');
            } elseif (!$wasPaid) {
                self::assertNull($row['paid_at'], $label . ': paidAt stays empty');
            } else {
                self::assertNotNull($row['paid_at'], $label . ': the payment fact is kept');
            }
            if ($to === 'canceled') {
                self::assertNotNull($row['cancelled_at'], $label);
                self::assertSame($this->admin->getId(), (int) $row['cancelled_by_id'], $label);
                self::assertSame('No longer needed', $row['cancellation_reason'], $label);
            }
            if ($to === 'shipped') {
                self::assertNotNull($row['dispatched_at'], $label);
                self::assertSame($this->admin->getId(), (int) $row['dispatched_by_id'], $label);
            }
        }
    }

    /** @return iterable<string, array{string, string[]}> */
    public static function customerRoles(): iterable
    {
        yield 'customer' => ['customer', ['ROLE_CLIENT']];
        yield 'client admin' => ['cadmin', ['ROLE_CLIENT_ADMIN']];
        yield 'client agent' => ['agent', ['ROLE_USER_CLIENT_AGENT', 'ROLE_CLIENT']];
        yield 'finance' => ['finance', ['ROLE_FINANCE']];
    }

    /**
     * @param string[] $roles
     */
    #[DataProvider('customerRoles')]
    public function testNonAdminsMayOnlySubmitTheirOwnDraft(string $tag, array $roles): void
    {
        $isAgent = in_array('ROLE_USER_CLIENT_AGENT', $roles, true);
        $isFinance = $roles === ['ROLE_FINANCE'];

        $actor = $this->makeUser($tag, $roles, $isAgent ? $this->agentCompany : $this->company);
        // Finance users place no orders: they act on a colleague's order.
        $owner = $isFinance ? $this->makeUser('colleague', ['ROLE_CLIENT'], $this->company) : $actor;
        $this->em->flush();

        foreach (self::TRANSITIONS as [$name, $from, $to]) {
            $label = sprintf('%s as %s (%s to %s)', $name, $tag, $from, $to);
            $wasPaid = $from === 'paid';
            $order = $this->makeOrder($owner, $this->product, $from, 1, $wasPaid, $isAgent ? $this->company : null);
            $this->em->flush();
            $orderId = (int) $order->getId();

            $openBefore = ($from === 'draft' || $wasPaid) ? 0.0 : self::UNIT_PRICE;
            $this->setAmountSpent($this->company, $openBefore);

            $r = $this->patchStatus($orderId, $to, $actor);
            $row = $this->orderRow($orderId);

            if ($name === 'submit' && !$isFinance) {
                self::assertSame(200, $r['status'], $label . ': ' . json_encode($r['body']));
                self::assertSame('new', $row['status'], $label);
                self::assertSame(self::UNIT_PRICE, $this->amountSpent($this->company), $label . ': submitting debits the budget');
                continue;
            }

            // A finance account has no session at all (401); the others are refused the change.
            self::assertSame($isFinance ? 401 : 403, $r['status'], $label . ': ' . json_encode($r['body']));
            self::assertSame($from, $row['status'], $label . ': the status is unchanged');
            self::assertSame($openBefore, $this->amountSpent($this->company), $label . ': the budget is unchanged');
            self::assertNull($row['cancelled_at'], $label);
            self::assertNull($row['dispatched_at'], $label);
            if (!$wasPaid) {
                self::assertNull($row['paid_at'], $label);
            }
        }
    }

    public function testAnonymousCannotChangeAnOrder(): void
    {
        $owner = $this->makeUser('owner', ['ROLE_CLIENT'], $this->company);
        $order = $this->makeOrder($owner, $this->product, 'new');
        $this->em->flush();

        $r = $this->request('PATCH', '/api/v1/orders/' . $order->getId(), null, ['status' => 'in_process']);

        self::assertSame(401, $r['status']);
        self::assertSame('new', $this->orderRow((int) $order->getId())['status']);
    }

    // --- cancellation -------------------------------------------------------------

    public function testCancellingNeedsAReason(): void
    {
        $owner = $this->makeUser('owner', ['ROLE_CLIENT'], $this->company);
        $order = $this->makeOrder($owner, $this->product, 'new', 2);
        $this->em->flush();
        $this->setAmountSpent($this->company, 200.0);
        $orderId = (int) $order->getId();

        foreach ([['status' => 'canceled'], ['status' => 'canceled', 'cancellationReason' => '']] as $payload) {
            $r = $this->request('PATCH', '/api/v1/orders/' . $orderId, $this->admin, $payload);

            self::assertSame(400, $r['status'], json_encode($payload) . ': ' . json_encode($r['body']));
            self::assertStringContainsString('Cancellation reason is required', (string) ($r['body']['detail'] ?? ''));
            $row = $this->orderRow($orderId);
            self::assertSame('new', $row['status']);
            self::assertNull($row['cancelled_at']);
            self::assertSame(200.0, $this->amountSpent($this->company), 'A rejected cancellation credits nothing.');
        }
    }

    public function testCancellationRecordsReasonTimeAndActorAndCreditsTheBudget(): void
    {
        $owner = $this->makeUser('owner', ['ROLE_CLIENT'], $this->company);
        $order = $this->makeOrder($owner, $this->product, 'in_process', 3);
        $this->em->flush();
        $this->setAmountSpent($this->company, 450.0); // this order (300) plus another open one (150)
        $orderId = (int) $order->getId();

        $r = $this->request('PATCH', '/api/v1/orders/' . $orderId, $this->admin, [
            'status' => 'canceled',
            'cancellationReason' => 'Customer changed their mind',
        ]);

        self::assertSame(200, $r['status'], json_encode($r['body']));
        self::assertSame('canceled', $r['body']['status']);
        self::assertSame('Customer changed their mind', $r['body']['cancellationReason'] ?? null);
        self::assertNotEmpty($r['body']['cancelledAt'] ?? null);
        $row = $this->orderRow($orderId);
        self::assertSame($this->admin->getId(), (int) $row['cancelled_by_id']);
        self::assertSame(150.0, $this->amountSpent($this->company), 'Only this order is credited back.');

        // A second cancel request changes nothing and credits nothing.
        $again = $this->request('PATCH', '/api/v1/orders/' . $orderId, $this->admin, [
            'status' => 'canceled',
            'cancellationReason' => 'Customer changed their mind',
        ]);
        self::assertSame(200, $again['status'], json_encode($again['body']));
        self::assertSame(150.0, $this->amountSpent($this->company));
    }

    public function testCreditNeverDropsTheLedgerBelowZero(): void
    {
        $owner = $this->makeUser('owner', ['ROLE_CLIENT'], $this->company);
        $order = $this->makeOrder($owner, $this->product, 'new', 3);
        $this->em->flush();
        $this->setAmountSpent($this->company, 100.0); // less than the order total of 300

        $r = $this->patchStatus((int) $order->getId(), 'canceled', $this->admin);

        self::assertSame(200, $r['status'], json_encode($r['body']));
        self::assertSame(0.0, $this->amountSpent($this->company));
    }

    public function testReversalCreditsAnUnpaidOrderButNotAPaidOne(): void
    {
        $owner = $this->makeUser('owner', ['ROLE_CLIENT'], $this->company);
        $unpaid = $this->makeOrder($owner, $this->product, 'delivered', 2);
        $paid = $this->makeOrder($owner, $this->product, 'shipped', 1, true);
        $this->em->flush();
        $this->setAmountSpent($this->company, 200.0);

        $r = $this->patchStatus((int) $unpaid->getId(), 'reversal', $this->admin);
        self::assertSame(200, $r['status'], json_encode($r['body']));
        self::assertSame(0.0, $this->amountSpent($this->company));

        $this->setAmountSpent($this->company, 50.0); // an unrelated open order
        $r = $this->patchStatus((int) $paid->getId(), 'reversal', $this->admin);
        self::assertSame(200, $r['status'], json_encode($r['body']));
        self::assertSame(50.0, $this->amountSpent($this->company), 'A paid order was credited at payment already.');
    }

    public function testReopeningACanceledOrderCountsAgainstTheBudgetAgain(): void
    {
        $owner = $this->makeUser('owner', ['ROLE_CLIENT'], $this->company);
        $order = $this->makeOrder($owner, $this->product, 'new', 2);
        $this->em->flush();
        $this->setAmountSpent($this->company, 200.0);
        $orderId = (int) $order->getId();

        self::assertSame(200, $this->patchStatus($orderId, 'canceled', $this->admin)['status']);
        self::assertSame(0.0, $this->amountSpent($this->company));

        // No workflow transition leaves "canceled"; an admin may force the status.
        $r = $this->patchStatus($orderId, 'new', $this->admin);
        self::assertSame(200, $r['status'], json_encode($r['body']));
        self::assertSame('new', $this->orderRow($orderId)['status']);

        self::assertSame(200.0, $this->amountSpent($this->company));
    }

    // --- shipping -----------------------------------------------------------------

    public function testShippingWithATrackingNumberNeedsAKnownCarrier(): void
    {
        $owner = $this->makeUser('owner', ['ROLE_CLIENT'], $this->company);
        $order = $this->makeOrder($owner, $this->product, 'ready_for_shipment');
        $this->em->flush();
        $url = '/api/v1/orders/' . $order->getId();

        $missing = $this->request('PATCH', $url, $this->admin, ['status' => 'shipped', 'trackingNumber' => 'JD0146000012345']);
        self::assertSame(400, $missing['status'], json_encode($missing['body']));
        self::assertStringContainsString('Tracking carrier is required', (string) ($missing['body']['detail'] ?? ''));

        $unknown = $this->request('PATCH', $url, $this->admin, [
            'status' => 'shipped',
            'trackingNumber' => 'JD0146000012345',
            'trackingCarrier' => 'pigeon',
        ]);
        self::assertSame(400, $unknown['status'], json_encode($unknown['body']));
        self::assertStringContainsString('Invalid tracking carrier', (string) ($unknown['body']['detail'] ?? ''));

        $row = $this->orderRow((int) $order->getId());
        self::assertSame('ready_for_shipment', $row['status']);
        self::assertNull($row['dispatched_at']);
        self::assertNull($row['tracking_number']);
    }

    public function testShippingWithCarrierGeneratesTheTrackingUrl(): void
    {
        $owner = $this->makeUser('owner', ['ROLE_CLIENT'], $this->company);
        $order = $this->makeOrder($owner, $this->product, 'ready_for_shipment');
        $this->em->flush();

        $r = $this->request('PATCH', '/api/v1/orders/' . $order->getId(), $this->admin, [
            'status' => 'shipped',
            'trackingNumber' => 'JD0146000012345',
            'trackingCarrier' => 'dhl',
        ]);

        self::assertSame(200, $r['status'], json_encode($r['body']));
        self::assertSame('shipped', $r['body']['status']);
        self::assertSame('https://www.dhl.com/en/express/tracking.html?AWB=JD0146000012345', $r['body']['trackingUrl'] ?? null);
        self::assertNotEmpty($r['body']['dispatchedAt'] ?? null);
        self::assertSame($this->admin->getId(), (int) $this->orderRow((int) $order->getId())['dispatched_by_id']);
    }

    public function testTrackingNumberAddedAfterShippingStillGetsItsUrl(): void
    {
        $owner = $this->makeUser('owner', ['ROLE_CLIENT'], $this->company);
        $order = $this->makeOrder($owner, $this->product, 'ready_for_shipment');
        $this->em->flush();
        $url = '/api/v1/orders/' . $order->getId();

        $shipped = $this->patchStatus((int) $order->getId(), 'shipped', $this->admin);
        self::assertSame(200, $shipped['status'], json_encode($shipped['body']));
        self::assertNull($shipped['body']['trackingUrl'] ?? null);
        self::assertNotEmpty($shipped['body']['dispatchedAt'] ?? null, 'Shipping without a tracking number is allowed.');

        $r = $this->request('PATCH', $url, $this->admin, ['trackingNumber' => '1Z999AA10123456784', 'trackingCarrier' => 'ups']);
        self::assertSame(200, $r['status'], json_encode($r['body']));
        self::assertSame('https://www.ups.com/track?tracknum=1Z999AA10123456784', $r['body']['trackingUrl'] ?? null);
        self::assertSame('shipped', $r['body']['status']);
    }

    // --- payment ------------------------------------------------------------------

    public function testPaidAtIsStampedOnceAndKeptThroughLaterSteps(): void
    {
        $owner = $this->makeUser('owner', ['ROLE_CLIENT'], $this->company);
        $order = $this->makeOrder($owner, $this->product, 'waiting_for_payment');
        $this->em->flush();
        $this->setAmountSpent($this->company, 100.0);
        $orderId = (int) $order->getId();

        self::assertSame(200, $this->patchStatus($orderId, 'paid', $this->admin)['status']);
        $paidAt = $this->orderRow($orderId)['paid_at'];
        self::assertNotNull($paidAt);
        self::assertSame(0.0, $this->amountSpent($this->company));

        foreach (['ready_for_shipment', 'shipped', 'delivered'] as $next) {
            $r = $this->patchStatus($orderId, $next, $this->admin);
            self::assertSame(200, $r['status'], $next . ': ' . json_encode($r['body']));
            self::assertSame($paidAt, $this->orderRow($orderId)['paid_at'], $next . ': paidAt is not rewritten');
            self::assertSame(0.0, $this->amountSpent($this->company), $next . ': a paid order is not an open payment');
        }

        // Delivered and already paid: registering the payment again credits nothing more.
        $this->setAmountSpent($this->company, 70.0); // an unrelated open order
        $r = $this->patchStatus($orderId, 'paid', $this->admin);
        self::assertSame(200, $r['status'], json_encode($r['body']));
        self::assertSame($paidAt, $this->orderRow($orderId)['paid_at']);
        self::assertSame(70.0, $this->amountSpent($this->company));
    }

    public function testAdminCannotWritePaidAtDirectly(): void
    {
        $owner = $this->makeUser('owner', ['ROLE_CLIENT'], $this->company);
        $order = $this->makeOrder($owner, $this->product, 'new');
        $this->em->flush();
        $this->setAmountSpent($this->company, 100.0);

        $r = $this->request('PATCH', '/api/v1/orders/' . $order->getId(), $this->admin, ['paidAt' => '2020-01-01T00:00:00+00:00']);

        self::assertContains($r['status'], [200, 400, 422], json_encode($r['body']));
        self::assertNull($this->orderRow((int) $order->getId())['paid_at'], 'paidAt only follows the paid status.');
        self::assertSame(100.0, $this->amountSpent($this->company));
    }

    /** @return array{status:int, body:array<mixed>} */
    private function patchStatus(int $orderId, string $status, User $as): array
    {
        $payload = ['status' => $status];
        if ($status === 'canceled') {
            $payload['cancellationReason'] = 'No longer needed';
        }

        return $this->request('PATCH', '/api/v1/orders/' . $orderId, $as, $payload);
    }
}
