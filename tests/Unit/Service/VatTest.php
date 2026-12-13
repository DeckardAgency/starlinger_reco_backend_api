<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\Client;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\User;
use App\Service\Vat;
use PHPUnit\Framework\TestCase;

/** The shop's rate, except for a company that pays no VAT (the old shop's 0 % tax type). */
final class VatTest extends TestCase
{
    public function testACompanyThatPaysNoVatGetsZeroOnItsLinesAndItsDelivery(): void
    {
        $order = $this->order((new Client())->setVatExempt(true), 100.0, 40.0);

        (new Vat(20.0))->taxLines($order);
        (new Vat(20.0))->updateTotalTax($order);

        self::assertSame(0.0, $order->getItems()->first()->getTaxPercent());
        self::assertSame(0.0, $order->getTotalTax());
    }

    public function testEveryOtherCompanyPaysTheShopsRate(): void
    {
        $order = $this->order(new Client(), 100.0, 40.0);

        (new Vat(20.0))->taxLines($order);
        (new Vat(20.0))->updateTotalTax($order);

        self::assertSame(20.0, $order->getItems()->first()->getTaxPercent());
        self::assertSame(28.0, $order->getTotalTax(), '20 % of the line and of the delivery charge');
    }

    /** An agent's line names the customer it is for: that customer's rate, as its price. */
    public function testALineForAnotherCompanyGetsThatCompanysRate(): void
    {
        $order = $this->order(new Client(), 100.0, null);
        $forExempt = (new OrderItem())->setQuantity(1)->setUnitPrice(50.0)->setOnBehalfOfClient((new Client())->setVatExempt(true));
        $order->addItem($forExempt);

        (new Vat(20.0))->taxLines($order);

        self::assertSame([20.0, 0.0], array_map(static fn (OrderItem $item): float => $item->getTaxPercent(), $order->getItems()->toArray()));
    }

    private function order(Client $company, float $linePrice, ?float $delivery): Order
    {
        $order = (new Order())->setUser((new User())->setClient($company))->setDeliveryCost($delivery);
        $order->addItem((new OrderItem())->setQuantity(1)->setUnitPrice($linePrice));

        return $order->assignCompanies();
    }
}
