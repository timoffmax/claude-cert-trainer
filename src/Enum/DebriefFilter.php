<?php

declare(strict_types=1);

namespace App\Enum;

use App\Quiz\Verdict;

/**
 * Filters the items of an attempt review: all, the mistakes the debrief counts (scored wrong or not known, and
 * unanswered) or the flagged ones.
 */
enum DebriefFilter: string
{
    case All = 'all';
    case Wrong = 'wrong';
    case Flagged = 'flagged';

    /**
     * Returns the name the filter link shows.
     *
     * @return string
     */
    public function label(): string
    {
        return match ($this) {
            self::All => 'All',
            self::Wrong => 'Wrong and unanswered',
            self::Flagged => 'Flagged',
        };
    }

    /**
     * Tells whether the filter shows an item; an unscored wrong answer is no mistake, as in the debrief counts.
     *
     * @param Verdict $verdict
     * @param bool $isFlagged
     * @param bool $wasScored
     *
     * @return bool
     */
    public function keeps(Verdict $verdict, bool $isFlagged, bool $wasScored): bool
    {
        $isCounted = ($wasScored || (Verdict::Unanswered === $verdict));
        $isCountedMistake = ($isCounted && $verdict->isMistake());

        return match ($this) {
            self::All => true,
            self::Wrong => $isCountedMistake,
            self::Flagged => $isFlagged,
        };
    }
}
