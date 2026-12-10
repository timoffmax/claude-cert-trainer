<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;

/**
 * Reads the "YYYY-MM-DD" dates of the bank data files (the doc link map and the answer checks).
 */
final class IsoDate
{
    public const string FORMAT = 'Y-m-d';

    /** "!" sets the time to midnight, so that two reads of one date are equal. */
    private const string PARSE_FORMAT = '!Y-m-d';

    /**
     * Tells whether the value is a real calendar date written as "YYYY-MM-DD".
     *
     * @param mixed $value
     *
     * @return bool
     */
    public static function isValid(mixed $value): bool
    {
        $date = self::parse($value);

        return (null !== $date);
    }

    /**
     * Returns the date of a "YYYY-MM-DD" value, or null when the value is no such date.
     *
     * @param mixed $value
     *
     * @return DateTimeImmutable|null
     */
    public static function parse(mixed $value): ?DateTimeImmutable
    {
        $result = null;
        $text = is_string($value) ? $value : '';
        $date = DateTimeImmutable::createFromFormat(self::PARSE_FORMAT, $text);
        $formatted = (false === $date) ? null : $date->format(self::FORMAT);

        if ((false !== $date) && ($formatted === $text)) {
            $result = $date;
        }

        return $result;
    }
}
