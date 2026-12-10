<?php

declare(strict_types=1);

namespace App\Doctrine;

/**
 * Reads a raw DBAL column value as int or string, the way a PHP cast reads it; a non-scalar value reads as 0 or ''.
 */
final class DbValue
{
    private const int NO_INT = 0;

    private const string NO_STRING = '';

    /**
     * Returns the value as an int (null reads as 0).
     *
     * @param mixed $value
     *
     * @return int
     */
    public static function toInt(mixed $value): int
    {
        $result = self::NO_INT;

        if (true === is_scalar($value)) {
            $result = (int)$value;
        }

        return $result;
    }

    /**
     * Returns the value as a string (null reads as '').
     *
     * @param mixed $value
     *
     * @return string
     */
    public static function toString(mixed $value): string
    {
        $result = self::NO_STRING;

        if (true === is_scalar($value)) {
            $result = (string)$value;
        }

        return $result;
    }
}
