<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use App\Entity\Attempt;
use App\Entity\BankImport;
use App\Entity\Question;
use App\Enum\ExamTopic;
use App\Migrations\Version20261209120000;
use App\Migrations\Version20261210100000;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * Runs the migration that drops question.track and the attempt's source, scope and category keys, up and down, on
 * its own SQLite file that holds rows of the new model and of the older banks and exam topics.
 */
final class OneBankMigrationTest extends KernelTestCase
{
    use MigrationRunnerTrait;
    use OwnDatabaseTrait;

    private const string BEFORE = Version20261209120000::class;

    private const string AFTER = Version20261210100000::class;

    private const string QUESTION_SQL = "INSERT INTO question (stable_key, bank, track, category, exam_topic, relevance, text, answers, shuffle_answers, content_hash, explanation) VALUES ('certificationy:php:one', 'certificationy', 'php', 'Arrays', 'php', 'legacy', 'Text', '[]', 0, 'hash', 'Why.')";

    private const string NEW_QUESTION_BEFORE_SQL = "INSERT INTO question (stable_key, bank, track, category, exam_topic, relevance, text, answers, shuffle_answers, content_hash) VALUES ('claude-architect:one', 'claude-architect', 'symfony', '1.1 Agentic loops', 'agentic_architecture', 'current', 'Text', '[]', 1, 'hash')";

    private const string NEW_QUESTION_SQL = "INSERT INTO question (stable_key, bank, category, exam_topic, relevance, text, answers, shuffle_answers, content_hash) VALUES ('claude-architect:one', 'claude-architect', '1.1 Agentic loops', 'agentic_architecture', 'current', 'Text', '[]', 1, 'hash')";

    private const string PRIVATE_QUESTION_SQL = "INSERT INTO question (stable_key, bank, track, category, exam_topic, relevance, text, answers, shuffle_answers, content_hash) VALUES ('private:new', 'private', 'symfony', 'Hooks', 'claude_code', 'current', 'Text', '[]', 1, 'hash')";

    private const string OLDER_PRIVATE_QUESTION_SQL = "INSERT INTO question (stable_key, bank, track, category, exam_topic, relevance, text, answers, shuffle_answers, content_hash) VALUES ('private:older', 'private', 'symfony', 'Forms', 'forms', 'current', 'Text', '[]', 1, 'hash')";

    private const string OLDER_BANK_QUESTION_SQL = "INSERT INTO question (stable_key, bank, track, category, exam_topic, relevance, text, answers, shuffle_answers, content_hash) VALUES ('sf8:one', 'sf8', 'symfony', '1.1 Agentic loops', 'agentic_architecture', 'current', 'Text', '[]', 1, 'hash')";

    private const string NEW_ATTEMPT_SQL = "INSERT INTO attempt (mode, source, scope, category_keys, length, question_ids, seed, status, started_at, deadline_at, finished_at, scored_count, correct_count, skips_doubted, topics, user_id) SELECT 'training', 'all', NULL, '[]', 1, '[1]', 7, 'finished', '2026-12-01 10:00:00', NULL, '2026-12-01 10:05:00', 1, 1, 1, '[\"claude_code\"]', id FROM app_user";

    private const string OLDER_TOPIC_ATTEMPT_SQL = "INSERT INTO attempt (mode, source, scope, category_keys, length, question_ids, seed, status, started_at, deadline_at, finished_at, scored_count, correct_count, skips_doubted, topics, user_id) SELECT 'training', 'all', NULL, '[]', 1, '[1]', 7, 'finished', '2026-12-01 10:00:00', NULL, '2026-12-01 10:05:00', 0, 0, 1, '[\"claude_code\",\"php\"]', id FROM app_user";

    private const string OLDER_IDS_ATTEMPT_SQL = "INSERT INTO attempt (mode, source, scope, category_keys, length, question_ids, seed, status, started_at, deadline_at, finished_at, scored_count, correct_count, skips_doubted, topics, user_id) SELECT 'drill', 'all', NULL, '[]', 2, '[1,4]', 7, 'finished', '2026-12-01 10:00:00', NULL, '2026-12-01 10:05:00', 0, 0, NULL, NULL, id FROM app_user";

