<?php

declare(strict_types=1);

namespace App\Stats;

use DateTimeImmutable;

/**
 * Holds the review state of one question: its box, when it is due (UTC) and how often a wrong answer sent it back.
 */
final readonly class ReviewItem
{
    /**
     * Takes the question's state.
     *
     * @param int $questionId
     * @param int $box
     * @param DateTimeImmutable $dueAt
     * @param int $lapses
     */
    public function __construct(
        public int $questionId,
        public int $box,
        public DateTimeImmutable $dueAt,
        public int $lapses,
    ) {
    }

    /**
     * Tells whether the question is due at the given time.
     *
     * @param DateTimeImmutable $now
     *
     * @return bool
     */
    public function isDueAt(DateTimeImmutable $now): bool
    {
        return ($this->dueAt <= $now);
    }
}
