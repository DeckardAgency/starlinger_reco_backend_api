<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Columns for the third-party integration, filled from the legacy database:
 *
 *  - order.erp_reference / erp_sent_at: legacy order_entity.remote_code / date_sent_to_erp
 *    (the ERP-side order reference)
 *  - order.currency / currency_rate: legacy order_entity.currency_id / currency_rate
 *  - order.customer_reference: the "internal reference" the customer types at checkout
 *  - product.in_stock: availability flag for the integration. The legacy database has a
 *    stock schema but no data, so this defaults to true until an ERP feed maintains it.
 *
 * All additions are nullable or defaulted, so existing rows are unaffected.
 */
final class Version20261009120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Order ERP/customer reference + currency, product in_stock flag (integration prerequisites)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE `order`
            ADD erp_reference VARCHAR(100) DEFAULT NULL,
            ADD erp_sent_at DATETIME DEFAULT NULL,
            ADD customer_reference VARCHAR(100) DEFAULT NULL,
            ADD currency VARCHAR(3) NOT NULL DEFAULT 'EUR',
            ADD currency_rate DOUBLE PRECISION NOT NULL DEFAULT 1");
        $this->addSql('ALTER TABLE product ADD in_stock TINYINT(1) NOT NULL DEFAULT 1');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `order` DROP erp_reference, DROP erp_sent_at, DROP customer_reference, DROP currency, DROP currency_rate');
        $this->addSql('ALTER TABLE product DROP in_stock');
    }
}
