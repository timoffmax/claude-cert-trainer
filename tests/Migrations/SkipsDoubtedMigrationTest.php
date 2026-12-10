<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use App\Migrations\Version20261208194819;
use App\Migrations\Version20261209090000;
use App\Tests\DatabaseReadTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Runs the attempt.skips_doubted migration up and down on its own SQLite file that holds a user, an attempt and an item.
 */
final class SkipsDoubtedMigrationTest extends KernelTestCase
{
    use DatabaseReadTrait;
    use MigrationRunnerTrait;
    use OwnDatabaseTrait;

    private const string BEFORE = Version20261208194819::class;

    private const string AFTER = Version20261209090000::class;

    private const string ATTEMPT_SQL = "INSERT INTO attempt (mode, source, scope, category_keys, length, question_ids, seed, status, started_at, deadline_at, finished_at, scored_count, correct_count, user_id) SELECT 'exam', 'all', NULL, '[]', 1, '[1]', 7, 'finished', '2026-12-01 10:00:00', NULL, '2026-12-01 10:05:00', 1, 1, id FROM app_user";

    private const string COLUMN = 'skips_doubted';

    protected function setUp(): void
    {
        $this->useOwnDatabase('skips-doubted-migration');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->restoreDatabase();
    }

    public function testStoredAttemptsGetNoRuleAndLoseTheColumnAgainOnTheWayDown(): void
    {
        $kernel = self::bootKernel();
        $this->migrate($kernel, self::BEFORE);
        $connection = $this->connection($kernel);
        $connection->executeStatement(StoredRows::QUESTION_SQL);
        $connection->executeStatement(self::ATTEMPT_SQL);
        $connection->executeStatement(StoredRows::ITEM_SQL);
        $attemptsBefore = $connection->fetchAllAssociative(StoredRows::ATTEMPTS_SQL);
        $itemsBefore = $connection->fetchAllAssociative(StoredRows::ITEMS_SQL);
        self::assertCount(1, $attemptsBefore);

        $this->migrate($kernel, self::AFTER);

        $attemptsAfter = $connection->fetchAllAssociative(StoredRows::ATTEMPTS_SQL);
        self::assertSame([null], array_column($attemptsAfter, self::COLUMN));
        self::assertSame($attemptsBefore, $this->withoutColumn($attemptsAfter, self::COLUMN));
        self::assertSame($itemsBefore, $connection->fetchAllAssociative(StoredRows::ITEMS_SQL));
        self::assertSame([], $connection->fetchAllAssociative('PRAGMA foreign_key_check'));
        $connection->executeStatement('UPDATE attempt SET skips_doubted = 1');
        self::ensureKernelShutdown();
        $downKernel = self::bootKernel();
        $this->migrate($downKernel, self::BEFORE);
        $downConnection = $this->connection($downKernel);
        self::assertSame($attemptsBefore, $downConnection->fetchAllAssociative(StoredRows::ATTEMPTS_SQL));
        self::assertSame($itemsBefore, $downConnection->fetchAllAssociative(StoredRows::ITEMS_SQL));
    }
}
