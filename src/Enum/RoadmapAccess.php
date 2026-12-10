<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Names who can open the page of a roadmap item: everybody, or only an account of a Claude Partner Network
 * organisation.
 */
enum RoadmapAccess: string
{
    case Public = 'public';
    case Partner = 'partner';

    /**
     * Returns the mark the roadmap page shows next to the item.
     *
     * @return string
     */
    public function label(): string
    {
        return match ($this) {
            self::Public => 'Public',
            self::Partner => 'Partner',
        };
    }
}
