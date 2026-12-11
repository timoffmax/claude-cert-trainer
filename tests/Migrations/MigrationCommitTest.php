<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use App\Migrations\Version20261211100000;
use App\Migrations\Version20261211120000;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class MigrationCommitTest extends KernelTestCase
{
    use MigrationRunnerTrait;
    use OwnDatabaseTrait;

    private const string NAME = 'migration-commit';

    private const string VERSIONS_SQL = 'SELECT version FROM doctrine_migration_versions WHERE version = ?';

    private const string COLUMN_SQL = "SELECT COUNT(*) FROM pragma_table_info('attempt_item') WHERE name = 'asked_answers'";

    protected function setUp(): void
    {
        $this->useOwnDatabase(self::NAME);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->restoreDatabase();
    }

    public function testMigrateThroughTheAppConnectionCommitsTheSchemaAndTheVersionRow(): void
    {
        $kernel = self::bootKernel();
        $this->migrate($kernel, Version20261211100000::class);
        $this->migrate($kernel, Version20261211120000::class);
        $this->connection($kernel)->close();
        self::ensureKernelShutdown();

        $name = self::NAME;
        $reader = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => "{$this->directory}/{$name}.sqlite"]);

        self::assertSame(1, $reader->fetchOne(self::COLUMN_SQL));
        self::assertSame(Version20261211120000::class, $reader->fetchOne(self::VERSIONS_SQL, [Version20261211120000::class]));
        $reader->close();
    }
}
