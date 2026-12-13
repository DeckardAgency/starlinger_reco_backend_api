<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * user.phone_number holds a phone as written, with spaces and separators: the old shop's
 * contacts have up to 17 characters, which the import now takes over for their logins.
 * 50, like address.phone and warehouse.phone.
 */
final class Version20261213110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'user.phone_number up to 50 characters, like the other phone columns';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `user` MODIFY phone_number VARCHAR(50) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('UPDATE `user` SET phone_number = LEFT(phone_number, 15) WHERE CHAR_LENGTH(phone_number) > 15');
        $this->addSql('ALTER TABLE `user` MODIFY phone_number VARCHAR(15) DEFAULT NULL');
    }
}
