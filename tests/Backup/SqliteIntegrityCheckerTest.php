<?php

declare(strict_types=1);

namespace App\Tests\Backup;

use App\Backup\SqliteIntegrityChecker;
use App\Tests\TempDirectoryTrait;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;

final class SqliteIntegrityCheckerTest extends TestCase
{
    use TempDirectoryTrait;

    private const int PAGE_SIZE = 4096;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = $this->createTempDirectory('integrity');
    }

    protected function tearDown(): void
    {
        $this->removeTempDirectory($this->directory);
    }

    public function testHealthyFileHasNoProblems(): void
    {
        $file = $this->makeDatabase();

        self::assertSame([], new SqliteIntegrityChecker()->problems($file));
    }

    public function testDamagedFileReportsProblems(): void
    {
        $file = $this->makeDatabase();
        $handle = fopen($file, 'r+');
        self::assertIsResource($handle);
        fseek($handle, self::PAGE_SIZE + 16);
        fwrite($handle, str_repeat("\xff", self::PAGE_SIZE - 32));
        fclose($handle);

        self::assertNotSame([], new SqliteIntegrityChecker()->problems($file));
    }

    private function makeDatabase(): string
    {
        $file = "{$this->directory}/db.sqlite";
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $file]);
        $connection->executeStatement('PRAGMA page_size = ' . self::PAGE_SIZE);
        $connection->executeStatement('CREATE TABLE item (id INTEGER PRIMARY KEY, label TEXT NOT NULL)');
        $connection->executeStatement('CREATE INDEX item_label ON item (label)');

        for ($row = 1; $row <= 500; ++$row) {
            $connection->insert('item', ['id' => $row, 'label' => str_repeat("label {$row} ", 8)]);
        }

        $connection->close();

        return $file;
    }
}
