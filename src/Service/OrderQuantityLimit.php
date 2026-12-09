<?php

namespace App\Service;

use App\Entity\Client;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Repository\OrderItemRepository;

/**
 * The old shop's order limit (StarlingerCrmProcessManager::validateQuoteItemQty):
 * a product's quoteItemLimit is the most one company may order of it within
 * 14 days, counting every placed order of that company except cancelled and
 * reversed ones. One cart line can never exceed the limit either.
 *
 * Product decision, 7 Dec 2026: same as the old shop. Every live product in
 * production has a limit (most of them 1 or 2).
 */
final class OrderQuantityLimit
{
    public const WINDOW_DAYS = 14;

    public function __construct(private readonly OrderItemRepository $orderItems)
    {
    }

    public function windowStart(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('-' . self::WINDOW_DAYS . ' days');
    }

    /**
     * What the company ordered within the window.
     *
     * @param int[]|null $productIds null: every product
     * @return array<int, int> product id => quantity
     */
    public function orderedInWindow(Client $client, ?array $productIds = null, ?int $excludeOrderId = null): array
    {
        if ($client->getId() === null) {
            return [];
        }

        return $this->orderItems->orderedQuantitiesSince((int) $client->getId(), $productIds, $this->windowStart(), $excludeOrderId);
    }

    /**
     * The lines of an order being placed that would take a company past a
     * product's limit, with the message to show.
     *
     * @return list<array{index: int, quantity: int, message: string}>
     */
    public function violations(Order $order): array
    {
        // Sum the order's own lines per company and product (one cart may hold a
        // product for several managed customers).
        $groups = [];
        foreach ($order->getItems()->getValues() as $index => $item) {
            /** @var OrderItem $item */
            $product = $item->getProduct();
            // The line's customer, else the order's company (Order::$client).
            $client = $item->getOnBehalfOfClient() ?? $order->getClient();
            $limit = $product?->getQuoteItemLimit();
            if ($product === null || $client === null || $client->getId() === null || $limit === null || $limit <= 0) {
                continue;
            }
            $key = $client->getId() . ':' . $product->getId();
            $groups[$key] ??= ['client' => $client, 'product' => $product, 'limit' => (int) $limit, 'index' => $index, 'quantity' => 0];
            $groups[$key]['quantity'] += $item->getQuantity();
        }

        $byClient = [];
        foreach ($groups as $group) {
            $byClient[$group['client']->getId()]['client'] = $group['client'];
            $byClient[$group['client']->getId()]['products'][] = (int) $group['product']->getId();
        }
        $ordered = [];
        foreach ($byClient as $clientId => $entry) {
            $ordered[$clientId] = $this->orderedInWindow($entry['client'], $entry['products'], $order->getId());
        }

        $violations = [];
        foreach ($groups as $group) {
            $already = $ordered[$group['client']->getId()][(int) $group['product']->getId()] ?? 0;
            if ($already + $group['quantity'] <= $group['limit']) {
                continue;
            }
            $violations[] = [
                'index' => $group['index'],
                'quantity' => $group['quantity'],
                'message' => sprintf(
                    'The maximum order quantity for %s is %d per company within %d days. %d have been ordered in that time, so %d more can be ordered now.',
                    $group['product']->getPartNo() ?: $group['product']->getName(),
                    $group['limit'],
                    self::WINDOW_DAYS,
                    $already,
                    max(0, $group['limit'] - $already),
                ),
            ];
        }

        return $violations;
    }
}
