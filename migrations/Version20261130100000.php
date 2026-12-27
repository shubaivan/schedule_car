<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Правка своїх повідомлень із файлами (Олександр 30.11): прибраний файл — у plan_removed_file
 * (сам файл лишається у сховищі), в історії правок — що сталося з файлами.
 */
final class Version20261130100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'План: plan_removed_file + files_note в історії правок (задачі, Звʼязок)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE SEQUENCE plan_removed_file_id_seq INCREMENT BY 1 MINVALUE 1 START 1');
        $this->addSql('CREATE TABLE plan_removed_file (
            id INT NOT NULL,
            source VARCHAR(16) NOT NULL,
            file_id INT NOT NULL,
            message_id INT NOT NULL,
            subject_id INT NOT NULL,
            original_name VARCHAR(255) NOT NULL,
            mime VARCHAR(127) NOT NULL,
            size INT NOT NULL,
            sha256 VARCHAR(64) NOT NULL,
            path VARCHAR(255) NOT NULL,
            uploaded_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
            removed_by_id INT DEFAULT NULL,
            removed_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
            PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_plan_removed_file_message ON plan_removed_file (source, message_id)');
        $this->addSql("COMMENT ON TABLE plan_removed_file IS 'Файл, прибраний автором зі свого повідомлення (задача/Звʼязок); файл лишається у сховищі'");
        $this->addSql('ALTER TABLE task_message_edit ADD files_note TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE plan_chat_message_edit ADD files_note TEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE plan_chat_message_edit DROP files_note');
        $this->addSql('ALTER TABLE task_message_edit DROP files_note');
        $this->addSql('DROP TABLE plan_removed_file');
        $this->addSql('DROP SEQUENCE plan_removed_file_id_seq');
    }
}
