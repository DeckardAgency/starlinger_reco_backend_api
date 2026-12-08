<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * When the current send claimed the order. A "sending" claim older than ten minutes
 * is a send that never finished; an admin may then send the order again. Orders
 * already stuck in "sending" have no time and count as stale.
 */
final class Version20261208130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'ERP handoff: order.erp_claimed_at';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `order` ADD erp_claimed_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `order` DROP erp_claimed_at');
    }
}