    private const string OLDER_ITEM_ATTEMPT_SQL = "INSERT INTO attempt (mode, source, scope, category_keys, length, question_ids, seed, status, started_at, deadline_at, finished_at, scored_count, correct_count, skips_doubted, topics, user_id) SELECT 'exam', 'certificationy', 'mixed', '[\"php:Arrays\"]', 2, '[]', 7, 'finished', '2026-12-01 10:00:00', NULL, '2026-12-01 10:05:00', 1, 1, 1, '[]', id FROM app_user";

    private const string ITEM_SQL = "INSERT INTO attempt_item (position, answer_order, selected_keys, flagged, answered_at, is_correct, was_scored, correct_keys_at_grading, attempt_id, question_id) VALUES (?, '[]', NULL, 0, NULL, NULL, 0, NULL, ?, ?)";

    private const string FIX_SQL = "INSERT INTO question_fix (status, correct_keys, based_on_hash, updated_at, question_id) VALUES ('fixed', '[]', 'hash', '2026-12-01 10:00:00', ?)";

    private const string CHECK_SQL = "INSERT INTO question_check (content_hash, trust, verdict, suggested_keys, explanation, evidence, checked_on, question_id) VALUES ('hash', 90, 'confirmed', '[]', 'Why.', '[]', '2026-12-01', ?)";

    private const string IMPORT_SQL = "INSERT INTO bank_import (pack, version, files_hash, question_count, inserted_count, updated_count, retired_count, revived_count, imported_at) VALUES (?, '1', 'hash', 1, 1, 0, 0, 0, '2026-12-01 10:00:00')";

    private const string IMPORTS_SQL = 'SELECT * FROM bank_import ORDER BY id';

    private const string QUESTIONS_SQL = 'SELECT * FROM question ORDER BY id';

    private const string QUESTION_INDEXES_SQL = "SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'question' AND name LIKE 'idx_question_bank%'";

    private const array QUESTION_COLUMNS = ['track'];

    private const array ATTEMPT_COLUMNS = ['source', 'scope', 'category_keys'];

    protected function setUp(): void
    {
        $this->useOwnDatabase('one-bank-migration');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->restoreDatabase();
    }

    public function testUpDropsTheFourColumnsAndKeepsTheRowsOfTheNewModel(): void
    {
        $kernel = self::bootKernel();
        $this->migrate($kernel, self::BEFORE);
        $connection = $this->connection($kernel);
        $this->storeNewRows($connection);
        $questionsBefore = $connection->fetchAllAssociative(self::QUESTIONS_SQL);
        $attemptsBefore = $connection->fetchAllAssociative(StoredRows::ATTEMPTS_SQL);
        $itemsBefore = $connection->fetchAllAssociative(StoredRows::ITEMS_SQL);
        $importsBefore = $connection->fetchAllAssociative(self::IMPORTS_SQL);
        self::assertCount(2, $questionsBefore);
        self::assertCount(1, $attemptsBefore);
        self::assertCount(1, $itemsBefore);
        self::assertCount(2, $importsBefore);
        self::assertSame(['idx_question_bank_track'], $connection->fetchFirstColumn(self::QUESTION_INDEXES_SQL));

        $this->migrate($kernel, self::AFTER);

        $questionsAfter = $connection->fetchAllAssociative(self::QUESTIONS_SQL);
        $attemptsAfter = $connection->fetchAllAssociative(StoredRows::ATTEMPTS_SQL);
        self::assertSame($this->withoutColumns($questionsBefore, self::QUESTION_COLUMNS), $questionsAfter);
        self::assertSame($this->withoutColumns($attemptsBefore, self::ATTEMPT_COLUMNS), $attemptsAfter);
        self::assertSame($itemsBefore, $connection->fetchAllAssociative(StoredRows::ITEMS_SQL));
        self::assertSame($importsBefore, $connection->fetchAllAssociative(self::IMPORTS_SQL));
        self::assertSame(1, $connection->fetchOne('SELECT COUNT(*) FROM question_fix'));
        self::assertSame(1, $connection->fetchOne('SELECT COUNT(*) FROM question_check'));
        self::assertSame(['idx_question_bank'], $connection->fetchFirstColumn(self::QUESTION_INDEXES_SQL));
        self::assertSame([], $connection->fetchAllAssociative('PRAGMA foreign_key_check'));
    }

