<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Says what the owner's fix does to a question: disputed and excluded items stop counting, overridden ones use the
 * owner's correct keys.
 */
enum FixStatus: string
{
    case Disputed = 'disputed';
    case Overridden = 'overridden';
    case Excluded = 'excluded';

    /**
     * Returns the name the pages show.
     *
     * @return string
     */
    public function label(): string
    {
        return match ($this) {
            self::Disputed => 'Disputed (asked, not scored)',
            self::Overridden => 'Overridden (your correct answers)',
            self::Excluded => 'Excluded (never asked, not scored)',
        };
    }
}
