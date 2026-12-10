<?php

declare(strict_types=1);

namespace App\Stats;

use DateInterval;
use DateTimeImmutable;

/**
 * Holds the review items of one user at one time, the earliest due first, and answers the review page's counts.
 */
final readonly class ReviewSchedule
{
    /**
     * Takes the items in due order and the time the schedule is read at.
     *
     * @param list<ReviewItem> $items
     * @param DateTimeImmutable $now
     */
    public function __construct(
        public array $items,
        public DateTimeImmutable $now,
    ) {
    }

    /**
     * Returns the schedule of the given questions only, in the same order.
     *
     * @param list<int> $questionIds
     *
     * @return self
     */
    public function keeping(array $questionIds): self
    {
        $kept = [];
        $isKept = array_flip($questionIds);

        foreach ($this->items as $item) {
            if (isset($isKept[$item->questionId])) {
                $kept[] = $item;
            }
        }

        return new self($kept, $this->now);
    }

    /**
     * Returns the ids of every question of the schedule.
     *
     * @return list<int>
     */
    public function questionIds(): array
    {
        return array_map(static fn (ReviewItem $item): int => $item->questionId, $this->items);
    }

    /**
     * Returns the items that are due now, the most overdue first.
     *
     * @return list<ReviewItem>
     */
    public function dueItems(): array
    {
        $result = [];

        foreach ($this->items as $item) {
            if ($item->isDueAt($this->now)) {
                $result[] = $item;
            }
        }

        return $result;
    }

    /**
     * Returns how many questions are not due now but come due within the given number of days.
     *
     * @param int $days
     *
     * @return int
     */
    public function upcomingCount(int $days): int
    {
        $result = 0;
        $window = new DateInterval("P{$days}D");
        $windowEnd = $this->now->add($window);

        foreach ($this->items as $item) {
            $isUpcoming = (false === $item->isDueAt($this->now)) && $item->isDueAt($windowEnd);

            if ($isUpcoming) {
                ++$result;
            }
        }

        return $result;
    }

    /**
     * Returns the number of questions per box, every box of the ladder included.
     *
     * @return array<int, int>
     */
    public function boxCounts(): array
    {
        $boxes = array_keys(ReviewRules::BOX_INTERVAL_DAYS);
        $result = array_fill_keys($boxes, 0);

        foreach ($this->items as $item) {
            ++$result[$item->box];
        }

        return $result;
    }
}
