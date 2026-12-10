<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use App\Doctrine\DbValue;
use App\Entity\User;
use App\Migrations\Version20261207211616;
use App\Migrations\Version20261208113321;
use App\Migrations\Version20261209120000;
use App\Tests\DatabaseReadTrait;
use App\Tests\UserFactoryTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Runs the accounts migration on its own SQLite file that holds attempts of the single-user schema.
 */
final class AccountsMigrationTest extends WebTestCase
{
    use DatabaseReadTrait;
    use MigrationRunnerTrait;
    use OwnDatabaseTrait;
    use UserFactoryTrait;

    private const string BEFORE = Version20261207211616::class;

    /** The accounts migration itself: a later migration adds attempt columns the old rows do not have. */
    private const string ACCOUNTS = Version20261208113321::class;

    /** The last version that keeps every column of the stored attempt rows (the next one drops three of them). */
    private const string LAST_WITH_STORED_COLUMNS = Version20261209120000::class;

    private const string QUESTION_SQL = "INSERT INTO question (stable_key, bank, track, category, exam_topic, relevance, text, answers, shuffle_answers, content_hash) VALUES (?, 'simulator', 'symfony', 'Forms', 'forms', 'current', 'Text', '[]', 1, 'hash')";

    private const string ATTEMPT_SQL = "INSERT INTO attempt (mode, source, scope, category_keys, length, question_ids, seed, status, started_at, deadline_at, finished_at, scored_count, correct_count) VALUES (?, 'all', NULL, '[]', 1, '[1]', 7, ?, '2026-12-01 10:00:00', NULL, ?, 1, 1)";

    private const string ITEM_SQL = "INSERT INTO attempt_item (position, answer_order, selected_keys, flagged, answered_at, is_correct, was_scored, correct_keys_at_grading, attempt_id, question_id) VALUES (1, '[\"a\",\"b\"]', ?, 0, ?, ?, ?, ?, ?, ?)";

    protected function setUp(): void
    {
        $this->useOwnDatabase('accounts');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->restoreDatabase();
    }

    public function testExistingAttemptsAndItemsMoveToTheDefaultAccount(): void
    {
        $kernel = self::bootKernel();
        $this->migrate($kernel, self::BEFORE);
        $connection = $this->connection($kernel);
        $this->storeOldAttempts($connection);
        $attemptsBefore = $connection->fetchAllAssociative('SELECT * FROM attempt ORDER BY id');
        $itemsBefore = $connection->fetchAllAssociative('SELECT * FROM attempt_item ORDER BY id');

        $this->migrate($kernel, self::ACCOUNTS);

        $admin = $connection->fetchAssociative('SELECT * FROM app_user');
        self::assertIsArray($admin);
        self::assertSame(Version20261208113321::DEFAULT_USERNAME, $admin['username']);
        self::assertSame('["ROLE_ADMIN"]', $admin['roles']);
        self::assertSame(1, DbValue::toInt($admin['must_change_password']));
        self::assertTrue(password_verify(Version20261208113321::DEFAULT_PASSWORD, DbValue::toString($admin['password'])));
        self::assertSame([DbValue::toInt($admin['id'])], array_values(array_unique(array_map(DbValue::toInt(...), $connection->fetchFirstColumn('SELECT user_id FROM attempt')))));
        self::assertSame($attemptsBefore, $this->withoutUser($connection->fetchAllAssociative('SELECT * FROM attempt ORDER BY id')));
        self::assertSame($itemsBefore, $connection->fetchAllAssociative('SELECT * FROM attempt_item ORDER BY id'));
        self::assertSame([], $connection->fetchAllAssociative('PRAGMA foreign_key_check'));
    }

