<?php

declare(strict_types=1);

namespace App\Backup;

/**
 * Says how a backup run ended; only a created backup prunes the old copies.
 */
enum BackupStatus: string
{
    case Created = 'created';
    case NoDatabase = 'no_database';
    case IntegrityFailed = 'integrity_failed';
    case FixesNotWritten = 'fixes_not_written';

    /**
     * Returns whether the run ended as planned (a first start has no database to copy yet).
     *
     * @return bool
     */
    public function isSuccess(): bool
    {
        return match ($this) {
            self::Created, self::NoDatabase => true,
            self::IntegrityFailed, self::FixesNotWritten => false,
        };
    }
}
