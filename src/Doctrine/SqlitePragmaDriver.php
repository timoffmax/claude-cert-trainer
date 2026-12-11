<?php

declare(strict_types=1);

namespace App\Doctrine;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\DriverManager;
use Override;
use SensitiveParameter;

/**
 * Runs the PRAGMAs right after an SQLite connection opens and makes its transactions BEGIN IMMEDIATE; other drivers
 * pass through unchanged.
 *
 * @phpstan-import-type Params from DriverManager
 */
final class SqlitePragmaDriver extends AbstractDriverMiddleware
{
    /** In run order: busy_timeout first, so that the switch to WAL waits for a lock instead of failing. */
    public const array PRAGMAS = [
        'PRAGMA busy_timeout = 5000',
        'PRAGMA journal_mode = WAL',
        'PRAGMA foreign_keys = ON',
        'PRAGMA synchronous = NORMAL',
    ];

    private const string PARAM_DRIVER = 'driver';

    private const array SQLITE_DRIVERS = ['pdo_sqlite', 'sqlite3'];

    /**
     * Opens the connection and, for SQLite, runs the PRAGMAs on it and wraps it for immediate transactions.
     *
     * @param Params $params
     *
     * @return Connection
     */
    #[Override]
    public function connect(#[SensitiveParameter] array $params): Connection
    {
        $result = parent::connect($params);
        $driverName = $params[self::PARAM_DRIVER] ?? null;
        $isSqlite = in_array($driverName, self::SQLITE_DRIVERS, strict: true);

        if (true === $isSqlite) {
            $this->applyPragmas($result);
            $result = new SqliteImmediateConnection($result);
        }

        return $result;
    }

    /**
     * Runs each PRAGMA on the open connection.
     *
     * @param Connection $connection
     *
     * @return void
     */
    private function applyPragmas(Connection $connection): void
    {
        foreach (self::PRAGMAS as $pragma) {
            $connection->exec($pragma);
        }
    }
}
