<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Filters the questions browser by the owner's fix: none, any, one status, or stale (the question changed since).
 */
enum FixFilter: string
{
    case None = 'none';
    case Any = 'any';
    case Disputed = 'disputed';
    case Overridden = 'overridden';
    case Excluded = 'excluded';
    case Stale = 'stale';

    /**
     * Returns the name the filter shows.
     *
     * @return string
     */
    public function label(): string
    {
        return match ($this) {
            self::None => 'No fix',
            self::Any => 'Any fix',
            self::Disputed => 'Disputed',
            self::Overridden => 'Overridden',
            self::Excluded => 'Excluded',
            self::Stale => 'Stale (needs review)',
        };
    }

    /**
     * Returns the fix status this filter asks for, or null when it asks for no single status.
     *
     * @return FixStatus|null
     */
    public function status(): ?FixStatus
    {
        return match ($this) {
            self::Disputed => FixStatus::Disputed,
            self::Overridden => FixStatus::Overridden,
            self::Excluded => FixStatus::Excluded,
            self::None, self::Any, self::Stale => null,
        };
    }
}
