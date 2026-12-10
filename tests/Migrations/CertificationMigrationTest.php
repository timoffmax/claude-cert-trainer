<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use App\Entity\Attempt;
use App\Entity\User;
use App\Enum\Certification;
use App\Migrations\Version20261210100000;
use App\Migrations\Version20261211100000;
use App\Tests\DatabaseReadTrait;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * Runs the migration that adds the certification of an account and of an attempt and the roadmap_tick table, up and
 * down, on its own SQLite file that holds rows of the first certification and, for the way down, of the second.
 */
final class CertificationMigrationTest extends KernelTestCase
{
    use DatabaseReadTrait;
    use MigrationRunnerTrait;
    use OwnDatabaseTrait;

    private const string BEFORE = Version20261210100000::class;

    private const string AFTER = Version20261211100000::class;

    private const string COLUMN = 'certification';

    private const string QUESTION_SQL = "INSERT INTO question (stable_key, bank, category, exam_topic, relevance, text, answers, shuffle_answers, content_hash) VALUES (?, ?, '1.1 Category', ?, 'current', 'Text', '[]', 1, 'hash')";

    private const string ATTEMPT_SQL = "INSERT INTO attempt (mode, length, question_ids, seed, status, started_at, deadline_at, finished_at, scored_count, correct_count, skips_doubted, topics, user_id) SELECT 'training', 1, '[1]', 7, 'finished', '2026-12-01 10:00:00', NULL, '2026-12-01 10:05:00', 1, 1, 1, '[\"claude_code\"]', id FROM app_user";

    private const string SCOPED_ATTEMPT_SQL = "INSERT INTO attempt (mode, certification, length, question_ids, seed, status, started_at, deadline_at, finished_at, scored_count, correct_count, skips_doubted, topics, user_id) SELECT 'training', ?, 1, ?, 7, 'finished', '2026-12-01 10:00:00', NULL, '2026-12-01 10:05:00', 0, 0, 1, ?, id FROM app_user";

    private const string ITEM_SQL = "INSERT INTO attempt_item (position, answer_order, selected_keys, flagged, answered_at, is_correct, was_scored, correct_keys_at_grading, attempt_id, question_id) VALUES (1, '[]', NULL, 0, NULL, NULL, 0, NULL, ?, ?)";

    private const string FIX_SQL = "INSERT INTO question_fix (status, correct_keys, based_on_hash, updated_at, question_id) VALUES ('disputed', '[]', 'hash', '2026-12-01 10:00:00', ?)";

    private const string CHECK_SQL = "INSERT INTO question_check (content_hash, trust, verdict, suggested_keys, explanation, evidence, checked_on, question_id) VALUES ('hash', 90, 'correct', '[]', 'Why.', '[]', '2026-12-01', ?)";

    private const string IMPORT_SQL = "INSERT INTO bank_import (pack, version, files_hash, question_count, inserted_count, updated_count, retired_count, revived_count, imported_at) VALUES (?, '1', 'hash', 1, 1, 0, 0, 0, '2026-12-01 10:00:00')";

    private const string TICK_SQL = "INSERT INTO roadmap_tick (certification, item_key, done_at, user_id) SELECT 'ccdv-f', 'core-course', '2026-12-01 10:00:00', id FROM app_user";

    private const string USERS_SQL = 'SELECT * FROM app_user ORDER BY id';

    private const string QUESTIONS_SQL = 'SELECT * FROM question ORDER BY id';

    private const string IMPORT_PACKS_SQL = 'SELECT pack FROM bank_import ORDER BY id';

    private const string INDEX_SQL = "SELECT name FROM sqlite_master WHERE type = 'index' AND name = 'idx_attempt_user_certification'";

    private const string TICK_TABLE_SQL = "SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'roadmap_tick'";

    protected function setUp(): void
    {
        $this->useOwnDatabase('certification-migration');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->restoreDatabase();
    }

