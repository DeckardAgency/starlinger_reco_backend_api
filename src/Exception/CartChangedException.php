<?php

namespace App\Exception;

use App\Entity\Order;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * 409: the order, priced now, does not cost what the checkout showed. The customer
 * saw prices from the moment the products went into the cart; placing must not
 * charge anything else. Nothing is created and no budget is debited; the webshop
 * reloads the cart and shows what changed.
 *
 * Body: `detail` (the old shop's text) plus `groups`, one entry per order of the
 * checkout that changed, with what it costs now:
 * `{index, client, expectedTotal, itemsTotal, deliveryCost, total, items: [{productId,
 * partNo, quantity, unitPrice, subtotal}]}`. `total` = itemsTotal + deliveryCost, net,
 * which is what the checkout shows and sends as `expectedTotal`.
 */
final class CartChangedException extends ConflictHttpException implements StructuredProblemInterface
{
    public const MESSAGE = 'Your cart has been changed. Please review it before payment.';

    /** Differences up to half a cent are float noise, not a different price. */
    public const TOLERANCE = 0.005;

    /**
     * @param list<array<string, mixed>> $groups
     */
    public function __construct(private readonly array $groups)
    {
        parent::__construct(self::MESSAGE);
    }

    /**
     * The total the checkout shows for an order: its net lines (each rounded to cents,
     * see OrderItem) plus the net delivery charge.
     */
    public static function shownTotal(Order $order): float
    {
        return round(self::itemsTotal($order) + (float) ($order->getDeliveryCost() ?? 0), 2);
    }

    /** The changed order as priced now, against the total the customer was shown. */
    public static function forOrder(Order $order, float $expectedTotal): self
    {
        $items = [];
        foreach ($order->getItems() as $item) {
            $items[] = [
                'productId' => $item->getProduct()?->getId(),
                'partNo' => $item->getProduct()?->getPartNo(),
                'quantity' => $item->getQuantity(),
                'unitPrice' => $item->getUnitPrice(),
                'subtotal' => $item->getSubtotal(),
            ];
        }
        $client = $order->getClient();

        return new self([[
            'client' => $client !== null ? ['id' => $client->getId(), 'name' => $client->getName()] : null,
            'expectedTotal' => round($expectedTotal, 2),
            'itemsTotal' => self::itemsTotal($order),
            'deliveryCost' => $order->getDeliveryCost(),
            'total' => self::shownTotal($order),
            'items' => $items,
        ]]);
    }

    /**
     * Several orders of one checkout in one answer.
     *
     * @param array<int, self> $byGroupIndex the exception of each changed group, keyed by its index in the payload
     */
    public static function forGroups(array $byGroupIndex): self
    {
        $groups = [];
        foreach ($byGroupIndex as $index => $exception) {
            foreach ($exception->groups as $group) {
                $groups[] = ['index' => $index] + $group;
            }
        }

        return new self($groups);
    }

    /** @return list<array<string, mixed>> */
    public function getGroups(): array
    {
        return $this->groups;
    }

    public function getProblemExtensions(): array
    {
        return ['groups' => $this->groups];
    }

    private static function itemsTotal(Order $order): float
    {
        $total = 0.0;
        foreach ($order->getItems() as $item) {
            $total += (float) $item->getSubtotal();
        }

        return round($total, 2);
    }
}
