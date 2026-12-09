<?php

namespace App\Service;

use App\Entity\Order;

/**
 * The shop's one VAT rate (owner's decision, 9 Dec 2026): Austria's standard rate,
 * VAT_PERCENT (default 20), on every order line and on the delivery charge, whatever
 * the delivery country. The old shop stored 20 % on its lines and 25 % on delivery;
 * the 25 % was the default of its Croatian software, not an Austrian rate.
 *
 * Customers and abas see net amounts only. The VAT is recorded for the admin: per
 * line (taxPercent, taxAmount) and per order (totalTax = lines + delivery charge).
 */
final class Vat
{
    public function __construct(private readonly float $percent)
    {
    }

    public function percent(): float
    {
        return $this->percent;
    }

    /** Puts the rate on every line of an order that is being priced. */
    public function taxLines(Order $order): void
    {
        foreach ($order->getItems() as $item) {
            $item->setTaxPercent($this->percent);
        }
    }

    /**
     * totalTax = the VAT of the lines + round(delivery charge x rate / 100, 2). Run when
     * the delivery charge is fixed; the lines keep the VAT they were priced with.
     */
    public function updateTotalTax(Order $order): void
    {
        $tax = round(($order->getDeliveryCost() ?? 0.0) * $this->percent / 100, 2);
        foreach ($order->getItems() as $item) {
            $tax += $item->getTaxAmount();
        }

        // Sums of cent amounts are rounded again: float addition drifts.
        $order->setTotalTax(round($tax, 2));
    }
}
