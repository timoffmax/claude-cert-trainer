<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * Creates the first schema: question, question_fix, attempt, attempt_item and bank_import.
 */
final class Version20261207120908 extends AbstractMigration
{
    /**
     * Describes the migration in the migrations status list.
     *
     * @return string
     */
    #[Override]
    public function getDescription(): string
    {
        return 'Create the question, question_fix, attempt, attempt_item and bank_import tables';
    }

    /**
     * Creates the tables, parents first.
     *
     * @param Schema $schema
     *
     * @return void
     */
    #[Override]
    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE question (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, stable_key VARCHAR(80) NOT NULL, bank VARCHAR(20) NOT NULL, track VARCHAR(20) NOT NULL, category VARCHAR(100) NOT NULL, exam_topic VARCHAR(40) NOT NULL, relevance VARCHAR(20) NOT NULL, text CLOB NOT NULL, answers CLOB NOT NULL, shuffle_answers BOOLEAN NOT NULL, doc_path VARCHAR(255) DEFAULT NULL, doc_url VARCHAR(500) DEFAULT NULL, help CLOB DEFAULT NULL, content_hash VARCHAR(64) NOT NULL, retired_at DATETIME DEFAULT NULL)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_B6F7494E9B88638E ON question (stable_key)');
        $this->addSql('CREATE INDEX idx_question_bank_track ON question (bank, track)');
        $this->addSql('CREATE INDEX idx_question_exam_topic ON question (exam_topic)');
        $this->addSql('CREATE TABLE question_fix (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, status VARCHAR(20) NOT NULL, correct_keys CLOB NOT NULL, note CLOB DEFAULT NULL, doc_url VARCHAR(500) DEFAULT NULL, based_on_hash VARCHAR(64) NOT NULL, updated_at DATETIME NOT NULL, question_id INTEGER NOT NULL, CONSTRAINT FK_69EEA6181E27F6BF FOREIGN KEY (question_id) REFERENCES question (id) NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_69EEA6181E27F6BF ON question_fix (question_id)');
        $this->addSql('CREATE TABLE attempt (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, mode VARCHAR(20) NOT NULL, source VARCHAR(20) NOT NULL, scope VARCHAR(20) DEFAULT NULL, category_keys CLOB NOT NULL, length INTEGER NOT NULL, question_ids CLOB NOT NULL, seed INTEGER NOT NULL, status VARCHAR(20) NOT NULL, started_at DATETIME NOT NULL, deadline_at DATETIME DEFAULT NULL, finished_at DATETIME DEFAULT NULL, scored_count INTEGER NOT NULL, correct_count INTEGER NOT NULL)');
        $this->addSql('CREATE INDEX idx_attempt_status ON attempt (status)');
        $this->addSql('CREATE INDEX idx_attempt_finished_at ON attempt (finished_at)');
        $this->addSql('CREATE TABLE attempt_item (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, position INTEGER NOT NULL, answer_order CLOB NOT NULL, selected_keys CLOB DEFAULT NULL, flagged BOOLEAN NOT NULL, answered_at DATETIME DEFAULT NULL, is_correct BOOLEAN DEFAULT NULL, was_scored BOOLEAN NOT NULL, correct_keys_at_grading CLOB DEFAULT NULL, attempt_id INTEGER NOT NULL, question_id INTEGER NOT NULL, CONSTRAINT FK_DCA6AEFEB191BE6B FOREIGN KEY (attempt_id) REFERENCES attempt (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_DCA6AEFE1E27F6BF FOREIGN KEY (question_id) REFERENCES question (id) NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX idx_attempt_item_question ON attempt_item (question_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_attempt_item_position ON attempt_item (attempt_id, position)');
        $this->addSql('CREATE INDEX IDX_DCA6AEFEB191BE6B ON attempt_item (attempt_id)');
        $this->addSql('CREATE TABLE bank_import (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, pack VARCHAR(30) NOT NULL, version VARCHAR(50) NOT NULL, files_hash VARCHAR(64) NOT NULL, question_count INTEGER NOT NULL, inserted_count INTEGER NOT NULL, updated_count INTEGER NOT NULL, retired_count INTEGER NOT NULL, revived_count INTEGER NOT NULL, imported_at DATETIME NOT NULL)');
        $this->addSql('CREATE INDEX idx_bank_import_pack ON bank_import (pack)');
    }

    /**
     * Drops the tables, children first.
     *
     * @param Schema $schema
     *
     * @return void
     */
    #[Override]
    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE bank_import');
        $this->addSql('DROP TABLE attempt_item');
        $this->addSql('DROP TABLE attempt');
        $this->addSql('DROP TABLE question_fix');
        $this->addSql('DROP TABLE question');
    }
}
