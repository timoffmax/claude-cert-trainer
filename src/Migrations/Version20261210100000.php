<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * Drops what the one-bank exam no longer has: question.track, the attempt's source, scope and category keys, and the
 * rows of the older banks and exam topics, which the enums can no longer read.
 */
final class Version20261210100000 extends AbstractMigration
{
    private const string BANKS = "'claude-architect', 'private'";

    private const string TOPICS = "'agentic_architecture', 'tool_design_mcp', 'claude_code', 'prompt_engineering', 'context_management'";

    /**
     * Describes the migration in the migrations status list.
     *
     * @return string
     */
    #[Override]
    public function getDescription(): string
    {
        return 'Drop question.track, attempt.source, attempt.scope and attempt.category_keys, and the rows of the older banks';
    }

    /**
     * Deletes the rows of the older model, then drops the columns (SQLite 3.38 or later); the question index keeps
     * the bank alone.
     *
     * @param Schema $schema
     *
     * @return void
     */
    #[Override]
    public function up(Schema $schema): void
    {
        $this->deleteOlderRows();
        $this->addSql('DROP INDEX idx_question_bank_track');
        $this->addSql('ALTER TABLE question DROP COLUMN track');
        $this->addSql('CREATE INDEX idx_question_bank ON question (bank)');
        $this->addSql('ALTER TABLE attempt DROP COLUMN source');
        $this->addSql('ALTER TABLE attempt DROP COLUMN scope');
        $this->addSql('ALTER TABLE attempt DROP COLUMN category_keys');
    }

    /**
     * Adds the columns again with a default in each row; the deleted rows stay gone, and the older code cannot read
     * a row of the new bank or the new exam topics.
     *
     * @param Schema $schema
     *
     * @return void
     */
    #[Override]
    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_question_bank');
        $this->addSql("ALTER TABLE question ADD COLUMN track VARCHAR(20) NOT NULL DEFAULT 'symfony'");
        $this->addSql('CREATE INDEX idx_question_bank_track ON question (bank, track)');
        $this->addSql("ALTER TABLE attempt ADD COLUMN source VARCHAR(20) NOT NULL DEFAULT 'all'");
        $this->addSql('ALTER TABLE attempt ADD COLUMN scope VARCHAR(20) DEFAULT NULL');
        $this->addSql("ALTER TABLE attempt ADD COLUMN category_keys CLOB NOT NULL DEFAULT '[]'");
    }

    /**
     * Deletes the questions of an older bank or exam topic with their fixes, checks, attempts and import records,
     * because no enum of the app can read them.
     *
     * @return void
     */
    private function deleteOlderRows(): void
    {
        $banks = self::BANKS;
        $topics = self::TOPICS;
        $isOlder = "bank NOT IN ({$banks}) OR exam_topic NOT IN ({$topics})";
        $questions = "SELECT id FROM question WHERE {$isOlder}";
        $askedAttempts = "SELECT attempt_id FROM attempt_item WHERE question_id IN ({$questions})";
        $hasOlderTopic = "EXISTS (SELECT 1 FROM json_each(attempt.topics) WHERE value NOT IN ({$topics}))";
        $hasOlderQuestion = "EXISTS (SELECT 1 FROM json_each(attempt.question_ids) WHERE value IN ({$questions}))";
        $attempts = "SELECT id FROM attempt WHERE id IN ({$askedAttempts}) OR {$hasOlderTopic} OR {$hasOlderQuestion}";
        $olderBanks = "SELECT bank FROM question WHERE {$isOlder}";

        $this->addSql("DELETE FROM attempt WHERE id IN ({$attempts})");
        $this->addSql('DELETE FROM attempt_item WHERE attempt_id NOT IN (SELECT id FROM attempt)');
        $this->addSql("DELETE FROM bank_import WHERE pack NOT IN ({$banks}) OR pack IN ({$olderBanks})");
        $this->addSql("DELETE FROM question_fix WHERE question_id IN ({$questions})");
        $this->addSql("DELETE FROM question_check WHERE question_id IN ({$questions})");
        $this->addSql("DELETE FROM question WHERE {$isOlder}");
    }
}
