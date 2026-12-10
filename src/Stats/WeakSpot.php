<?php

declare(strict_types=1);

namespace App\Stats;

/**
 * Holds one weak question: its wrong answers, the right answers in a row since the last one, and when that was (UTC).
 */
final readonly class WeakSpot
{
    /**
     * Takes the question's history summary.
     *
     * @param int $questionId
     * @param int $wrongCount
     * @param int $rightStreak
     * @param string $lastWrongAt
     */
    public function __construct(
        public int $questionId,
        public int $wrongCount,
        public int $rightStreak,
        public string $lastWrongAt,
    ) {
    }
}
