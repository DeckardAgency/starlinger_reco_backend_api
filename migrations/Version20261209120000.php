<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A placed order keeps its delivery address: the country (order.shipping_country_id,
 * for tax and the delivery charge) and the address fields
 * (order.shipping_address_snapshot, for the DHL booking). Until now both were read
 * from the live address row, which the customer can change or delete.
 *
 * Existing placed orders are filled from their address row as it is today.
 */
final class Version20261209120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Placed orders keep their delivery address: order.shipping_country_id and order.shipping_address_snapshot';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `order` ADD shipping_country_id INT DEFAULT NULL, ADD shipping_address_snapshot JSON DEFAULT NULL');
        $this->addSql(<<<'SQL'
            UPDATE `order` o
            JOIN address a ON a.id = o.shipping_address_id
            LEFT JOIN country c ON c.id = a.country_id
            SET o.shipping_country_id = a.country_id,
                o.shipping_address_snapshot = JSON_OBJECT(
                    'addressId', a.id, 'name', a.name, 'street', a.street, 'postalCode', a.postal_code,
                    'city', a.city, 'countryCode', c.code, 'countryName', c.name, 'email', a.email, 'phone', a.phone
                )
            WHERE o.is_draft = 0
            SQL);
        $this->addSql('ALTER TABLE `order` ADD CONSTRAINT FK_F529939841D46E2E FOREIGN KEY (shipping_country_id) REFERENCES country (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_F529939841D46E2E ON `order` (shipping_country_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `order` DROP FOREIGN KEY FK_F529939841D46E2E');
        $this->addSql('DROP INDEX IDX_F529939841D46E2E ON `order`');
        $this->addSql('ALTER TABLE `order` DROP shipping_country_id, DROP shipping_address_snapshot');
    }
}
