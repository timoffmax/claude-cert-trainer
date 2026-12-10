<?php

declare(strict_types=1);

namespace App\Command;

use App\Backup\BackupKind;
use App\Backup\BackupReport;
use App\Backup\BackupStatus;
use App\Backup\DatabaseBackup;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Backs up the database (VACUUM INTO, integrity_check) with a fixes export next to a daily copy, and keeps the newest copies.
 */
#[AsCommand(
    name: 'app:db:backup',
    description: 'Copy the database with VACUUM INTO, check the copy, export the fixes and keep the newest ' . DatabaseBackup::KEEP_COUNT,
)]
final readonly class DbBackupCommand
{
    private const string PROBLEM_SEPARATOR = '; ';

    /**
     * Takes the backup service and the default backup folder.
     *
     * @param DatabaseBackup $databaseBackup
     * @param string $backupDirectory
     */
    public function __construct(
        private DatabaseBackup $databaseBackup,
        #[Autowire(param: 'app.backup_dir')]
        private string $backupDirectory,
    ) {
    }

    /**
     * Runs one backup and prints what it wrote; a failed check or write exits non-zero.
     *
     * @param OutputInterface $output
     * @param string|null $directory
     * @param bool $isPreStart
     *
     * @return int
     */
    public function __invoke(
        OutputInterface $output,
        #[Option(description: 'The backup folder (default: BACKUP_DIR)', name: 'dir')]
        ?string $directory = null,
        #[Option(description: 'A copy before a unit start, with no fixes export: kept in its own folder, never prunes the daily copies', name: 'pre-start')]
        bool $isPreStart = false,
    ): int {
        $targetDirectory = $directory ?? $this->backupDirectory;
        $kind = match ($isPreStart) {
            true => BackupKind::PreStart,
            false => BackupKind::Daily,
        };
        $report = $this->databaseBackup->run($targetDirectory, $kind);
        $keepCount = $this->databaseBackup->keepCount($kind);
        $lines = $this->reportLines($report, $targetDirectory, $keepCount);
        $output->writeln($lines);

        return match ($report->status->isSuccess()) {
            true => Command::SUCCESS,
            false => Command::FAILURE,
        };
    }

    /**
     * Returns the lines that describe the run.
     *
     * @param BackupReport $report
     * @param string $directory
     * @param int $keepCount
     *
     * @return list<string>
     */
    private function reportLines(BackupReport $report, string $directory, int $keepCount): array
    {
        $problems = implode(self::PROBLEM_SEPARATOR, $report->problems);

        return match ($report->status) {
            BackupStatus::NoDatabase => ['No database file yet: nothing to back up.'],
            BackupStatus::IntegrityFailed => ["The copy failed integrity_check and was deleted: {$problems}"],
            BackupStatus::FixesNotWritten => [
                "Database copied to {$report->databaseFile}.",
                "Could not write the fixes export in {$directory}.",
            ],
            BackupStatus::Created => $this->createdLines($report, $keepCount),
        };
    }

    /**
     * Returns the lines of a created backup; a pre-start copy has no fixes export.
     *
     * @param BackupReport $report
     * @param int $keepCount
     *
     * @return list<string>
     */
    private function createdLines(BackupReport $report, int $keepCount): array
    {
        $prunedCount = count($report->prunedStamps);
        $result = ["Database copied to {$report->databaseFile} (integrity_check: ok)."];

        if (null !== $report->fixesFile) {
            $result[] = "Fixes exported to {$report->fixesFile}.";
        }

        $result[] = "Removed {$prunedCount} old backup(s); the newest {$keepCount} stay.";

        return $result;
    }
}
