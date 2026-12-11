<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use App\Entity\AttemptItem;
use App\Migrations\Version20261211100000;
use App\Migrations\Version20261211120000;
use App\Tests\DatabaseReadTrait;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * Runs the attempt_item.asked_answers migration up and down on its own SQLite file: one item whose question still holds
 * its answer keys, and one whose question lost a key.
 */
final class AskedAnswersMigrationTest extends KernelTestCase
{
    use DatabaseReadTrait;
    use MigrationRunnerTrait;
    use OwnDatabaseTrait;

    private const string BEFORE = Version20261211100000::class;

    private const string AFTER = Version20261211120000::class;

    private const string COLUMN = 'asked_answers';

    private const string ANSWERS = '[{"key":"123","label":"A","text":"Right","correct":true},{"key":"b","label":"B","text":"Wrong","correct":false}]';

    private const string QUESTION_SQL = "INSERT INTO question (stable_key, bank, category, exam_topic, relevance, text, answers, shuffle_answers, content_hash) VALUES ('claude-architect:one', 'claude-architect', '1.1 Category', 'agentic_architecture', 'current', 'Text', ?, 1, 'hash')";

    private const string ATTEMPT_SQL = "INSERT INTO attempt (mode, certification, length, question_ids, seed, status, started_at, deadline_at, finished_at, scored_count, correct_count, skips_doubted, topics, user_id) SELECT 'training', 'ccar-f', 2, '[1]', 7, 'active', '2026-12-01 10:00:00', NULL, NULL, 0, 0, 0, '[]', id FROM app_user";

    private const string ITEM_SQL = 'INSERT INTO attempt_item (position, answer_order, selected_keys, flagged, answered_at, is_correct, was_scored, correct_keys_at_grading, attempt_id, question_id) VALUES (?, ?, NULL, 0, NULL, NULL, 0, NULL, 1, 1)';

    protected function setUp(): void
    {
        $this->useOwnDatabase('asked-answers-migration');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->restoreDatabase();
    }

    public function testUpFillsOnlyTheItemsWhoseQuestionStillHoldsTheirKeysInTheItemOrderAndDownDropsTheColumn(): void
    {
        $kernel = self::bootKernel();
        $this->migrate($kernel, self::BEFORE);
        $connection = $this->connection($kernel);
        $this->storeRows($connection);
        $itemsBefore = $connection->fetchAllAssociative(StoredRows::ITEMS_SQL);

        $this->migrate($kernel, self::AFTER);

        $itemsAfter = $connection->fetchAllAssociative(StoredRows::ITEMS_SQL);
        self::assertSame($itemsBefore, $this->withoutColumn($itemsAfter, self::COLUMN));
        $askedAnswers = array_column($itemsAfter, self::COLUMN);
        self::assertIsString($askedAnswers[0]);
        $answers = json_decode(self::ANSWERS, associative: true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([$answers[1], $answers[0]], json_decode($askedAnswers[0], associative: true, flags: JSON_THROW_ON_ERROR));
        self::assertNull($askedAnswers[1]);
        self::ensureKernelShutdown();
        $downKernel = self::bootKernel();
        $this->migrate($downKernel, self::BEFORE);
        $downConnection = $this->connection($downKernel);
        self::assertSame($itemsBefore, $downConnection->fetchAllAssociative(StoredRows::ITEMS_SQL));
    }

    public function testFilledItemHydratesWithItsAnswersAndAnUnfilledOneKeepsTheOlderGrading(): void
    {
        $kernel = self::bootKernel();
        $this->migrate($kernel, self::BEFORE);
        $this->storeRows($this->connection($kernel));
        $this->migrate($kernel, self::AFTER);
        $entityManager = $kernel->getContainer()->get('doctrine.orm.entity_manager');

        $items = $entityManager->getRepository(AttemptItem::class)->findBy([], ['position' => 'ASC']);

        self::assertCount(2, $items);
        self::assertSame(['123'], $items[0]->getAskedCorrectKeys());
        self::assertFalse($items[0]->hasChangedAnswers());
        self::assertNull($items[1]->getAskedAnswers());
        self::assertFalse($items[1]->hasChangedAnswers());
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

    private function storeRows(Connection $connection): void
    {
        $connection->executeStatement(self::QUESTION_SQL, [self::ANSWERS]);
        $connection->executeStatement(self::ATTEMPT_SQL);
        $connection->executeStatement(self::ITEM_SQL, [1, '["b","123"]']);
        $connection->executeStatement(self::ITEM_SQL, [2, '["123","old"]']);
    }
}
