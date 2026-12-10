<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use App\Migrations\Version20261208113321;
use App\Migrations\Version20261209120000;
use App\Tests\DatabaseReadTrait;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Runs the question_check migration up and down on its own SQLite file that holds a question and an attempt.
 */
final class QuestionCheckMigrationTest extends KernelTestCase
{
    use DatabaseReadTrait;
    use MigrationRunnerTrait;
    use OwnDatabaseTrait;

    private const string BEFORE = Version20261208113321::class;

    /** The last version that keeps every column of the stored question rows (the next one drops question.track). */
    private const string LAST_WITH_STORED_COLUMNS = Version20261209120000::class;

    private const string CHECK_SQL = "INSERT INTO question_check (content_hash, trust, verdict, suggested_keys, explanation, evidence, checked_on, question_id) VALUES ('hash', 90, 'correct', '[]', 'Fine.', '[]', '2026-12-08', ?)";

    protected function setUp(): void
    {
        $this->useOwnDatabase('checks-migration');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->restoreDatabase();
    }

    public function testAddsTheTableBesideTheStoredRowsAndDropsItAgain(): void
    {
        $kernel = self::bootKernel();
        $this->migrate($kernel, self::BEFORE);
        $connection = $this->connection($kernel);
        $connection->executeStatement(StoredRows::QUESTION_SQL);
        $questionsBefore = $connection->fetchAllAssociative('SELECT * FROM question');

        $this->migrate($kernel, self::LAST_WITH_STORED_COLUMNS);

        self::assertSame($questionsBefore, $connection->fetchAllAssociative('SELECT * FROM question'));
        $connection->executeStatement(self::CHECK_SQL, [1]);
        self::assertSame(1, $this->fetchInt($connection, 'SELECT COUNT(*) FROM question_check'));
        $secondCheckError = '';

        try {
            $connection->executeStatement(self::CHECK_SQL, [1]);
        } catch (UniqueConstraintViolationException $exception) {
            $secondCheckError = $exception->getMessage();
        }

        self::assertStringContainsString('UNIQUE', $secondCheckError);
        self::ensureKernelShutdown();
        $downKernel = self::bootKernel();
        $this->migrate($downKernel, self::BEFORE);
        $downConnection = $this->connection($downKernel);
        self::assertSame([], $downConnection->fetchAllAssociative("SELECT name FROM sqlite_master WHERE name = 'question_check'"));
        self::assertSame($questionsBefore, $downConnection->fetchAllAssociative('SELECT * FROM question'));
    }
}
