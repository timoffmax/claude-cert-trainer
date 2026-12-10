<?php

declare(strict_types=1);

namespace App\Bank;

/**
 * Names what the import does to one question row.
 */
enum ChangeKind
{
    case Insert;
    case Update;
    case Retire;
    case Revive;
    case Unchanged;
}
