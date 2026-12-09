<?php

namespace App\Service;

use Doctrine\DBAL\Connection;

/**
 * client.amount_spent = what each company still owes: items + delivery of its
 * placed orders that are neither paid nor cancelled/reversed. The running
 * debit/credit lives in OrderPriceProcessor; this recomputes it from scratch
 * (legacy import). Same rule as migration Version20261208150000, which ran before
 * orders stored their company; this reads the stored company (Order::$client).
 */
final class OpenPayments
{
    private const RECOMPUTE_SQL = <<<'SQL'
UPDATE client c
LEFT JOIN (
    SELECT open_amounts.client_id, SUM(open_amounts.amount) AS open_amount
    FROM (
        SELECT COALESCE(oi.on_behalf_of_client_id, o.client_id) AS client_id,
               oi.subtotal AS amount
        FROM order_item oi
        JOIN `order` o ON o.id = oi.order_ref_id
        WHERE o.paid_at IS NULL
          AND o.is_draft = 0
          AND o.status NOT IN ('draft', 'canceled', 'reversal')
        UNION ALL
        SELECT o.client_id AS client_id,
               o.delivery_cost AS amount
        FROM `order` o
        WHERE o.delivery_cost > 0
          AND o.paid_at IS NULL
          AND o.is_draft = 0
          AND o.status NOT IN ('draft', 'canceled', 'reversal')
    ) open_amounts
    GROUP BY open_amounts.client_id
) open_orders ON open_orders.client_id = c.id
SET c.amount_spent = COALESCE(open_orders.open_amount, 0)
SQL;

    public function recompute(Connection $connection): void
    {
        $connection->executeStatement(self::RECOMPUTE_SQL);
    }
}
