<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** «Що нового» (Олександр 26.11): оголошення для всіх і хто їх уже закрив. */
final class Version20261130120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'План: plan_announcement + plan_announcement_seen («Що нового»)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE SEQUENCE plan_announcement_id_seq INCREMENT BY 1 MINVALUE 1 START 1');
        $this->addSql('CREATE TABLE plan_announcement (
            id INT NOT NULL,
            title VARCHAR(120) NOT NULL,
            body TEXT NOT NULL,
            created_by_id INT DEFAULT NULL,
            created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
            updated_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
            published_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
            PRIMARY KEY (id))');
        $this->addSql('CREATE TABLE plan_announcement_seen (
            announcement_id INT NOT NULL,
            user_id INT NOT NULL,
            seen_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
            PRIMARY KEY (announcement_id, user_id))');
        $this->addSql('CREATE INDEX IDX_81621359913AEA17 ON plan_announcement_seen (announcement_id)');
        $this->addSql('ALTER TABLE plan_announcement_seen ADD CONSTRAINT FK_PLAN_ANNOUNCEMENT_SEEN_ANN FOREIGN KEY (announcement_id) REFERENCES plan_announcement (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE plan_announcement_seen');
        $this->addSql('DROP TABLE plan_announcement');
        $this->addSql('DROP SEQUENCE plan_announcement_id_seq');
    }
}
