<?php

declare(strict_types=1);

namespace App\Backup;

use App\Doctrine\DbValue;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DbalException;

/**
 * Runs PRAGMA integrity_check on an SQLite file through its own plain connection (no app PRAGMAs, so no WAL switch).
 */
final readonly class SqliteIntegrityChecker implements IntegrityChecker
{
    private const string DRIVER = 'pdo_sqlite';

    private const string QUERY = 'PRAGMA integrity_check';

    private const array HEALTHY = ['ok'];

    /**
     * Returns the problems the check reports; an empty list means the file is healthy.
     *
     * @param string $file
     *
     * @return list<string>
     */
    public function problems(string $file): array
    {
        $result = [];
        $connection = DriverManager::getConnection(['driver' => self::DRIVER, 'path' => $file]);

        try {
            $rows = $connection->fetchFirstColumn(self::QUERY);
            $toString = DbValue::toString(...);
            $lines = array_map($toString, $rows);
            $result = (self::HEALTHY === $lines) ? [] : $lines;
        } catch (DbalException $exception) {
            $result = [$exception->getMessage()];
        } finally {
            $connection->close();
        }

        return $result;
    }
}
