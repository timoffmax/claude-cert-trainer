<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * Adds question_check: the answer check of a question (trust, verdict, explanation, evidence), one row per question,
 * written by the bank import from the check files.
 */
final class Version20261208194819 extends AbstractMigration
{
    /**
     * Describes the migration in the migrations status list.
     *
     * @return string
     */
    #[Override]
    public function getDescription(): string
    {
        return 'Add question_check (the answer check of a question, from the bank check files)';
    }

    /**
     * Creates the empty table; the next bank import fills it. Existing rows of other tables stay as they are.
     *
     * @param Schema $schema
     *
     * @return void
     */
    #[Override]
    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE question_check (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, content_hash VARCHAR(64) NOT NULL, trust SMALLINT NOT NULL, verdict VARCHAR(20) NOT NULL, suggested_keys CLOB NOT NULL, explanation CLOB NOT NULL, evidence CLOB NOT NULL, checked_on DATE NOT NULL, question_id INTEGER NOT NULL, CONSTRAINT FK_C65BD171E27F6BF FOREIGN KEY (question_id) REFERENCES question (id) NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_C65BD171E27F6BF ON question_check (question_id)');
    }

    /**
     * Drops the table again; the check files keep the data.
     *
     * @param Schema $schema
     *
     * @return void
     */
    #[Override]
    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE question_check');
    }
}
