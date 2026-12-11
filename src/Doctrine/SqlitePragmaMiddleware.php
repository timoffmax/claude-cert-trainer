<?php

declare(strict_types=1);

namespace App\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;

/**
 * Wraps the DBAL driver of every connection, so that each new SQLite connection gets the app's PRAGMAs and
 * immediate transactions.
 */
#[AsMiddleware]
final class SqlitePragmaMiddleware implements Middleware
{
    /**
     * Wraps the driver in the PRAGMA-setting decorator.
     *
     * @param Driver $driver
     *
     * @return Driver
     */
    public function wrap(Driver $driver): Driver
    {
        return new SqlitePragmaDriver($driver);
    }
}
