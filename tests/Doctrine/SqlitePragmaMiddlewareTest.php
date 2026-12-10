<?php

declare(strict_types=1);

namespace App\Tests\Doctrine;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class SqlitePragmaMiddlewareTest extends KernelTestCase
{
    private const int SYNCHRONOUS_NORMAL = 1;

    public function testConnectionHasThePragmas(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);

        self::assertSame('wal', $connection->fetchOne('PRAGMA journal_mode'));
        self::assertSame(1, $this->intOf($connection->fetchOne('PRAGMA foreign_keys')));
        self::assertSame(5000, $this->intOf($connection->fetchOne('PRAGMA busy_timeout')));
        self::assertSame(self::SYNCHRONOUS_NORMAL, $this->intOf($connection->fetchOne('PRAGMA synchronous')));
    }

    public function testTestDatabaseIsATempFile(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);

        $path = $connection->fetchOne('SELECT file FROM pragma_database_list WHERE name = ?', ['main']);
        self::assertIsString($path);
        $tempDirectory = sys_get_temp_dir();
        self::assertNotSame('', $tempDirectory);

        self::assertStringStartsWith($tempDirectory, $path);
    }

    private function intOf(mixed $value): int
    {
        self::assertIsNumeric($value);

        return (int)$value;
    }
}
