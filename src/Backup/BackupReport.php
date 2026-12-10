<?php

declare(strict_types=1);

namespace App\Backup;

/**
 * The outcome of one backup run: its status, the files it wrote and the old copies it removed.
 */
final readonly class BackupReport
{
    /**
     * Takes the outcome.
     *
     * @param BackupStatus $status
     * @param string|null $databaseFile
     * @param string|null $fixesFile
     * @param list<string> $problems
     * @param list<string> $prunedStamps
     */
    public function __construct(
        public BackupStatus $status,
        public ?string $databaseFile = null,
        public ?string $fixesFile = null,
        public array $problems = [],
        public array $prunedStamps = [],
    ) {
    }
}
