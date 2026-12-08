<?php

namespace App\Service;

use Doctrine\DBAL\Connection;

/**
 * client.amount_spent = what each company still owes: items + delivery of its
 * placed orders that are neither paid nor cancelled/reversed. The running
 * debit/credit lives in OrderPriceProcessor; this recomputes it from scratch
 * (legacy import). Same rule as migration Version20261208120000.
 */
final class OpenPayments
{
    private const RECOMPUTE_SQL = <<<'SQL'
UPDATE client c
LEFT JOIN (
    SELECT open_amounts.client_id, SUM(open_amounts.amount) AS open_amount
    FROM (
        SELECT COALESCE(oi.on_behalf_of_client_id, o.on_behalf_of_client_id, u.client_id) AS client_id,
               oi.subtotal AS amount
        FROM order_item oi
        JOIN `order` o ON o.id = oi.order_ref_id
        LEFT JOIN user u ON u.id = o.user_id
        WHERE o.paid_at IS NULL
          AND o.is_draft = 0
          AND o.status NOT IN ('draft', 'canceled', 'reversal')
        UNION ALL
        SELECT COALESCE(o.on_behalf_of_client_id, line_clients.only_client, u.client_id) AS client_id,
               o.delivery_cost AS amount
        FROM `order` o
        LEFT JOIN user u ON u.id = o.user_id
        LEFT JOIN (
            SELECT oi.order_ref_id,
                   CASE WHEN COUNT(DISTINCT COALESCE(oi.on_behalf_of_client_id, -1)) = 1
                        THEN MIN(oi.on_behalf_of_client_id) END AS only_client
            FROM order_item oi
            GROUP BY oi.order_ref_id
        ) line_clients ON line_clients.order_ref_id = o.id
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
