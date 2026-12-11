<?php

declare(strict_types=1);

namespace App\Tests\Doctrine;

use App\Doctrine\SqlitePragmaMiddleware;
use App\Tests\ProjectPhpTrait;
use App\Tests\TempDirectoryTrait;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use PDO;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class SqliteImmediateTransactionTest extends KernelTestCase
{
    use ProjectPhpTrait;
    use TempDirectoryTrait;

    private const string LOCK_HOLDER = __DIR__ . '/../Fixtures/sqlite/hold-write-lock.php';

    private const string LOCKED_LINE = "locked\n";

    private const string LABELS = 'SELECT label FROM item ORDER BY id';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = $this->createTempDirectory('immediate');
    }

    protected function tearDown(): void
    {
        $this->removeTempDirectory($this->directory);
        parent::tearDown();
    }

    public function testReadThenWriteTransactionWaitsForAnotherWriterAndSucceeds(): void
    {
        $path = "{$this->directory}/db.sqlite";
        $connection = $this->appConnection($path);
        $connection->executeStatement('CREATE TABLE item (id INTEGER PRIMARY KEY, label TEXT NOT NULL)');

        $process = proc_open([$this->projectPhp(), self::LOCK_HOLDER, $path], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        self::assertSame(self::LOCKED_LINE, fgets($pipes[1]));

        $connection->transactional(static function (Connection $transaction): void {
            $count = $transaction->fetchOne('SELECT COUNT(*) FROM item');
            self::assertIsInt($count);
            $transaction->insert('item', ['label' => "after {$count}"]);
        });

        fclose($pipes[1]);
        self::assertSame(0, proc_close($process));
        self::assertSame(['child', 'after 1'], $connection->fetchFirstColumn(self::LABELS));
    }

    public function testAppConnectionTakesTheWriteLockWhenATransactionBegins(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);
        $path = $connection->fetchOne('SELECT file FROM pragma_database_list WHERE name = ?', ['main']);
        self::assertIsString($path);
        $observer = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);
        $observer->executeStatement('PRAGMA busy_timeout = 0');

        $connection->beginTransaction();

        try {
            $observer->executeStatement('BEGIN IMMEDIATE');
            $observer->executeStatement('ROLLBACK');
            self::fail('A second connection took the write lock inside an open app transaction.');
        } catch (LockWaitTimeoutException) {
            self::assertTrue($connection->isTransactionActive());
        } finally {
            $connection->rollBack();
            $observer->close();
        }
    }

    public function testPdoSeesTheTransactionThatBeginImmediateStarted(): void
    {
        $connection = $this->appConnection("{$this->directory}/db.sqlite");
        $native = $connection->getNativeConnection();
        self::assertInstanceOf(PDO::class, $native);

        $connection->beginTransaction();
        $isInTransaction = $native->inTransaction();
        $connection->commit();

        self::assertTrue($isInTransaction);
        self::assertFalse($native->inTransaction());
    }

    public function testCommitRollBackAndSavepointsKeepWorking(): void
    {
        $connection = $this->appConnection("{$this->directory}/db.sqlite");
        $connection->executeStatement('CREATE TABLE item (id INTEGER PRIMARY KEY, label TEXT NOT NULL)');

        $connection->beginTransaction();
        $connection->insert('item', ['label' => 'rolled back']);
        $connection->rollBack();

        $connection->beginTransaction();
        $connection->insert('item', ['label' => 'outer']);
        $connection->beginTransaction();
        $connection->insert('item', ['label' => 'inner']);
        $connection->rollBack();
        $connection->commit();

        self::assertSame(['outer'], $connection->fetchFirstColumn(self::LABELS));
    }

    private function appConnection(string $path): Connection
    {
        $configuration = new Configuration()->setMiddlewares([new SqlitePragmaMiddleware()]);

        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path], $configuration);
    }
}
