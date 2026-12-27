<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Сповіщення «Звʼязку» в Telegram (Олександр 30.11): до якого повідомлення людині вже
 * написали й коли — щоб не дублювати й не засипати серією.
 */
final class Version20261130110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'План: plan_chat_member.tg_notified_id / tg_notified_at';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE plan_chat_member ADD tg_notified_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE plan_chat_member ADD tg_notified_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE plan_chat_member DROP tg_notified_at');
        $this->addSql('ALTER TABLE plan_chat_member DROP tg_notified_id');
    }
}
