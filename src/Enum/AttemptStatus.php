<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Names the state of an attempt; only finished and expired attempts count in the stats.
 */
enum AttemptStatus: string
{
    case Active = 'active';
    case Finished = 'finished';
    case Expired = 'expired';
    case Abandoned = 'abandoned';

    /**
     * Returns the name the pages show.
     *
     * @return string
     */
    public function label(): string
    {
        return match ($this) {
            self::Active => 'Active',
            self::Finished => 'Finished',
            self::Expired => 'Expired',
            self::Abandoned => 'Abandoned',
        };
    }
}
