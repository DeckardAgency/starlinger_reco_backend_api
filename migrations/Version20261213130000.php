<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * client.order_confirmation_cc / order_confirmation_bcc: e-mail addresses that get a copy
 * of every order confirmation of the company, as in the old shop (CC: its contacts flagged
 * "order confirmation CC"; BCC: their support person). Set by administrators; the import
 * fills them from the old shop. Existing companies start with empty lists.
 */
final class Version20261213130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Companies get order_confirmation_cc and order_confirmation_bcc: copies of their order confirmations';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE client ADD order_confirmation_cc JSON DEFAULT NULL, ADD order_confirmation_bcc JSON DEFAULT NULL');
        $this->addSql("UPDATE client SET order_confirmation_cc = JSON_ARRAY(), order_confirmation_bcc = JSON_ARRAY()");
        $this->addSql('ALTER TABLE client MODIFY order_confirmation_cc JSON NOT NULL, MODIFY order_confirmation_bcc JSON NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE client DROP order_confirmation_cc, DROP order_confirmation_bcc');
    }
}
