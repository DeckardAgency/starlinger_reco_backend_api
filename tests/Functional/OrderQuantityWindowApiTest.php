<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Client;
use App\Entity\Order;
use App\Entity\Product;
use App\Entity\User;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The old shop's order limit (StarlingerCrmProcessManager::validateQuoteItemQty):
 * a product's quoteItemLimit is the most one company may order within 14 days,
 * counting every placed order of the company except cancelled and reversed ones.
 */
final class OrderQuantityWindowApiTest extends WebTestCase
{
    use OrderLifecycleFixtures;

    private Client $company;
    private Client $other;
    private User $customer;
    private User $colleague;
    private User $stranger;
    private User $admin;
    private Product $limited;

    protected function setUp(): void
    {
        $this->bootFixtures('oqw');

        $this->company = $this->makeClient('CO');
        $this->other = $this->makeClient('OT');
        $this->customer = $this->makeUser('customer', ['ROLE_CLIENT'], $this->company);
        $this->colleague = $this->makeUser('colleague', ['ROLE_CLIENT'], $this->company);
        $this->stranger = $this->makeUser('stranger', ['ROLE_CLIENT'], $this->other);
        $this->admin = $this->makeUser('admin', ['ROLE_ADMIN'], null);
        $this->limited = $this->makeProduct('LIMIT', 10.0)->setQuoteItemLimit(2);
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

    public function testWhatTheCompanyOrderedWithinFourteenDaysCountsAgainstTheLimit(): void
    {
        $this->placedOrder($this->customer, 2, '-5 days');

        $again = $this->order($this->customer, 1);

        self::assertSame(422, $again['status'], json_encode($again['body']));
        self::assertSame(['items[0].quantity'], array_column($again['body']['violations'] ?? [], 'propertyPath'));
        self::assertStringContainsString('2 have been ordered in that time, so 0 more can be ordered now', $again['body']['violations'][0]['message']);
    }

    public function testTheRestOfTheLimitCanStillBeOrdered(): void
    {
        $this->placedOrder($this->customer, 1, '-5 days');

        self::assertSame(422, $this->order($this->customer, 2)['status'], 'One ordered + two more is over the limit of 2.');
        self::assertSame(201, $this->order($this->customer, 1)['status'], 'One more fits.');
    }

    public function testOrdersOlderThanFourteenDaysNoLongerCount(): void
    {
        $this->placedOrder($this->customer, 2, '-15 days');

        $r = $this->order($this->customer, 2);

        self::assertSame(201, $r['status'], json_encode($r['body']));
    }

    public function testCancelledAndReversedOrdersDoNotCount(): void
    {
        $this->placedOrder($this->customer, 2, '-2 days', Order::STATUS_CANCELED);
        $this->placedOrder($this->customer, 2, '-2 days', Order::STATUS_REVERSAL);

        self::assertSame(201, $this->order($this->customer, 2)['status']);
    }

    public function testDeliveredOrdersStillCount(): void
    {
        $this->placedOrder($this->customer, 2, '-3 days', Order::STATUS_DELIVERED);

        self::assertSame(422, $this->order($this->customer, 1)['status']);
    }

    public function testTheLimitIsPerCompanyNotPerUser(): void
    {
        $this->placedOrder($this->colleague, 2, '-1 day');

        self::assertSame(422, $this->order($this->customer, 1)['status'], 'A colleague used up the company limit.');
        self::assertSame(201, $this->order($this->stranger, 2)['status'], 'Another company has its own limit.');
    }

    public function testStaffOrdersAreNotLimited(): void
    {
        $this->placedOrder($this->customer, 2, '-1 day');

        $r = $this->request('POST', '/api/v1/orders', $this->admin, [
            'isDraft' => false,
            'user' => '/api/v1/users/' . $this->customer->getId(),
            'items' => [['product' => $this->iri($this->limited), 'quantity' => 2]],
        ]);

        self::assertSame(201, $r['status'], json_encode($r['body']));
    }

    public function testADraftSubmittedLaterIsDatedAtSubmission(): void
    {
        $draft = $this->request('POST', '/api/v1/orders', $this->customer, [
            'isDraft' => true,
            'items' => [['product' => $this->iri($this->limited), 'quantity' => 2]],
        ] + $this->placement($this->em, $this->attached($this->customer)->getClient()));
        self::assertSame(201, $draft['status'], json_encode($draft['body']));
        $this->em->getConnection()->executeStatement(
            'UPDATE `order` SET created_at = :d WHERE id = :id',
            ['d' => (new \DateTime('-20 days'))->format('Y-m-d H:i:s'), 'id' => $draft['body']['id']]
        );

        $submitted = $this->request('PATCH', '/api/v1/orders/' . $draft['body']['id'], $this->customer, ['isDraft' => false]);
        self::assertSame(200, $submitted['status'], json_encode($submitted['body']));

        $createdAt = new \DateTime((string) $this->orderRow((int) $draft['body']['id'])['created_at']);
        self::assertGreaterThan(new \DateTime('-1 hour'), $createdAt, 'Placed now, so it counts for the next 14 days.');
        self::assertSame(422, $this->order($this->customer, 1)['status']);
    }

    public function testTheWebshopCanAskWhatTheCompanyOrderedInTheWindow(): void
    {
        $this->placedOrder($this->colleague, 1, '-2 days');
        $this->placedOrder($this->customer, 1, '-20 days');

        $r = $this->request('GET', '/api/v1/order-limits', $this->customer);

        self::assertSame(200, $r['status'], json_encode($r['body']));
        self::assertSame(14, $r['body']['windowDays']);
        self::assertSame([(string) $this->limited->getId() => 1], $r['body']['ordered']);
    }

    public function testACustomerCannotAskAboutAnotherCompany(): void
    {
        $r = $this->request('GET', '/api/v1/order-limits?clientId=' . $this->other->getId(), $this->customer);

        self::assertSame(403, $r['status'], json_encode($r['body']));
    }

    /** @return array{status:int, body:array<mixed>} */
    private function order(User $as, int $quantity): array
    {
        $company = $this->attached($as)->getClient();

        return $this->request('POST', '/api/v1/orders', $as, [
            'isDraft' => false,
            'items' => [['product' => $this->iri($this->limited), 'quantity' => $quantity]],
        ] + ($company !== null ? $this->placement($this->em, $company) : []));
    }

    private function placedOrder(User $owner, int $quantity, string $placed, string $status = Order::STATUS_NEW): void
    {
        $order = $this->makeOrder($owner, $this->limited, $status, $quantity);
        $this->em->flush();
        $this->em->getConnection()->executeStatement(
            'UPDATE `order` SET created_at = :d, is_draft = 0 WHERE id = :id',
            ['d' => (new \DateTime($placed))->format('Y-m-d H:i:s'), 'id' => $order->getId()]
        );
    }
}
