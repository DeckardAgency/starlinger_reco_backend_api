<?php

declare(strict_types=1);

namespace App\Tests\Functional;

/**
 * The order's shipping address text is composed from the chosen address after the
 * request was validated. A composed text longer than the column must be refused
 * before the purchase limit is debited: it used to debit the budget and then fail
 * the insert with a 500, once per retry.
 */
final class OrderAddressLengthApiTest extends IsolationTestCase
{
    protected static function prefix(): string
    {
        return 'addr-len';
    }

    public function testATooLongComposedAddressIsRefusedBeforeTheBudgetIsDebited(): void
    {
        $this->clientA->setPurchaseLimit('100000.00')->setAmountSpent('0.00');
        $this->product->setIsActive(true)->setInStock(true);
        // Every part is within its own limit; together with the country they are not.
        $long = $this->makeAddress($this->clientA, str_repeat('Long Street ', 16))
            ->setCity(str_repeat('Long City ', 9))
            ->setPostalCode('12345');
        $this->em->flush();

        $answer = $this->place($long->getId());

        self::assertSame(422, $answer['status'], json_encode($answer['body']));
        self::assertContains('shippingAddress', array_column($answer['body']['violations'] ?? [], 'propertyPath'));
        self::assertSame(0.0, $this->spent(), 'nothing is debited for an order that is not stored');
        self::assertSame(0, $this->ordersOfUserA());

        // Control: an ordinary address places the order and debits the budget.
        $ok = $this->place($this->addressA->getId());
        self::assertSame(201, $ok['status'], json_encode($ok['body']));
        self::assertGreaterThan(0.0, $this->spent());
        self::assertSame(1, $this->ordersOfUserA());
    }

    /** @return array{status:int, body:array<mixed>, raw:string} */
    private function place(?int $addressId): array
    {
        return $this->request('POST', '/api/v1/orders', $this->userA, [
            'isDraft' => false,
            'shippingAddressId' => $addressId,
            'items' => [['product' => $this->iri('products', $this->product), 'quantity' => 1]],
        ] + $this->placementTypes($this->em));
    }

    private function spent(): float
    {
        return (float) $this->dbValue('SELECT amount_spent FROM client WHERE id = :id', ['id' => $this->clientA->getId()]);
    }

    private function ordersOfUserA(): int
    {
        return (int) $this->dbValue('SELECT COUNT(*) FROM `order` WHERE user_id = :u', ['u' => $this->userA->getId()]);
    }
}
