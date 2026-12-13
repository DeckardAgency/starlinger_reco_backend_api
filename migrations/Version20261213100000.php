<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * client.code (the abas customer number) may be empty: companies of the old shop without
 * one are imported without it instead of an invented "ACC-<id>", so the ERP handoff keeps
 * refusing their orders. Empty is NULL; the unique index allows many NULLs.
 */
final class Version20261213100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'client.code may be NULL: a company without an abas customer number';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE client MODIFY code VARCHAR(50) DEFAULT NULL');
        $this->addSql("UPDATE client SET code = NULL WHERE TRIM(code) = ''");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE client SET code = CONCAT('ACC-', id) WHERE code IS NULL");
        $this->addSql('ALTER TABLE client MODIFY code VARCHAR(50) NOT NULL');
    }
}
