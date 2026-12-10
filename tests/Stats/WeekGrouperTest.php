<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Stats\WeekGrouper;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WeekGrouperTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function times(): iterable
    {
        yield 'Sunday night UTC is Monday in Helsinki (winter, UTC+2)' => ['Europe/Helsinki', '2026-12-06 22:30', '2026-W50'];
        yield 'the same time in UTC stays in the Sunday week' => ['UTC', '2026-12-06 22:30', '2026-W49'];
        yield 'before local midnight stays in the Sunday week' => ['Europe/Helsinki', '2026-12-06 21:59', '2026-W49'];
        yield 'summer time is UTC+3' => ['Europe/Helsinki', '2026-06-07 21:30', '2026-W24'];
        yield 'seconds in the stored text' => ['Europe/Helsinki', '2026-12-07 10:00:00', '2026-W50'];
        yield '1 January 2027 belongs to ISO year 2026' => ['Europe/Helsinki', '2027-01-01 10:00', '2026-W53'];
        yield 'a half-hour zone' => ['Asia/Kolkata', '2026-12-06 18:29', '2026-W49'];
        yield 'a half-hour zone past midnight' => ['Asia/Kolkata', '2026-12-06 18:30', '2026-W50'];
    }

    #[DataProvider('times')]
    public function testUtcTimeFallsIntoTheIsoWeekOfTheLocalTime(string $timezone, string $utcTime, string $expected): void
    {
        self::assertSame($expected, new WeekGrouper($timezone)->weekOf($utcTime));
    }

    public function testRecentWeeksEndWithTheLocalWeekOfNowOldestFirstAcrossTheYearEnd(): void
    {
        $now = new DateTimeImmutable('2027-01-03 22:30', new DateTimeZone('UTC'));

        self::assertSame(['2026-W52', '2026-W53', '2027-W01'], new WeekGrouper('Europe/Helsinki')->recentWeeks($now, 3));
        self::assertSame(['2026-W51', '2026-W52', '2026-W53'], new WeekGrouper('UTC')->recentWeeks($now, 3));
    }
}
