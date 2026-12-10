<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Names what a roadmap stage holds: linked items to mark as done, or the practice rows the app builds from the
 * user's statistics.
 */
enum StageKind: string
{
    case Items = 'items';
    case Practice = 'practice';
}
