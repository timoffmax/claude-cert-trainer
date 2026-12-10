<?php

declare(strict_types=1);

namespace App\Stats;

use App\Enum\NextStepKind;

/**
 * Holds the one action the dashboard recommends: its kind and the number of questions behind a review or a drill.
 */
final readonly class NextStep
{
    /**
     * Takes the kind and its count; the count is 0 for a kind without one.
     *
     * @param NextStepKind $kind
     * @param int $count
     */
    public function __construct(
        public NextStepKind $kind,
        public int $count = 0,
    ) {
    }
}
