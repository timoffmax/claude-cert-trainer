<?php

declare(strict_types=1);

namespace App\Backup;

use App\File\AtomicFileWriter;
use App\Fix\FixExporter;
use App\Kernel;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * Copies the live SQLite database with VACUUM INTO, checks the copy, writes the fixes export next to a daily copy and
 * keeps the newest copies of its kind; a copy that fails the check never gets its final name.
 */
final readonly class DatabaseBackup
{
    public const int KEEP_COUNT = 14;

    /** Above StartLimitBurst=5 of claude-cert-trainer.service, so one start loop keeps the copy from before it. */
    public const int PRE_START_KEEP_COUNT = 10;

    /** The pre-start copies live in their own folder, so their pruning never reaches the daily copies. */
    public const string PRE_START_DIRECTORY = 'pre-start';

    public const string DATABASE_PREFIX = 'cert-';

    public const string DATABASE_SUFFIX = '.sqlite';

    public const string FIXES_PREFIX = 'fixes-';

    public const string FIXES_SUFFIX = '.json';

    /** Sorts like the time it names, so the newest copy has the greatest name. */
    private const string STAMP_FORMAT = 'Ymd\THis\Z';

    private const string STAMP_PATTERN = '/^[a-z]+-(?<stamp>\d{8}T\d{6}Z)\.[a-z]+$/';

    private const string STAMP_GROUP = 'stamp';

    private const string TEMP_SUFFIX = '.tmp';

    private const string PARAM_PATH = 'path';

    private const int DIRECTORY_MODE = 0o700;

    private const string VACUUM_INTO_SQL = 'VACUUM INTO ?';

    /**
     * Takes the app connection, the fixes exporter, the file writer, the integrity checker and the clock.
     *
     * @param Connection $connection
     * @param FixExporter $fixExporter
     * @param AtomicFileWriter $fileWriter
     * @param IntegrityChecker $integrityChecker
     * @param ClockInterface $clock
     */
    public function __construct(
        private Connection $connection,
        private FixExporter $fixExporter,
        private AtomicFileWriter $fileWriter,
        private IntegrityChecker $integrityChecker,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Makes one backup of the kind under the folder (created 0700 when missing); with no database file it does nothing.
     *
     * @param string $directory
     * @param BackupKind $kind
     *
     * @return BackupReport
     */
    public function run(string $directory, BackupKind $kind = BackupKind::Daily): BackupReport
    {
        $result = new BackupReport(BackupStatus::NoDatabase);
        $params = $this->connection->getParams();
        $databasePath = $params[self::PARAM_PATH] ?? null;
        $hasDatabase = (is_string($databasePath) && is_file($databasePath));

        if (true === $hasDatabase) {
            $kindDirectory = $this->kindDirectory($directory, $kind);
            $this->ensureDirectory($kindDirectory);
            $result = $this->backUp($kindDirectory, $kind);
        }

        return $result;
    }

    /**
     * Returns how many copies of the kind a run keeps.
     *
     * @param BackupKind $kind
     *
     * @return int
     */
    public function keepCount(BackupKind $kind): int
    {
        return match ($kind) {
            BackupKind::Daily => self::KEEP_COUNT,
            BackupKind::PreStart => self::PRE_START_KEEP_COUNT,
        };
    }

    /**
     * Returns the folder that holds the copies of the kind.
     *
     * @param string $directory
     * @param BackupKind $kind
     *
     * @return string
     */
    private function kindDirectory(string $directory, BackupKind $kind): string
    {
        $preStartDirectory = self::PRE_START_DIRECTORY;

        return match ($kind) {
            BackupKind::Daily => $directory,
            BackupKind::PreStart => "{$directory}/{$preStartDirectory}",
        };
    }

    /**
     * Creates the directory with owner-only access when it does not exist yet.
     *
     * @param string $directory
     *
     * @return void
     */
    private function ensureDirectory(string $directory): void
    {
        if (false === is_dir($directory)) {
            mkdir($directory, self::DIRECTORY_MODE, recursive: true);
        }
    }

    /**
     * Copies and checks the database, then writes the fixes and prunes; each failure stops the run before pruning.
     *
     * @param string $directory
     * @param BackupKind $kind
     *
     * @return BackupReport
     */
    private function backUp(string $directory, BackupKind $kind): BackupReport
    {
        $stamp = $this->stamp();
        $databaseFile = $this->databaseFile($directory, $stamp);
        $problems = $this->copyDatabase($databaseFile);
        $result = new BackupReport(BackupStatus::IntegrityFailed, problems: $problems);

        if ([] === $problems) {
            $result = $this->finish($directory, $stamp, $databaseFile, $kind);
        }

        return $result;
    }

    /**
     * Returns the current UTC time as the backup stamp.
     *
     * @return string
     */
    private function stamp(): string
    {
        $timeZone = new DateTimeZone(Kernel::TIME_ZONE);
        $now = $this->clock->now();
        $utcNow = $now->setTimezone($timeZone);

        return $utcNow->format(self::STAMP_FORMAT);
    }

    /**
     * Returns the path of the database copy for a stamp.
     *
     * @param string $directory
     * @param string $stamp
     *
     * @return string
     */
    private function databaseFile(string $directory, string $stamp): string
    {
        $prefix = self::DATABASE_PREFIX;
        $suffix = self::DATABASE_SUFFIX;

        return "{$directory}/{$prefix}{$stamp}{$suffix}";
    }

    /**
     * Writes the copy to a temp file, checks it and renames it into place; returns the check's problems.
     *
     * @param string $databaseFile
     *
     * @return list<string>
     */
    private function copyDatabase(string $databaseFile): array
    {
        $suffix = self::TEMP_SUFFIX;
        $tempFile = "{$databaseFile}{$suffix}";

        if (true === is_file($tempFile)) {
            unlink($tempFile);
        }

        $this->connection->executeStatement(self::VACUUM_INTO_SQL, [$tempFile]);
        $result = $this->integrityChecker->problems($tempFile);

        if ([] === $result) {
            rename($tempFile, $databaseFile);
        }

        if ([] !== $result) {
            unlink($tempFile);
        }

        return $result;
    }

    /**
     * Writes the fixes export of a daily copy, then removes the copies beyond the keep count of the kind.
     * A pre-start copy runs before the migrations, so it never loads the entities (their mapping may be newer).
     *
     * @param string $directory
     * @param string $stamp
     * @param string $databaseFile
     * @param BackupKind $kind
     *
     * @return BackupReport
     */
    private function finish(string $directory, string $stamp, string $databaseFile, BackupKind $kind): BackupReport
    {
        $isDaily = (BackupKind::Daily === $kind);
        $fixesFile = null;
        $result = new BackupReport(BackupStatus::FixesNotWritten, $databaseFile);

        if (true === $isDaily) {
            $fixesFile = $this->writeFixes($directory, $stamp);
        }

        $isFinished = ((false === $isDaily) || (null !== $fixesFile));

        if (true === $isFinished) {
            $keepCount = $this->keepCount($kind);
            $prunedStamps = $this->prune($directory, $keepCount);
            $result = new BackupReport(BackupStatus::Created, $databaseFile, $fixesFile, prunedStamps: $prunedStamps);
        }

        return $result;
    }

    /**
     * Writes the fixes JSON and returns its path, or null when the write failed.
     *
     * @param string $directory
     * @param string $stamp
     *
     * @return string|null
     */
    private function writeFixes(string $directory, string $stamp): ?string
    {
        $result = null;
        $file = $this->fixesFile($directory, $stamp);
        $json = $this->fixExporter->exportJson();
        $isWritten = $this->fileWriter->write($file, $json);

        if (true === $isWritten) {
            $result = $file;
        }

        return $result;
    }

    /**
     * Returns the path of the fixes export for a stamp.
     *
     * @param string $directory
     * @param string $stamp
     *
     * @return string
     */
    private function fixesFile(string $directory, string $stamp): string
    {
        $prefix = self::FIXES_PREFIX;
        $suffix = self::FIXES_SUFFIX;

        return "{$directory}/{$prefix}{$stamp}{$suffix}";
    }

    /**
     * Removes every copy and export of the folder whose stamp is older than the newest stamps kept; returns those stamps.
     *
     * @param string $directory
     * @param int $keepCount
     *
     * @return list<string>
     */
    private function prune(string $directory, int $keepCount): array
    {
        $filesByStamp = $this->filesByStamp($directory);
        krsort($filesByStamp, SORT_STRING);
        $oldFilesByStamp = array_slice($filesByStamp, $keepCount, preserve_keys: true);

        foreach ($oldFilesByStamp as $files) {
            $this->removeFiles($files);
        }

        return array_map('strval', array_keys($oldFilesByStamp));
    }

    /**
     * Groups the backup files of the folder by their stamp; other files are left out.
     *
     * @param string $directory
     *
     * @return array<string, list<string>>
     */
    private function filesByStamp(string $directory): array
    {
        $result = [];
        $names = scandir($directory);

        foreach ($names as $name) {
            $stamp = $this->stampOf($directory, $name);

            if (null !== $stamp) {
                $result[$stamp][] = "{$directory}/{$name}";
            }
        }

        return $result;
    }

    /**
     * Returns the stamp of a database copy or fixes export name, or null for any other name.
     *
     * @param string $directory
     * @param string $name
     *
     * @return string|null
     */
    private function stampOf(string $directory, string $name): ?string
    {
        $result = null;
        $isMatch = (1 === preg_match(self::STAMP_PATTERN, $name, $matches));
        $stamp = $matches[self::STAMP_GROUP] ?? '';
        $path = "{$directory}/{$name}";
        $databaseFile = $this->databaseFile($directory, $stamp);
        $fixesFile = $this->fixesFile($directory, $stamp);
        $isBackupName = ($isMatch && in_array($path, [$databaseFile, $fixesFile], strict: true));

        if (true === $isBackupName) {
            $result = $stamp;
        }

        return $result;
    }

    /**
     * Deletes the files.
     *
     * @param list<string> $files
     *
     * @return void
     */
    private function removeFiles(array $files): void
    {
        foreach ($files as $file) {
            unlink($file);
        }
    }
}
