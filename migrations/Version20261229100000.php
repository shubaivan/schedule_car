<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** «Ціни конкурентів» (Олександр 28.12): джерела, знімки цін, рішення економіста, право людини. */
final class Version20261229100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'План: price_source, price_snapshot, price_competitor_item, price_match_decision, telegram_user.plan_prices_access';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE SEQUENCE price_source_id_seq INCREMENT BY 1 MINVALUE 1 START 1');
        $this->addSql('CREATE SEQUENCE price_competitor_item_id_seq INCREMENT BY 1 MINVALUE 1 START 1');
        $this->addSql('CREATE SEQUENCE price_snapshot_id_seq INCREMENT BY 1 MINVALUE 1 START 1');
        $this->addSql('CREATE SEQUENCE price_match_decision_id_seq INCREMENT BY 1 MINVALUE 1 START 1');

        $this->addSql('CREATE TABLE price_source (
            id INT NOT NULL,
            code VARCHAR(40) NOT NULL,
            title VARCHAR(120) NOT NULL,
            kind VARCHAR(16) NOT NULL,
            base_url VARCHAR(255) DEFAULT NULL,
            PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_price_source_code ON price_source (code)');

        $this->addSql('CREATE TABLE price_snapshot (
            id INT NOT NULL,
            started_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
            finished_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
            status VARCHAR(16) NOT NULL,
            items_count INT DEFAULT 0 NOT NULL,
            note TEXT DEFAULT NULL,
            file_name VARCHAR(255) DEFAULT NULL,
            source_id INT NOT NULL,
            created_by_id INT DEFAULT NULL,
            PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_price_snapshot_source ON price_snapshot (source_id, started_at)');
        $this->addSql('CREATE INDEX IDX_4EFB2E22953C1C61 ON price_snapshot (source_id)');
        $this->addSql('CREATE INDEX IDX_4EFB2E22B03A8386 ON price_snapshot (created_by_id)');

        $this->addSql("CREATE TABLE price_competitor_item (
            id INT NOT NULL,
            name VARCHAR(255) NOT NULL,
            price NUMERIC(12, 2) NOT NULL,
            category VARCHAR(120) DEFAULT '' NOT NULL,
            unit VARCHAR(20) DEFAULT '' NOT NULL,
            url VARCHAR(500) DEFAULT NULL,
            snapshot_id INT NOT NULL,
            PRIMARY KEY (id))");
        $this->addSql('CREATE INDEX idx_price_competitor_item_snapshot ON price_competitor_item (snapshot_id)');

        $this->addSql('CREATE TABLE price_match_decision (
            id INT NOT NULL,
            decided_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
            our_key VARCHAR(255) NOT NULL,
            competitor_name VARCHAR(255) DEFAULT NULL,
            source_id INT NOT NULL,
            decided_by_id INT DEFAULT NULL,
            PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_price_match_decision ON price_match_decision (source_id, our_key)');
        $this->addSql('CREATE INDEX IDX_E2BED162953C1C61 ON price_match_decision (source_id)');
        $this->addSql('CREATE INDEX IDX_E2BED162E26B496B ON price_match_decision (decided_by_id)');

        $this->addSql('ALTER TABLE price_competitor_item ADD CONSTRAINT FK_48D33EB77B39395E FOREIGN KEY (snapshot_id) REFERENCES price_snapshot (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE price_snapshot ADD CONSTRAINT FK_4EFB2E22953C1C61 FOREIGN KEY (source_id) REFERENCES price_source (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE price_snapshot ADD CONSTRAINT FK_4EFB2E22B03A8386 FOREIGN KEY (created_by_id) REFERENCES telegram_user (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE price_match_decision ADD CONSTRAINT FK_E2BED162953C1C61 FOREIGN KEY (source_id) REFERENCES price_source (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE price_match_decision ADD CONSTRAINT FK_E2BED162E26B496B FOREIGN KEY (decided_by_id) REFERENCES telegram_user (id) ON DELETE SET NULL NOT DEFERRABLE');

        // Ukfreewell закритий від автоматичного читання — лише завантажений прайс.
        $this->addSql("INSERT INTO price_source (id, code, title, kind, base_url) VALUES
            (nextval('price_source_id_seq'), 'kovalska', 'Ковальська', 'crawl', 'https://shop.kovalska.com'),
            (nextval('price_source_id_seq'), 'ukfreewell', 'Укрфрівел', 'import', 'https://ukfreewell.com.ua')");

        $this->addSql('ALTER TABLE telegram_user ADD plan_prices_access BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE telegram_user DROP plan_prices_access');
        $this->addSql('DROP TABLE price_match_decision');
        $this->addSql('DROP TABLE price_competitor_item');
        $this->addSql('DROP TABLE price_snapshot');
        $this->addSql('DROP TABLE price_source');
        $this->addSql('DROP SEQUENCE price_match_decision_id_seq');
        $this->addSql('DROP SEQUENCE price_snapshot_id_seq');
        $this->addSql('DROP SEQUENCE price_competitor_item_id_seq');
        $this->addSql('DROP SEQUENCE price_source_id_seq');
    }
}
