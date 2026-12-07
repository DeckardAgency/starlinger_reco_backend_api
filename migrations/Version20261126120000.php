<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * ERP middleware handoff (Nov 2026): the order's state towards abas, the
 * delivery charge sent as the delivery line, a log of every middleware
 * message, and stored order documents (abas order confirmation PDFs).
 */
final class Version20261126120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'ERP middleware: order ERP state + delivery_cost, erp_log, order_document';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `order` ADD erp_status VARCHAR(20) DEFAULT NULL, ADD erp_attempts INT DEFAULT 0 NOT NULL, ADD erp_error LONGTEXT DEFAULT NULL, ADD abas_reference VARCHAR(100) DEFAULT NULL, ADD erp_result_at DATETIME DEFAULT NULL, ADD erp_confirmed_at DATETIME DEFAULT NULL, ADD delivery_cost DOUBLE PRECISION DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_order_erp_status ON `order` (erp_status)');
        $this->addSql('CREATE INDEX idx_order_erp_reference ON `order` (erp_reference)');

        $this->addSql('CREATE TABLE erp_log (id INT AUTO_INCREMENT NOT NULL, order_id INT DEFAULT NULL, direction VARCHAR(3) NOT NULL, kind VARCHAR(30) NOT NULL, payload LONGTEXT DEFAULT NULL, response LONGTEXT DEFAULT NULL, http_status SMALLINT DEFAULT NULL, error LONGTEXT DEFAULT NULL, created_at DATETIME NOT NULL, INDEX idx_erp_log_order (order_id), INDEX idx_erp_log_created_at (created_at), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE erp_log ADD CONSTRAINT FK_ERP_LOG_ORDER FOREIGN KEY (order_id) REFERENCES `order` (id) ON DELETE SET NULL');

        $this->addSql('CREATE TABLE order_document (id INT AUTO_INCREMENT NOT NULL, order_id INT NOT NULL, type VARCHAR(30) NOT NULL, file_name VARCHAR(255) NOT NULL, sha1 VARCHAR(40) NOT NULL, size INT NOT NULL, created_at DATETIME NOT NULL, INDEX idx_order_document_order (order_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE order_document ADD CONSTRAINT FK_ORDER_DOCUMENT_ORDER FOREIGN KEY (order_id) REFERENCES `order` (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE order_document');
        $this->addSql('DROP TABLE erp_log');
        $this->addSql('DROP INDEX idx_order_erp_status ON `order`');
        $this->addSql('DROP INDEX idx_order_erp_reference ON `order`');
        $this->addSql('ALTER TABLE `order` DROP erp_status, DROP erp_attempts, DROP erp_error, DROP abas_reference, DROP erp_result_at, DROP erp_confirmed_at, DROP delivery_cost');
    }
}
