<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\DBAL\Connection;

/**
 * Reads typed values from the test database; a missing row or a cell of another type fails the test.
 */
trait DatabaseReadTrait
{
    /**
     * Reads one integer cell, such as a COUNT(*).
     *
     * @param list<mixed> $params
     */
    private function fetchInt(Connection $connection, string $sql, array $params = []): int
    {
        $value = $connection->fetchOne($sql, $params);
        self::assertIsNumeric($value);

        return (int)$value;
    }

    /**
     * Reads one string cell, or null when the cell is NULL.
     *
     * @param list<mixed> $params
     */
    private function fetchNullableString(Connection $connection, string $sql, array $params = []): ?string
    {
        $result = $connection->fetchOne($sql, $params);

        if (null !== $result) {
            self::assertIsString($result);
        }

        return $result;
    }

    /**
     * Reads the first row of the query.
     *
     * @param list<mixed> $params
     *
     * @return array<string, mixed>
     */
    private function fetchRow(Connection $connection, string $sql, array $params = []): array
    {
        $result = $connection->fetchAssociative($sql, $params);
        self::assertIsArray($result);

        return $result;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function intCell(array $row, string $column): int
    {
        $value = $row[$column] ?? null;
        self::assertIsNumeric($value);

        return (int)$value;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function nullableIntCell(array $row, string $column): ?int
    {
        $result = null;
        $value = $row[$column] ?? null;

        if (null !== $value) {
            self::assertIsNumeric($value);
            $result = (int)$value;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function nullableStringCell(array $row, string $column): ?string
    {
        $result = $row[$column] ?? null;

        if (null !== $result) {
            self::assertIsString($result);
        }

        return $result;
    }
}
