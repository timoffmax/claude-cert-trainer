<?php

declare(strict_types=1);

namespace App\Backup;

/**
 * Says which run made a backup: the daily timer or a unit start; each kind keeps and prunes only its own copies.
 */
enum BackupKind: string
{
    case Daily = 'daily';
    case PreStart = 'pre_start';
}
