<?php

declare(strict_types=1);

namespace App\Stats;

use App\Kernel;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Derives the spaced-review schedule from an answer history: a question enters the first box with its first answer, a
 * right answer moves it one box up, a wrong one back to the first. Only its first answer of a local day moves it. Pure.
 */
final readonly class ReviewScheduler
{
    private const string DAY_FORMAT = 'Y-m-d';

    private DateTimeZone $timezone;

    /**
     * Takes the time zone whose days the schedule counts in.
     *
     * @param string $timezoneName
     */
    public function __construct(#[Autowire(param: 'app.timezone')] string $timezoneName)
    {
        $this->timezone = new DateTimeZone($timezoneName);
    }

    /**
     * Returns the schedule of every answered question as read at the given time, the earliest due first (then the most
     * lapses, then the lowest id).
     *
     * @param list<AnswerEvent> $events
     * @param DateTimeImmutable $now
     *
     * @return ReviewSchedule
     */
    public function schedule(array $events, DateTimeImmutable $now): ReviewSchedule
    {
        $items = [];
        $boxes = [];
        $lapses = [];
        $days = [];
        $ordered = $events;
        usort($ordered, static fn (AnswerEvent $left, AnswerEvent $right): int => strcmp($left->answeredAt, $right->answeredAt));

        foreach ($ordered as $event) {
            $questionId = $event->questionId;
            $day = $this->localDayOf($event->answeredAt);
            $lastDay = $days[$questionId] ?? null;

            if ($day !== $lastDay) {
                $box = $boxes[$questionId] ?? ReviewRules::FIRST_BOX;
                $lapseCount = $lapses[$questionId] ?? 0;
                $boxes[$questionId] = $this->nextBox($box, $event->isCorrect);
                $lapses[$questionId] = $this->nextLapses($lapseCount, $event->isCorrect);
                $days[$questionId] = $day;
            }
        }

        foreach ($boxes as $questionId => $box) {
            $dueAt = $this->dueAt($days[$questionId], $box);
            $items[] = new ReviewItem($questionId, $box, $dueAt, $lapses[$questionId]);
        }

        $comparator = $this->compare(...);
        usort($items, $comparator);

        return new ReviewSchedule($items, $now);
    }

    /**
     * Returns the local day ("Y-m-d") of a UTC time written as the database stores it.
     *
     * @param string $utcTime
     *
     * @return string
     */
    private function localDayOf(string $utcTime): string
    {
        $utc = new DateTimeZone(Kernel::TIME_ZONE);
        $time = new DateTimeImmutable($utcTime, $utc);
        $localTime = $time->setTimezone($this->timezone);

        return $localTime->format(self::DAY_FORMAT);
    }

    /**
     * Returns the box after an answer: one up for a right answer (the top box keeps it), the first for a wrong one.
     *
     * @param int $box
     * @param bool $isCorrect
     *
     * @return int
     */
    private function nextBox(int $box, bool $isCorrect): int
    {
        $result = ReviewRules::FIRST_BOX;

        if ($isCorrect) {
            $result = min($box + 1, ReviewRules::TOP_BOX);
        }

        return $result;
    }

    /**
     * Returns the lapses after an answer: a wrong answer adds one.
     *
     * @param int $lapses
     * @param bool $isCorrect
     *
     * @return int
     */
    private function nextLapses(int $lapses, bool $isCorrect): int
    {
        $result = $lapses;

        if (false === $isCorrect) {
            ++$result;
        }

        return $result;
    }

    /**
     * Returns the start (UTC) of the local day that follows the answer's day by the box's interval.
     *
     * @param string $day
     * @param int $box
     *
     * @return DateTimeImmutable
     */
    private function dueAt(string $day, int $box): DateTimeImmutable
    {
        $intervalDays = ReviewRules::BOX_INTERVAL_DAYS[$box];
        $interval = new DateInterval("P{$intervalDays}D");
        $utc = new DateTimeZone(Kernel::TIME_ZONE);
        $dayStart = new DateTimeImmutable($day, $this->timezone);

        return $dayStart->add($interval)->setTimezone($utc);
    }

    /**
     * Orders two items: the earlier due time, then the more lapses, then the lower question id.
     *
     * @param ReviewItem $left
     * @param ReviewItem $right
     *
     * @return int
     */
    private function compare(ReviewItem $left, ReviewItem $right): int
    {
        return [$left->dueAt, $right->lapses, $left->questionId] <=> [$right->dueAt, $left->lapses, $right->questionId];
    }
}
