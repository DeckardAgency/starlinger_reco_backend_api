<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Brings the join table of agent companies to the mapped schema on databases whose
 * table was not created by a migration.
 *
 * The mapping (Client::$managedClients) and the baseline delete the links of a
 * company with the company (ON DELETE CASCADE). A database built from the mapping
 * before it said so (the grafit test server: schema created in July 2026, migrations
 * only marked as executed) has both foreign keys without it; deleting a company that
 * is an agent or is managed by one then fails on the foreign key.
 *
 * A database built by the baseline has both already; then nothing is changed.
 */
final class Version20261213140000 extends AbstractMigration
{
    private const TABLE = 'client_agent_managed_clients';
    /** Foreign key name => its column. */
    private const FOREIGN_KEYS = [
        'FK_B5A1BB5DEEBFEF65' => 'agent_client_id',
        'FK_B5A1BB5D1583A890' => 'managed_client_id',
    ];

    public function getDescription(): string
    {
        return 'Links of agent companies are deleted with the company (foreign keys as mapped)';
    }

    public function up(Schema $schema): void
    {
        foreach (self::FOREIGN_KEYS as $name => $column) {
            $rule = $this->connection->fetchOne(
                'SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?',
                [self::TABLE, $name]
            );
            $this->abortIf(
                $rule === false,
                sprintf('The foreign key %s of %s does not exist. Compare the table with the mapping (doctrine:schema:validate) first, then run this again.', $name, self::TABLE)
            );
            if ($rule === 'CASCADE') {
                continue;
            }

            $this->addSql(sprintf('ALTER TABLE %s DROP FOREIGN KEY %s', self::TABLE, $name));
            $this->addSql(sprintf(
                'ALTER TABLE %s ADD CONSTRAINT %s FOREIGN KEY (%s) REFERENCES client (id) ON DELETE CASCADE',
                self::TABLE,
                $name,
                $column
            ));
        }

        if ($this->getSql() === []) {
            $this->write('Both foreign keys already delete with the company; nothing to change.');
        }
    }

    public function down(Schema $schema): void
    {
        // A database built by the baseline had the cascade from the start; undoing it
        // would leave it unlike the mapping.
        $this->throwIrreversibleMigrationException('The foreign key rule is kept.');
    }
}
