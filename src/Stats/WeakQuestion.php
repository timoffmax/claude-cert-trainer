<?php

declare(strict_types=1);

namespace App\Stats;

use App\Entity\Question;
use DateTimeImmutable;

/**
 * Holds a weak question with its weak-spot summary, for the weak list and the drill.
 */
final readonly class WeakQuestion
{
    /**
     * Takes the question, its summary and the time of its last wrong answer (UTC).
     *
     * @param Question $question
     * @param WeakSpot $spot
     * @param DateTimeImmutable $lastWrongAt
     */
    public function __construct(
        public Question $question,
        public WeakSpot $spot,
        public DateTimeImmutable $lastWrongAt,
    ) {
    }
}
