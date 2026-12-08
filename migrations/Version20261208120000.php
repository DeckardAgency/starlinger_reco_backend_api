<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;

/**
 * Reset and invitation tokens are stored as their SHA-256 from now on (the link
 * carries the token itself). Links that are already out keep working: their stored
 * tokens are hashed here. A plain token has 128 hex characters, a hash 64, so a
 * second run changes nothing.
 */
final class Version20261208120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store password reset and invitation tokens as SHA-256';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('UPDATE password_reset_token SET token = SHA2(token, 256) WHERE CHAR_LENGTH(token) = 128');
        $this->addSql('UPDATE user_invitation SET token = SHA2(token, 256) WHERE CHAR_LENGTH(token) = 128');
    }

    public function down(Schema $schema): void
    {
        throw new IrreversibleMigration('A hashed token cannot be turned back into the token.');
    }
}