    public function testUpGivesEveryStoredAccountAndAttemptTheFirstCertification(): void
    {
        $kernel = self::bootKernel();
        $this->migrate($kernel, self::BEFORE);
        $connection = $this->connection($kernel);
        $this->storeFirstRows($connection);
        $usersBefore = $connection->fetchAllAssociative(self::USERS_SQL);
        $attemptsBefore = $connection->fetchAllAssociative(StoredRows::ATTEMPTS_SQL);
        $itemsBefore = $connection->fetchAllAssociative(StoredRows::ITEMS_SQL);
        $questionsBefore = $connection->fetchAllAssociative(self::QUESTIONS_SQL);
        self::assertCount(1, $usersBefore);
        self::assertCount(1, $attemptsBefore);

        $this->migrate($kernel, self::AFTER);

        $usersAfter = $connection->fetchAllAssociative(self::USERS_SQL);
        $attemptsAfter = $connection->fetchAllAssociative(StoredRows::ATTEMPTS_SQL);
        self::assertSame(['ccar-f'], array_column($usersAfter, self::COLUMN));
        self::assertSame(['ccar-f'], array_column($attemptsAfter, self::COLUMN));
        self::assertSame($usersBefore, $this->withoutColumn($usersAfter, self::COLUMN));
        self::assertSame($attemptsBefore, $this->withoutColumn($attemptsAfter, self::COLUMN));
        self::assertSame($itemsBefore, $connection->fetchAllAssociative(StoredRows::ITEMS_SQL));
        self::assertSame($questionsBefore, $connection->fetchAllAssociative(self::QUESTIONS_SQL));
        self::assertSame(['idx_attempt_user_certification'], $connection->fetchFirstColumn(self::INDEX_SQL));
        self::assertSame(['roadmap_tick'], $connection->fetchFirstColumn(self::TICK_TABLE_SQL));
        self::assertSame([], $connection->fetchAllAssociative('PRAGMA foreign_key_check'));
    }

