<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Client;
use App\Entity\Order;
use App\Entity\Product;
use App\Service\OpenPayments;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * amount_spent recomputed from scratch (legacy import, migration Version20261208150000):
 * items + delivery of every placed order that is neither paid nor cancelled.
 */
final class OpenPaymentsTest extends WebTestCase
{
    use OrderLifecycleFixtures;

    private Client $company;
    private Client $customer;
    private Client $agentCompany;
    private Product $product;

    protected function setUp(): void
    {
        $this->bootFixtures('opr');

        $this->company = $this->makeClient('CO', '1000.00', '999.00');
        $this->customer = $this->makeClient('CU', '1000.00', '999.00');
        $this->agentCompany = $this->makeClient('AG', null, '999.00');
        $this->product = $this->makeProduct('P', 100.0);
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

    public function testOpenPaymentsAreItemsPlusDeliveryOfUnpaidOpenOrders(): void
    {
        $this->makeOpenAndClosedOrders();

        self::getContainer()->get(OpenPayments::class)->recompute($this->em->getConnection());

        self::assertSame(130.0, $this->amountSpent($this->company), '100.00 items + 30.00 delivery of the one open order');
        self::assertSame(120.0, $this->amountSpent($this->customer));
        self::assertSame(0.0, $this->amountSpent($this->agentCompany), 'The agent company owes nothing itself.');
    }

    /**
     * The migration ran before orders stored their company and derives it from the
     * order's lines and user; the service reads the stored company. For orders whose
     * user was not moved both give the same open payments.
     */
    public function testTheMigrationGivesTheSameOpenPaymentsAsTheService(): void
    {
        $this->makeOpenAndClosedOrders();
        require_once dirname(__DIR__, 2) . '/migrations/Version20261208150000.php';

        $this->em->getConnection()->executeStatement(\DoctrineMigrations\Version20261208150000::RECOMPUTE_OPEN_PAYMENTS_SQL);

        self::assertSame(130.0, $this->amountSpent($this->company));
        self::assertSame(120.0, $this->amountSpent($this->customer));
        self::assertSame(0.0, $this->amountSpent($this->agentCompany));
    }

    private function makeOpenAndClosedOrders(): void
    {
        $buyer = $this->makeUser('buyer', ['ROLE_CLIENT'], $this->company);
        $agent = $this->makeUser('agent', ['ROLE_CLIENT'], $this->agentCompany);
        $this->em->flush();

        $this->placed($this->makeOrder($buyer, $this->product, Order::STATUS_NEW), 30.0);
        $this->placed($this->makeOrder($buyer, $this->product, Order::STATUS_DELIVERED, 1, true), 25.0);
        $this->placed($this->makeOrder($buyer, $this->product, Order::STATUS_CANCELED), 25.0);
        // An agent's order for its customer: items and delivery are the customer's.
        $this->placed($this->makeOrder($agent, $this->product, Order::STATUS_IN_PROCESS, 1, false, $this->customer), 20.0);
        // A draft is not an order yet.
        $this->makeOrder($buyer, $this->product, Order::STATUS_DRAFT);
        $this->em->flush();
    }

    private function placed(Order $order, float $deliveryCost): void
    {
        $this->em->flush();
        $this->em->getConnection()->executeStatement(
            'UPDATE `order` SET is_draft = 0, delivery_cost = :d WHERE id = :id',
            ['d' => $deliveryCost, 'id' => $order->getId()]
        );
    }
}