    public function testUpDeletesTheRowsOfTheOlderBanksAndTopics(): void
    {
        $kernel = self::bootKernel();
        $this->migrate($kernel, self::BEFORE);
        $connection = $this->connection($kernel);
        $this->storeNewRows($connection);
        $this->storeOlderRows($connection);
        self::assertSame(5, $connection->fetchOne('SELECT COUNT(*) FROM question'));
        self::assertSame(4, $connection->fetchOne('SELECT COUNT(*) FROM attempt'));

        $this->migrate($kernel, self::AFTER);

        self::assertSame(['claude-architect:one', 'private:new'], $connection->fetchFirstColumn('SELECT stable_key FROM question ORDER BY id'));
        self::assertSame([1], $connection->fetchFirstColumn('SELECT id FROM attempt ORDER BY id'));
        self::assertSame([1], $connection->fetchFirstColumn('SELECT attempt_id FROM attempt_item ORDER BY id'));
        self::assertSame([1], $connection->fetchFirstColumn('SELECT question_id FROM question_fix'));
        self::assertSame([1], $connection->fetchFirstColumn('SELECT question_id FROM question_check'));
        self::assertSame(['claude-architect'], $connection->fetchFirstColumn('SELECT pack FROM bank_import ORDER BY id'));
        self::assertSame([], $connection->fetchAllAssociative('PRAGMA foreign_key_check'));
    }

    public function testEveryQuestionAndAttemptHydratesAfterTheMigrationOfAnOlderDatabase(): void
    {
        $kernel = self::bootKernel();
        $this->migrate($kernel, self::BEFORE);
        $connection = $this->connection($kernel);
        $this->storeNewRows($connection);
        $this->storeOlderRows($connection);
        $this->migrate($kernel, self::AFTER);
        $entityManager = $kernel->getContainer()->get('doctrine.orm.entity_manager');

        $questions = $entityManager->getRepository(Question::class)->findAll();
        $attempts = $entityManager->getRepository(Attempt::class)->findAll();
        $imports = $entityManager->getRepository(BankImport::class)->findAll();

        self::assertCount(2, $questions);
        self::assertCount(1, $attempts);
        self::assertSame([ExamTopic::ClaudeCode], $attempts[0]->getTopics());
        self::assertCount(1, $imports);
    }

