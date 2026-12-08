<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Open payments include the delivery charge (product decision, 8 Dec 2026: the
 * old shop counts items + delivery against the purchase limit).
 *
 * New orders are debited with items + delivery from now on, and a payment or
 * cancellation credits the same. Recompute every company's amount_spent with
 * that rule so the orders already open are credited back exactly as counted.
 * The delivery charge belongs to the order's company: the customer named on the
 * order, else the one customer all lines are for, else the user's own company
 * (OrderPriceProcessor::resolveClientAmounts).
 */
final class Version20261208120000 extends AbstractMigration
{
    public const RECOMPUTE_OPEN_PAYMENTS_SQL = <<<'SQL'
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

    public function getDescription(): string
    {
        return 'Open payments (client.amount_spent) include the delivery charge of open orders';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(self::RECOMPUTE_OPEN_PAYMENTS_SQL);
    }

    public function down(Schema $schema): void
    {
        // Back to items only, the rule of Version20261115120000.
        $this->addSql(<<<'SQL'
UPDATE client c
LEFT JOIN (
    SELECT COALESCE(oi.on_behalf_of_client_id, o.on_behalf_of_client_id, u.client_id) AS client_id,
           SUM(oi.subtotal) AS open_amount
    FROM order_item oi
    JOIN `order` o ON o.id = oi.order_ref_id
    LEFT JOIN user u ON u.id = o.user_id
    WHERE o.paid_at IS NULL
      AND o.is_draft = 0
      AND o.status NOT IN ('draft', 'canceled', 'reversal')
    GROUP BY COALESCE(oi.on_behalf_of_client_id, o.on_behalf_of_client_id, u.client_id)
) open_orders ON open_orders.client_id = c.id
SET c.amount_spent = COALESCE(open_orders.open_amount, 0)
SQL);
    }
}
