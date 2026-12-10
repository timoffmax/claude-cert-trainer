<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * Adds the certification of an account and of an attempt (the first certification in every stored row), and the
 * table of the roadmap items a user marked as done.
 */
final class Version20261211100000 extends AbstractMigration
{
    private const string FIRST_CERTIFICATION = "'ccar-f'";

    /** The packs and banks the app had before the second certification. */
    private const string FIRST_PACKS = "'claude-architect', 'private'";

    /** The pack whose folders can hold questions of every certification. */
    private const string SHARED_PACK = "'private'";

    /** The exam topics of the first certification. */
    private const string FIRST_TOPICS = "'agentic_architecture', 'tool_design_mcp', 'claude_code', 'prompt_engineering', 'context_management'";

    private const string TICK_TABLE_SQL = 'CREATE TABLE roadmap_tick (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, certification VARCHAR(20) NOT NULL, item_key VARCHAR(64) NOT NULL, done_at DATETIME NOT NULL, user_id INTEGER NOT NULL, CONSTRAINT FK_ROADMAP_TICK_USER FOREIGN KEY (user_id) REFERENCES app_user (id) NOT DEFERRABLE INITIALLY IMMEDIATE)';

    /**
     * Describes the migration in the migrations status list.
     *
     * @return string
     */
    #[Override]
    public function getDescription(): string
    {
        return 'Add app_user.certification, attempt.certification and the roadmap_tick table';
    }

    /**
     * Adds both columns with the first certification as the default, the attempt index and the tick table.
     *
     * @param Schema $schema
     *
     * @return void
     */
    #[Override]
    public function up(Schema $schema): void
    {
        $certification = self::FIRST_CERTIFICATION;

        $this->addSql("ALTER TABLE app_user ADD COLUMN certification VARCHAR(20) NOT NULL DEFAULT {$certification}");
        $this->addSql("ALTER TABLE attempt ADD COLUMN certification VARCHAR(20) NOT NULL DEFAULT {$certification}");
        $this->addSql('CREATE INDEX idx_attempt_user_certification ON attempt (user_id, certification)');
        $this->addSql(self::TICK_TABLE_SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_roadmap_tick ON roadmap_tick (user_id, certification, item_key)');
        $this->addSql('CREATE INDEX idx_roadmap_tick_user ON roadmap_tick (user_id)');
    }

    /**
     * Deletes the rows of the other certifications, which the older code cannot read, then drops the table, the
     * index and both columns (SQLite 3.35 or later; the index goes first, an indexed column cannot be dropped).
     *
     * @param Schema $schema
     *
     * @return void
     */
    #[Override]
    public function down(Schema $schema): void
    {
        $this->deleteOtherCertifications();
        $this->addSql('DROP TABLE roadmap_tick');
        $this->addSql('DROP INDEX idx_attempt_user_certification');
        $this->addSql('ALTER TABLE attempt DROP COLUMN certification');
        $this->addSql('ALTER TABLE app_user DROP COLUMN certification');
    }

    /**
     * Deletes the attempts of another certification and the questions of a newer bank or exam topic, with their items,
     * fixes, checks and import records, and the record of the private packs, so that the next import reads them again.
     *
     * @return void
     */
    private function deleteOtherCertifications(): void
    {
        $certification = self::FIRST_CERTIFICATION;
        $packs = self::FIRST_PACKS;
        $topics = self::FIRST_TOPICS;
        $sharedPack = self::SHARED_PACK;
        $isNewer = "bank NOT IN ({$packs}) OR exam_topic NOT IN ({$topics})";
        $questions = "SELECT id FROM question WHERE {$isNewer}";
        $askedAttempts = "SELECT attempt_id FROM attempt_item WHERE question_id IN ({$questions})";
        $hasNewerTopic = "EXISTS (SELECT 1 FROM json_each(attempt.topics) WHERE value NOT IN ({$topics}))";
        $hasNewerQuestion = "EXISTS (SELECT 1 FROM json_each(attempt.question_ids) WHERE value IN ({$questions}))";
        $isOtherAttempt = "certification <> {$certification} OR id IN ({$askedAttempts}) OR {$hasNewerTopic} OR {$hasNewerQuestion}";
        $attempts = "SELECT id FROM attempt WHERE {$isOtherAttempt}";

        $this->addSql("DELETE FROM attempt WHERE id IN ({$attempts})");
        $this->addSql('DELETE FROM attempt_item WHERE attempt_id NOT IN (SELECT id FROM attempt)');
        $this->addSql("DELETE FROM bank_import WHERE pack NOT IN ({$packs})");
        $this->addSql("DELETE FROM bank_import WHERE pack = {$sharedPack}");
        $this->addSql("DELETE FROM question_fix WHERE question_id IN ({$questions})");
        $this->addSql("DELETE FROM question_check WHERE question_id IN ({$questions})");
        $this->addSql("DELETE FROM question WHERE {$isNewer}");
    }
}
