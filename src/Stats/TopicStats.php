<?php

declare(strict_types=1);

namespace App\Stats;

use App\Enum\ExamTopic;

/**
 * Holds one exam topic's accuracy (all time, the last 30 days and the 30 days before), its weekly cells, its coverage
 * and its readiness estimate.
 */
final readonly class TopicStats
{
    /**
     * Takes the topic's numbers.
     *
     * @param ExamTopic $topic
     * @param Accuracy $allTime
     * @param Accuracy $recent
     * @param Accuracy $previous
     * @param array<string, Accuracy> $weekCells keyed by ISO week; a week without items has no cell
     * @param int $poolCount
     * @param int $seenCount
     * @param TopicReadiness $readiness
     */
    public function __construct(
        public ExamTopic $topic,
        public Accuracy $allTime,
        public Accuracy $recent,
        public Accuracy $previous,
        public array $weekCells,
        public int $poolCount,
        public int $seenCount,
        public TopicReadiness $readiness,
    ) {
    }

    /**
     * Returns the change in percentage points from the 30 days before to the last 30 days, or null when either is empty.
     *
     * @return int|null
     */
    public function trend(): ?int
    {
        $result = null;
        $recentPercent = $this->recent->percent();
        $previousPercent = $this->previous->percent();

        if ((null !== $recentPercent) && (null !== $previousPercent)) {
            $result = $recentPercent - $previousPercent;
        }

        return $result;
    }

    /**
     * Returns the share of the pool that holds a scored answer, or null for an empty pool.
     *
     * @return int|null
     */
    public function coveragePercent(): ?int
    {
        $coverage = new Accuracy($this->poolCount, $this->seenCount);

        return $coverage->percent();
    }
}
