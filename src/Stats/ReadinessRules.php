<?php

declare(strict_types=1);

namespace App\Stats;

use App\Quiz\ExamRules;

/**
 * Holds the readiness numbers: the questions a topic needs for a state, and the band around the unofficial pass line.
 */
final readonly class ReadinessRules
{
    /** A topic with fewer questions behind its latest-answer accuracy has no state. */
    public const int MIN_QUESTIONS = 10;

    /** The borderline band reaches this many percentage points below and above the pass line. */
    public const int BORDERLINE_MARGIN_POINTS = 5;

    /** A topic is at risk below this latest-answer accuracy. */
    public const int AT_RISK_BELOW_PERCENT = ExamRules::PASS_MARK_PERCENT - self::BORDERLINE_MARGIN_POINTS;

    /** A topic is ready from this latest-answer accuracy. */
    public const int READY_FROM_PERCENT = ExamRules::PASS_MARK_PERCENT + self::BORDERLINE_MARGIN_POINTS;
}