    public function testSchemaValidatesAfterTheMigration(): void
    {
        $kernel = self::bootKernel();
        $this->migrate($kernel, self::AFTER);
        $application = new Application($kernel);
        $application->setAutoExit(boolean: false);
        $tester = new ApplicationTester($application);

        $exitCode = $tester->run(['command' => 'doctrine:schema:validate']);

        self::assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());
        self::assertStringContainsString('in sync with the mapping files', $tester->getDisplay());
    }

    public function testDownAddsTheColumnsAgainWithDefaultsAndKeepsTheStoredRows(): void
    {
        $kernel = self::bootKernel();
        $this->migrate($kernel, self::BEFORE);
        $connection = $this->connection($kernel);
        $this->storeNewRows($connection);
        $questionsBefore = $connection->fetchAllAssociative(self::QUESTIONS_SQL);
        $attemptsBefore = $connection->fetchAllAssociative(StoredRows::ATTEMPTS_SQL);
        $itemsBefore = $connection->fetchAllAssociative(StoredRows::ITEMS_SQL);
        $this->migrate($kernel, self::AFTER);
        self::ensureKernelShutdown();
        $downKernel = self::bootKernel();

        $this->migrate($downKernel, self::BEFORE);

        $downConnection = $this->connection($downKernel);
        $questionsAfter = $downConnection->fetchAllAssociative(self::QUESTIONS_SQL);
        $attemptsAfter = $downConnection->fetchAllAssociative(StoredRows::ATTEMPTS_SQL);
        self::assertSame($this->withoutColumns($questionsBefore, self::QUESTION_COLUMNS), $this->withoutColumns($questionsAfter, self::QUESTION_COLUMNS));
        self::assertSame($this->withoutColumns($attemptsBefore, self::ATTEMPT_COLUMNS), $this->withoutColumns($attemptsAfter, self::ATTEMPT_COLUMNS));
        self::assertSame(['symfony', 'symfony'], array_column($questionsAfter, 'track'));
        self::assertSame(['all'], array_column($attemptsAfter, 'source'));
        self::assertSame([null], array_column($attemptsAfter, 'scope'));
        self::assertSame(['[]'], array_column($attemptsAfter, 'category_keys'));
        self::assertSame($itemsBefore, $downConnection->fetchAllAssociative(StoredRows::ITEMS_SQL));
        self::assertSame(['idx_question_bank_track'], $downConnection->fetchFirstColumn(self::QUESTION_INDEXES_SQL));
        self::assertSame([], $downConnection->fetchAllAssociative('PRAGMA foreign_key_check'));
    }

    public function testUpRunsAgainAfterTheWayDown(): void
    {
        $kernel = self::bootKernel();
        $this->migrate($kernel, self::AFTER);
        $connection = $this->connection($kernel);
        $connection->executeStatement(self::NEW_QUESTION_SQL);
        $questionsBefore = $connection->fetchAllAssociative(self::QUESTIONS_SQL);
        self::assertCount(1, $questionsBefore);
        self::ensureKernelShutdown();
        $downKernel = self::bootKernel();
        $this->migrate($downKernel, self::BEFORE);
        self::ensureKernelShutdown();
        $upKernel = self::bootKernel();

        $this->migrate($upKernel, self::AFTER);

        self::assertSame($questionsBefore, $this->connection($upKernel)->fetchAllAssociative(self::QUESTIONS_SQL));
    }

    /**
     * Stores what the one-bank app can read: questions 1 (public) and 2 (private), each asked by attempt 1, a fix and
     * a check of question 1, and an import of each pack.
     */
    private function storeNewRows(Connection $connection): void
    {
        $connection->executeStatement(self::NEW_QUESTION_BEFORE_SQL);
        $connection->executeStatement(self::PRIVATE_QUESTION_SQL);
        $connection->executeStatement(self::NEW_ATTEMPT_SQL);
        $connection->executeStatement(self::ITEM_SQL, [1, 1, 1]);
        $connection->executeStatement(self::FIX_SQL, [1]);
        $connection->executeStatement(self::CHECK_SQL, [1]);
        $connection->executeStatement(self::IMPORT_SQL, ['claude-architect']);
        $connection->executeStatement(self::IMPORT_SQL, ['private']);
    }

    /**
     * Stores the rows of the older model after the new ones: questions 3 (older bank and topic), 4 (private, older
     * topic) and 5 (older bank), attempts 2 to 4 that name an older topic, an older question id or an older item, a
     * fix, a check and an import of an older pack.
     */
    private function storeOlderRows(Connection $connection): void
    {
        $connection->executeStatement(self::QUESTION_SQL);
        $connection->executeStatement(self::OLDER_PRIVATE_QUESTION_SQL);
        $connection->executeStatement(self::OLDER_BANK_QUESTION_SQL);
        $connection->executeStatement(self::OLDER_TOPIC_ATTEMPT_SQL);
        $connection->executeStatement(self::OLDER_IDS_ATTEMPT_SQL);
        $connection->executeStatement(self::OLDER_ITEM_ATTEMPT_SQL);
        $connection->executeStatement(self::ITEM_SQL, [1, 2, 1]);
        $connection->executeStatement(self::ITEM_SQL, [1, 4, 2]);
        $connection->executeStatement(self::ITEM_SQL, [2, 4, 3]);
        $connection->executeStatement(self::FIX_SQL, [3]);
        $connection->executeStatement(self::CHECK_SQL, [5]);
        $connection->executeStatement(self::IMPORT_SQL, ['certificationy-php']);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<string> $columns
     *
     * @return list<array<string, mixed>>
     */
    private function withoutColumns(array $rows, array $columns): array
    {
        $result = $rows;

        foreach ($columns as $column) {
            $result = $this->withoutColumn($result, $column);
        }

        return $result;
    }
}
