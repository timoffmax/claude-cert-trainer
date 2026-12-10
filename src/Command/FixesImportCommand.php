<?php

declare(strict_types=1);

namespace App\Command;

use App\Fix\FixImporter;
use App\Fix\FixImportReport;
use App\Fix\InvalidFixFileException;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Reads a fixes JSON file back into question_fix and regrades the changed questions, in one transaction.
 */
#[AsCommand(
    name: 'app:fixes:import',
    description: 'Import owner fixes from a JSON export (by stable key and answer text) and regrade',
)]
final readonly class FixesImportCommand
{
    /** A fixes file far larger than this is no export of this app. */
    private const int MAX_FILE_BYTES = 10_000_000;

    private const int BYTES_PER_MB = 1_000_000;

    private const string OPTION_OVERWRITE_NEWER = 'overwrite-newer';

    /**
     * Takes the importer.
     *
     * @param FixImporter $importer
     */
    public function __construct(private FixImporter $importer)
    {
    }

    /**
     * Imports the file and prints the counts and every skipped entry; a file that cannot be read writes nothing.
     *
     * @param OutputInterface $output
     * @param string $file
     * @param bool $dryRun
     * @param bool $overwriteNewer
     *
     * @return int
     */
    public function __invoke(
        OutputInterface $output,
        #[Argument(description: 'The JSON file that app:fixes:export wrote')]
        string $file,
        #[Option(description: 'Count the changes without writing them', name: 'dry-run')]
        bool $dryRun = false,
        #[Option(description: 'Replace a stored fix that was saved after its entry in the file', name: self::OPTION_OVERWRITE_NEWER)]
        bool $overwriteNewer = false,
    ): int {
        $result = Command::FAILURE;
        $json = $this->read($file);

        if (null === $json) {
            $maxMegabytes = intdiv(self::MAX_FILE_BYTES, self::BYTES_PER_MB);
            $output->writeln("Could not read {$file}, or it is larger than {$maxMegabytes} MB.");
        }

        if (null !== $json) {
            $result = $this->import($output, $json, $dryRun, $overwriteNewer);
        }

        return $result;
    }

    /**
     * Returns the file content, or null when it is missing, unreadable or too large.
     *
     * @param string $file
     *
     * @return string|null
     */
    private function read(string $file): ?string
    {
        $result = null;
        $size = @filesize($file);
        $isReadable = is_file($file) && is_readable($file) && (false !== $size) && (self::MAX_FILE_BYTES >= $size);

        if ($isReadable) {
            $content = file_get_contents($file);
            $result = (false === $content) ? null : $content;
        }

        return $result;
    }

    /**
     * Imports the content and prints the report.
     *
     * @param OutputInterface $output
     * @param string $json
     * @param bool $dryRun
     * @param bool $overwriteNewer
     *
     * @return int
     */
    private function import(OutputInterface $output, string $json, bool $dryRun, bool $overwriteNewer): int
    {
        $result = Command::SUCCESS;

        try {
            $report = $this->importer->importJson($json, $dryRun, $overwriteNewer);
            $this->printReport($output, $report);
        } catch (InvalidFixFileException $exception) {
            $message = $exception->getMessage();
            $output->writeln($message);
            $result = Command::FAILURE;
        }

        return $result;
    }

    /**
     * Prints the counts line, one line per skipped entry and per remark, and how to replace a fix saved after its entry.
     * Reasons and remarks quote the file, so their text is escaped from the console's style tags.
     *
     * @param OutputInterface $output
     * @param FixImportReport $report
     *
     * @return void
     */
    private function printReport(OutputInterface $output, FixImportReport $report): void
    {
        $skippedCount = count($report->skipped);
        $counts = "{$report->createdCount} created, {$report->updatedCount} updated, {$report->unchangedCount} unchanged, {$skippedCount} skipped";
        $line = match ($report->isDryRun) {
            true => "Fixes: {$counts} (dry run, nothing written)",
            false => "Fixes: {$counts}",
        };
        $output->writeln($line);

        foreach ($report->skipped as $reason) {
            $escapedReason = OutputFormatter::escape($reason);
            $output->writeln("Skipped: {$escapedReason}");
        }

        foreach ($report->remarks as $remark) {
            $escapedRemark = OutputFormatter::escape($remark);
            $output->writeln("Note: {$escapedRemark}");
        }

        if (0 < $report->keptNewerCount) {
            $option = self::OPTION_OVERWRITE_NEWER;
            $output->writeln("{$report->keptNewerCount} stored fixes were saved after their entry and stay; --{$option} replaces them.");
        }
    }
}
