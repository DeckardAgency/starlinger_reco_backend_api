<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * An order stores the company it belongs to (order.client_id) and the company of the
 * user who placed it (order.placed_by_client_id). Until now both were read from the
 * placing user's current company, so moving a user moved their order history.
 *
 * Existing orders are filled from what is known today: the customer an agent ordered
 * for (on the order or, the same on every line, on its lines), otherwise the placing
 * user's current company. A user who was already moved
 * before this migration has their orders attributed to the new company; the admin
 * can correct such a row by hand.
 */
final class Version20261209110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Orders keep their company: order.client_id and order.placed_by_client_id, filled for existing orders';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `order` ADD client_id INT DEFAULT NULL, ADD placed_by_client_id INT DEFAULT NULL');
        // The order's company: the customer named on it, else the one customer all its
        // lines are for, else the user's company (Order::assignCompanies, OpenPayments).
        $this->addSql(<<<'SQL'
            UPDATE `order` o
            JOIN `user` u ON u.id = o.user_id
            LEFT JOIN (
                SELECT oi.order_ref_id,
                       CASE WHEN COUNT(DISTINCT COALESCE(oi.on_behalf_of_client_id, -1)) = 1
                            THEN MIN(oi.on_behalf_of_client_id) END AS only_client
                FROM order_item oi
                GROUP BY oi.order_ref_id
            ) line_clients ON line_clients.order_ref_id = o.id
            SET o.client_id = COALESCE(o.on_behalf_of_client_id, line_clients.only_client, u.client_id),
                o.placed_by_client_id = u.client_id
            SQL);
        $this->addSql('ALTER TABLE `order` ADD CONSTRAINT FK_F529939819EB6921 FOREIGN KEY (client_id) REFERENCES client (id)');
        $this->addSql('ALTER TABLE `order` ADD CONSTRAINT FK_F529939881F75B8E FOREIGN KEY (placed_by_client_id) REFERENCES client (id)');
        $this->addSql('CREATE INDEX IDX_F529939819EB6921 ON `order` (client_id)');
        $this->addSql('CREATE INDEX IDX_F529939881F75B8E ON `order` (placed_by_client_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `order` DROP FOREIGN KEY FK_F529939819EB6921');
        $this->addSql('ALTER TABLE `order` DROP FOREIGN KEY FK_F529939881F75B8E');
        $this->addSql('DROP INDEX IDX_F529939819EB6921 ON `order`');
        $this->addSql('DROP INDEX IDX_F529939881F75B8E ON `order`');
        $this->addSql('ALTER TABLE `order` DROP client_id, DROP placed_by_client_id');
    }
}
