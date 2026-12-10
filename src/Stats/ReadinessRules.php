<?php

declare(strict_types=1);

namespace App\Stats;

use App\Enum\Certification;

/**
 * Holds the readiness numbers: the questions a topic needs for a state, and the band around the unofficial pass line.
 */
final readonly class ReadinessRules
{
    /** A topic with fewer questions behind its latest-answer accuracy has no state. */
    public const int MIN_QUESTIONS = 10;

    /** The borderline band reaches this many percentage points below and above the pass line. */
    public const int BORDERLINE_MARGIN_POINTS = 5;

    /**
     * Returns the latest-answer accuracy below which a topic of the certification is at risk.
     *
     * @param Certification $certification
     *
     * @return int
     */
    public static function atRiskBelow(Certification $certification): int
    {
        return $certification->passMarkPercent() - self::BORDERLINE_MARGIN_POINTS;
    }

    /**
     * Returns the latest-answer accuracy from which a topic of the certification is ready.
     *
     * @param Certification $certification
     *
     * @return int
     */
    public static function readyFrom(Certification $certification): int
    {
        return $certification->passMarkPercent() + self::BORDERLINE_MARGIN_POINTS;
    }
}
