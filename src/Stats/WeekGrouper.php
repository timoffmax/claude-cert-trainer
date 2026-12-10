<?php

declare(strict_types=1);

namespace App\Stats;

use App\Kernel;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Puts UTC times into ISO weeks ("2026-W49") of the app's time zone; the database stores UTC only.
 */
final readonly class WeekGrouper
{
    /** ISO week-numbering year and week number. */
    private const string WEEK_FORMAT = 'o-\WW';

    private const string ONE_WEEK = 'P1W';

    private DateTimeZone $timezone;

    /**
     * Takes the time zone the pages group by.
     *
     * @param string $timezoneName
     */
    public function __construct(#[Autowire(param: 'app.timezone')] string $timezoneName)
    {
        $this->timezone = new DateTimeZone($timezoneName);
    }

    /**
     * Returns the ISO week of a UTC time written as the database stores it ("Y-m-d H:i" or "Y-m-d H:i:s").
     *
     * @param string $utcTime
     *
     * @return string
     */
    public function weekOf(string $utcTime): string
    {
        $utc = new DateTimeZone(Kernel::TIME_ZONE);
        $time = new DateTimeImmutable($utcTime, $utc);
        $localTime = $time->setTimezone($this->timezone);

        return $localTime->format(self::WEEK_FORMAT);
    }

    /**
     * Returns the given number of ISO weeks that end with the week of now, oldest first.
     *
     * @param DateTimeImmutable $now
     * @param int $count
     *
     * @return list<string>
     */
    public function recentWeeks(DateTimeImmutable $now, int $count): array
    {
        $newestFirst = [];
        $localNow = $now->setTimezone($this->timezone);
        $week = new DateInterval(self::ONE_WEEK);
        $time = $localNow;

        for ($index = 0; $index < $count; ++$index) {
            $newestFirst[] = $time->format(self::WEEK_FORMAT);
            $time = $time->sub($week);
        }

        $result = array_reverse($newestFirst);

        return $result;
    }

    /**
     * @return DateTimeZone
     */
    public function getTimezone(): DateTimeZone
    {
        return $this->timezone;
    }
}