    public function testStoredRowsHydrateWithTheFirstCertificationAfterTheMigration(): void
    {
        $kernel = self::bootKernel();
        $this->migrate($kernel, self::BEFORE);
        $this->storeFirstRows($this->connection($kernel));
        $this->migrate($kernel, self::AFTER);
        $entityManager = $kernel->getContainer()->get('doctrine.orm.entity_manager');

        $users = $entityManager->getRepository(User::class)->findAll();
        $attempts = $entityManager->getRepository(Attempt::class)->findAll();

        self::assertCount(1, $users);
        self::assertCount(1, $attempts);
        self::assertSame(Certification::ClaudeArchitect, $users[0]->getCertification());
        self::assertSame(Certification::ClaudeArchitect, $attempts[0]->getCertification());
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

    public function testATickIsUniquePerUserCertificationAndItem(): void
    {
        $kernel = self::bootKernel();
        $this->migrate($kernel, self::AFTER);
        $connection = $this->connection($kernel);

        $connection->executeStatement(self::TICK_SQL);

        self::assertSame(1, $connection->fetchOne('SELECT COUNT(*) FROM roadmap_tick'));
        self::assertSame(0, $connection->executeStatement(str_replace('INSERT INTO', 'INSERT OR IGNORE INTO', self::TICK_SQL)));
        self::assertSame([], $connection->fetchAllAssociative('PRAGMA foreign_key_check'));
    }

    public function testDownDropsTheNewSchemaKeepsTheFirstCertificationAndDeletesTheImportRecordOfThePrivatePacks(): void
    {
        $kernel = self::bootKernel();
        $this->migrate($kernel, self::BEFORE);
        $connection = $this->connection($kernel);
        $this->storeFirstRows($connection);
        $usersBefore = $connection->fetchAllAssociative(self::USERS_SQL);
        $attemptsBefore = $connection->fetchAllAssociative(StoredRows::ATTEMPTS_SQL);
        $itemsBefore = $connection->fetchAllAssociative(StoredRows::ITEMS_SQL);
        $questionsBefore = $connection->fetchAllAssociative(self::QUESTIONS_SQL);
        $this->migrate($kernel, self::AFTER);
        $this->storeDeveloperRows($connection);
        self::assertSame(['claude-architect', 'private', 'claude-developer'], $connection->fetchFirstColumn(self::IMPORT_PACKS_SQL));
        self::assertSame(5, $connection->fetchOne('SELECT COUNT(*) FROM question'));
        self::assertSame(4, $connection->fetchOne('SELECT COUNT(*) FROM attempt'));
        self::ensureKernelShutdown();
        $downKernel = self::bootKernel();

        $this->migrate($downKernel, self::BEFORE);

        $downConnection = $this->connection($downKernel);
        self::assertSame($usersBefore, $downConnection->fetchAllAssociative(self::USERS_SQL));
        self::assertSame($attemptsBefore, $downConnection->fetchAllAssociative(StoredRows::ATTEMPTS_SQL));
        self::assertSame($itemsBefore, $downConnection->fetchAllAssociative(StoredRows::ITEMS_SQL));
        self::assertSame($questionsBefore, $downConnection->fetchAllAssociative(self::QUESTIONS_SQL));
        self::assertSame(['claude-architect'], $downConnection->fetchFirstColumn(self::IMPORT_PACKS_SQL));
        self::assertSame([1], $downConnection->fetchFirstColumn('SELECT question_id FROM question_fix'));
        self::assertSame([1], $downConnection->fetchFirstColumn('SELECT question_id FROM question_check'));
        self::assertSame([], $downConnection->fetchFirstColumn(self::INDEX_SQL));
        self::assertSame([], $downConnection->fetchFirstColumn(self::TICK_TABLE_SQL));
        self::assertSame([], $downConnection->fetchAllAssociative('PRAGMA foreign_key_check'));
    }

    public function testUpRunsAgainAfterTheWayDown(): void
    {
        $kernel = self::bootKernel();
        $this->migrate($kernel, self::AFTER);
        $connection = $this->connection($kernel);
        $this->storeDeveloperRows($connection);
        self::ensureKernelShutdown();
        $downKernel = self::bootKernel();
        $this->migrate($downKernel, self::BEFORE);
        self::ensureKernelShutdown();
        $upKernel = self::bootKernel();

        $this->migrate($upKernel, self::AFTER);

        $upConnection = $this->connection($upKernel);
        self::assertSame(['ccar-f'], $upConnection->fetchFirstColumn('SELECT certification FROM app_user'));
        self::assertSame(0, $upConnection->fetchOne('SELECT COUNT(*) FROM attempt'));
        self::assertSame(0, $upConnection->fetchOne('SELECT COUNT(*) FROM roadmap_tick'));
        self::assertSame(['idx_attempt_user_certification'], $upConnection->fetchFirstColumn(self::INDEX_SQL));
    }

    /**
     * Stores what the app could read before the migration: questions 1 (public) and 2 (private), attempt 1 that asks
     * question 1, a fix and a check of question 1, and an import of each pack.
     */
    private function storeFirstRows(Connection $connection): void
    {
        $connection->executeStatement(self::QUESTION_SQL, ['claude-architect:one', 'claude-architect', 'agentic_architecture']);
        $connection->executeStatement(self::QUESTION_SQL, ['private:one', 'private', 'claude_code']);
        $connection->executeStatement(self::ATTEMPT_SQL);
        $connection->executeStatement(self::ITEM_SQL, [1, 1]);
        $connection->executeStatement(self::FIX_SQL, [1]);
        $connection->executeStatement(self::CHECK_SQL, [1]);
        $connection->executeStatement(self::IMPORT_SQL, ['claude-architect']);
        $connection->executeStatement(self::IMPORT_SQL, ['private']);
    }

    /**
     * Stores, after the migration, what only the newer app can read: the account on the developer certification with
     * a tick, questions of the developer bank, of a developer topic in a private pack and of the developer bank under
     * an older topic, a developer attempt, attempts of the first certification that ask a developer question or name
     * one in their ids, a fix, a check and an import of the developer pack.
     */
    private function storeDeveloperRows(Connection $connection): void
    {
        $connection->executeStatement("UPDATE app_user SET certification = 'ccdv-f'");
        $connection->executeStatement(self::TICK_SQL);
        $connection->executeStatement(self::QUESTION_SQL, ['claude-developer:one', 'claude-developer', 'dev_tools_mcp']);
        $connection->executeStatement(self::QUESTION_SQL, ['private:developer', 'private', 'dev_claude_code']);
        $connection->executeStatement(self::QUESTION_SQL, ['claude-developer:two', 'claude-developer', 'claude_code']);
        $developerId = $this->fetchInt($connection, "SELECT id FROM question WHERE stable_key = 'claude-developer:one'");
        $privateId = $this->fetchInt($connection, "SELECT id FROM question WHERE stable_key = 'private:developer'");
        $connection->executeStatement(self::SCOPED_ATTEMPT_SQL, ['ccdv-f', "[{$developerId}]", '["dev_tools_mcp"]']);
        $developerAttemptId = $connection->lastInsertId();
        $connection->executeStatement(self::ITEM_SQL, [$developerAttemptId, $developerId]);
        $connection->executeStatement(self::SCOPED_ATTEMPT_SQL, ['ccar-f', '[]', '[]']);
        $askingAttemptId = $connection->lastInsertId();
        $connection->executeStatement(self::ITEM_SQL, [$askingAttemptId, $privateId]);
        $connection->executeStatement(self::SCOPED_ATTEMPT_SQL, ['ccar-f', "[{$privateId}]", '[]']);
        $connection->executeStatement(self::FIX_SQL, [$developerId]);
        $connection->executeStatement(self::CHECK_SQL, [$privateId]);
        $connection->executeStatement(self::IMPORT_SQL, ['claude-developer']);
    }
}
