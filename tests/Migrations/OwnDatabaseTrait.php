<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use App\Doctrine\DbValue;
use App\Tests\TempDirectoryTrait;

/**
 * Points DATABASE_URL at a fresh SQLite file for one migration test and puts it back.
 */
trait OwnDatabaseTrait
{
    use TempDirectoryTrait;

    private const string DATABASE_URL = 'DATABASE_URL';

    private string $savedUrl = '';

    private string $directory = '';

    private function useOwnDatabase(string $name): void
    {
        $this->savedUrl = DbValue::toString($_SERVER[self::DATABASE_URL]);
        $this->directory = $this->createTempDirectory($name);
        $url = "sqlite:///{$this->directory}/{$name}.sqlite";
        $_SERVER[self::DATABASE_URL] = $url;
        $_ENV[self::DATABASE_URL] = $url;
    }

    private function restoreDatabase(): void
    {
        $_SERVER[self::DATABASE_URL] = $this->savedUrl;
        $_ENV[self::DATABASE_URL] = $this->savedUrl;
        $this->removeTempDirectory($this->directory);
    }
}
