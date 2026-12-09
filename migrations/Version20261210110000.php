<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * product.search_text: more words the shop search looks in. The old shop searched
 * the product's meta description as well as its name and description; the import
 * fills this column with the English meta description. Empty until the next import.
 */
final class Version20261210110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Products get search_text: the old shop\'s meta description, searched by the shop search';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE product ADD search_text LONGTEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE product DROP search_text');
    }
}
