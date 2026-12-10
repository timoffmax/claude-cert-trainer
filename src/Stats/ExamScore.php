<?php

declare(strict_types=1);

namespace App\Stats;

use DateTimeImmutable;

/**
 * Holds the score of one closed timed exam.
 */
final readonly class ExamScore
{
    /**
     * Takes the attempt's id, end time (UTC) and scored totals.
     *
     * @param int $attemptId
     * @param DateTimeImmutable $finishedAt
     * @param Accuracy $accuracy
     */
    public function __construct(
        public int $attemptId,
        public DateTimeImmutable $finishedAt,
        public Accuracy $accuracy,
    ) {
    }
}
