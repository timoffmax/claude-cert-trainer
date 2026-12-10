<?php

declare(strict_types=1);

namespace App\Stats;

/**
 * Holds the weak-spot numbers: the right answers in a row that end a weak spot, and the default drill length.
 */
final readonly class DrillRules
{
    /** A question stays weak until this many right answers in a row follow its last wrong answer. */
    public const int DRILL_EXIT_STREAK = 2;

    public const int DEFAULT_DRILL_LENGTH = 20;
}