    public function testDownKeepsTheAttemptsAndDropsTheAccounts(): void
    {
        $kernel = self::bootKernel();
        $this->migrate($kernel, self::BEFORE);
        $connection = $this->connection($kernel);
        $this->storeOldAttempts($connection);
        $attemptsBefore = $connection->fetchAllAssociative('SELECT * FROM attempt ORDER BY id');
        $itemsBefore = $connection->fetchAllAssociative('SELECT * FROM attempt_item ORDER BY id');
        $this->migrate($kernel, self::LAST_WITH_STORED_COLUMNS);
        self::ensureKernelShutdown();
        $kernel = self::bootKernel();
        $connection = $this->connection($kernel);

        $this->migrate($kernel, self::BEFORE);

        self::assertSame($attemptsBefore, $connection->fetchAllAssociative('SELECT * FROM attempt ORDER BY id'));
        self::assertSame($itemsBefore, $connection->fetchAllAssociative('SELECT * FROM attempt_item ORDER BY id'));
        self::assertSame(0, $this->fetchInt($connection, "SELECT COUNT(*) FROM sqlite_master WHERE name = 'app_user'"));
    }

    public function testUpAndDownKeepTheAttemptIdCounter(): void
    {
        $kernel = self::bootKernel();
        $this->migrate($kernel, self::BEFORE);
        $connection = $this->connection($kernel);
        $this->storeOldAttempts($connection);
        $connection->executeStatement("UPDATE sqlite_sequence SET seq = 20 WHERE name = 'attempt'");

        $this->migrate($kernel, self::LAST_WITH_STORED_COLUMNS);
        self::assertSame(20, $this->fetchInt($connection, "SELECT seq FROM sqlite_sequence WHERE name = 'attempt'"));
        self::ensureKernelShutdown();
        $kernel = self::bootKernel();
        $connection = $this->connection($kernel);
        $this->migrate($kernel, self::BEFORE);

        self::assertSame(20, $this->fetchInt($connection, "SELECT seq FROM sqlite_sequence WHERE name = 'attempt'"));
        self::assertSame(1, $this->fetchInt($connection, "SELECT COUNT(*) FROM sqlite_sequence WHERE name = 'attempt'"));
    }

    public function testDefaultAccountMayFixQuestions(): void
    {
        $kernel = self::bootKernel();
        $this->migrate($kernel, 'latest');

        $admin = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['username' => Version20261208113321::DEFAULT_USERNAME]);

        self::assertNotNull($admin);
        self::assertContains(User::ROLE_ADMIN, $admin->getRoles());
    }

    public function testDefaultAccountLogsInAndMustChangeItsPassword(): void
    {
        $client = self::createClient();
        $this->migrate($client->getKernel(), 'latest');
        self::getContainer()->get('cache.login_throttling')->clear();
        $hashBefore = $this->connection($client->getKernel())->fetchOne('SELECT password FROM app_user');

        $this->logInWithTheForm($client, 'Admin', Version20261208113321::DEFAULT_PASSWORD);
        self::assertResponseRedirects('/');
        $client->followRedirect();

        self::assertResponseRedirects('/account/password');
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $admin = $entityManager->getRepository(User::class)->findOneBy(['username' => Version20261208113321::DEFAULT_USERNAME]);
        self::assertNotNull($admin);
        self::assertNotSame($hashBefore, $admin->getPassword(), 'The login rehashes with the test hasher costs.');
        self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($admin, Version20261208113321::DEFAULT_PASSWORD));
    }

    private function storeOldAttempts(Connection $connection): void
    {
        $connection->executeStatement(self::QUESTION_SQL, ['simulator:symfony:one']);
        $connection->executeStatement(self::QUESTION_SQL, ['simulator:symfony:two']);
        $connection->executeStatement(self::ATTEMPT_SQL, ['training', 'finished', '2026-12-01 10:05:00']);
        $connection->executeStatement(self::ATTEMPT_SQL, ['exam', 'active', null]);
        $connection->executeStatement(self::ITEM_SQL, ['["a"]', '2026-12-01 10:01:00', 1, 1, '["a"]', 1, 1]);
        $connection->executeStatement(self::ITEM_SQL, [null, null, null, 0, null, 2, 2]);
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function withoutUser(array $rows): array
    {
        return array_map(static function (array $row): array {
            unset($row['user_id']);

            return $row;
        }, $rows);
    }
}
