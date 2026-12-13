<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * client.vat_exempt: the company pays no VAT (the old shop's tax type "PDV0", 0 %), so
 * its orders carry 0 % on every line and on the delivery charge. The import sets it from
 * the old shop; every other company pays the shop's VAT_PERCENT as before.
 */
final class Version20261213120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Companies get vat_exempt: no VAT on their orders';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE client ADD vat_exempt TINYINT(1) DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE client DROP vat_exempt');
    }
}
