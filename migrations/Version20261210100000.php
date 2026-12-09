<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * One order per cart: order.cart_key holds the webshop cart an order was placed from.
 * The checkout looks up a user's orders by it (index on user_id, cart_key) and returns
 * them instead of placing the same cart twice. Existing orders keep NULL.
 */
final class Version20261210100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'One order per cart: order.cart_key with an index on (user_id, cart_key)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `order` ADD cart_key VARCHAR(36) DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_order_user_cart_key ON `order` (user_id, cart_key)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_order_user_cart_key ON `order`');
        $this->addSql('ALTER TABLE `order` DROP cart_key');
    }
}
