<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Brings databases built by the old migrations to the mapped schema (audit finding
 * B10-03):
 *
 * - user.username doubles as a login name but had no unique index, so uniqueness
 *   rested on a check before insert, and two equal usernames made the login lookup
 *   fail for both accounts. Empty usernames are stored as NULL first (as
 *   User::setUsername() does). If two accounts still share a username, the migration
 *   stops and changes nothing: resolve them first (README, "Database migrations").
 * - order_item's index on on_behalf_of_client_id carries the name the mapping expects.
 *
 * A database built by the baseline has both already; then nothing is changed.
 */
final class Version20261208140000 extends AbstractMigration
{
    private const USERNAME_INDEX = 'UNIQ_8D93D649F85E0677';
    private const OLD_ITEM_INDEX = 'IDX_ORDER_ITEM_OBOC';
    private const ITEM_INDEX = 'IDX_52EA1F093984F347';

    public function getDescription(): string
    {
        return 'Unique index on user.username; order_item index name as mapped';
    }

    public function up(Schema $schema): void
    {
        $schemaManager = $this->connection->createSchemaManager();

        if (!$this->hasIndex($schemaManager->listTableIndexes('user'), self::USERNAME_INDEX)) {
            $shared = (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM (SELECT username FROM `user` WHERE username IS NOT NULL AND TRIM(username) <> '' GROUP BY username HAVING COUNT(*) > 1) AS shared"
            );
            $this->abortIf(
                $shared > 0,
                sprintf('%d username(s) are used by more than one account. Make them unique first (README, "Database migrations"), then run this again.', $shared)
            );

            $this->addSql("UPDATE `user` SET username = NULL WHERE TRIM(username) = ''");
            $this->addSql(sprintf('CREATE UNIQUE INDEX %s ON `user` (username)', self::USERNAME_INDEX));
        }

        if ($this->hasIndex($schemaManager->listTableIndexes('order_item'), self::OLD_ITEM_INDEX)) {
            $this->addSql(sprintf('ALTER TABLE order_item RENAME INDEX %s TO %s', self::OLD_ITEM_INDEX, self::ITEM_INDEX));
        }

        if ($this->getSql() === []) {
            $this->write('The schema already has both; nothing to change.');
        }
    }

    public function down(Schema $schema): void
    {
        // A database built by the baseline had both from the start; undoing them would
        // leave it unlike the mapping.
        $this->throwIrreversibleMigrationException('The index fixes are kept.');
    }

    /** @param array<string, \Doctrine\DBAL\Schema\Index> $indexes */
    private function hasIndex(array $indexes, string $name): bool
    {
        foreach ($indexes as $index) {
            if (strcasecmp($index->getName(), $name) === 0) {
                return true;
            }
        }

        return false;
    }
}
