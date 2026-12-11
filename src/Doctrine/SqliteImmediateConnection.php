<?php

declare(strict_types=1);

namespace App\Doctrine;

use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Override;

/**
 * Runs BEGIN IMMEDIATE, COMMIT and ROLLBACK as SQL, so that a second writer waits for busy_timeout instead of failing.
 * A failed BEGIN leaves the DBAL wrapper's nesting level at 1 until close(): fine for one connection per request.
 */
final class SqliteImmediateConnection extends AbstractConnectionMiddleware
{
    private const string BEGIN = 'BEGIN IMMEDIATE';

    private const string COMMIT = 'COMMIT';

    private const string ROLLBACK = 'ROLLBACK';

    /**
     * Starts a transaction that holds the write lock from its start.
     *
     * @return void
     */
    #[Override]
    public function beginTransaction(): void
    {
        // PDO::inTransaction() is true after it on PHP 8.4.1, 8.4.28, 8.5.4 and 8.6.0, so Doctrine Migrations commits.
        $this->exec(self::BEGIN);
    }

    /**
     * Commits the transaction that beginTransaction() started.
     *
     * @return void
     */
    #[Override]
    public function commit(): void
    {
        $this->exec(self::COMMIT);
    }

    /**
     * Rolls back the transaction that beginTransaction() started.
     *
     * @return void
     */
    #[Override]
    public function rollBack(): void
    {
        $this->exec(self::ROLLBACK);
    }
}
