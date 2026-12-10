<?php

declare(strict_types=1);

namespace App\Command;

use App\Bank\BankFolders;
use App\Bank\BankImporter;
use App\Bank\ImportReport;
use App\Enum\Pack;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Imports every pack of banks/ (and the private packs of banks-private/, when there are any) into the question table,
 * one transaction per pack.
 */
#[AsCommand(
    name: 'app:bank:import',
    description: 'Import the question banks by stable key',
)]
final readonly class BankImportCommand
{
    /**
     * Takes the importer and the two bank folders.
     *
     * @param BankImporter $importer
     * @param string $banksDirectory
     * @param string $privateBanksDirectory
     */
    public function __construct(
        private BankImporter $importer,
        #[Autowire(param: 'app.banks_dir')]
        private string $banksDirectory,
        #[Autowire(param: 'app.private_banks_dir')]
        private string $privateBanksDirectory,
    ) {
    }

    /**
     * Imports every pack and prints one line of counts per pack, plus one line per skipped private folder and per
     * refused answer check.
     *
     * @param OutputInterface $output
     * @param bool $ifChanged
     * @param bool $dryRun
     *
     * @return int
     */
    public function __invoke(
        OutputInterface $output,
        #[Option(description: 'Skip a pack whose files and import rules match its last import', name: 'if-changed')]
        bool $ifChanged = false,
        #[Option(description: 'Count the changes without writing them', name: 'dry-run')]
        bool $dryRun = false,
    ): int {
        $packs = Pack::cases();
        $folders = new BankFolders($this->banksDirectory, $this->privateBanksDirectory);
        $reports = $this->importer->import($packs, $folders, $ifChanged, $dryRun);

        foreach ($reports as $report) {
            $line = $this->reportLine($report);
            $output->writeln($line);
            $skippedLines = $this->skippedLines($report);
            $output->writeln($skippedLines);
            $refusedLines = $this->refusedCheckLines($report);
            $output->writeln($refusedLines);
        }

        return Command::SUCCESS;
    }

    /**
     * Returns the summary line of one pack.
     *
     * @param ImportReport $report
     *
     * @return string
     */
    private function reportLine(ImportReport $report): string
    {
        $summary = "{$report->pack->value} {$report->version}: {$report->questionCount} questions";
        $writes = "{$report->insertedCount} inserted, {$report->updatedCount} updated";
        $lifecycle = "{$report->retiredCount} retired, {$report->revivedCount} revived";
        $skips = "left out: {$report->duplicateCount} duplicate, {$report->outOfScopeCount} out of scope, {$report->invalidCount} invalid";
        $checks = $this->checksText($report);

        return match (true) {
            $report->isSkipped => "{$summary}, unchanged since the last import: skipped",
            $report->isDryRun => "{$summary}, {$writes}, {$lifecycle}; {$skips}{$checks} (dry run, nothing written)",
            default => "{$summary}, {$writes}, {$lifecycle}; {$skips}{$checks}",
        };
    }

    /**
     * Returns the answer check counts for the summary line, or nothing when the pack has no check file entries.
     *
     * @param ImportReport $report
     *
     * @return string
     */
    private function checksText(ImportReport $report): string
    {
        $result = '';
        $refusedCount = count($report->refusedChecks);
        $entryCount = $report->checkCount + $report->unmatchedCheckCount + $report->unknownKeyCheckCount + $refusedCount;

        if (0 < $entryCount) {
            $attached = "{$report->checkCount} attached ({$report->staleCheckCount} outdated)";
            $unknownKeys = "{$report->unknownKeyCheckCount} with an unknown suggested key";
            $result = "; checks: {$attached}, {$report->unmatchedCheckCount} without a question, {$unknownKeys}, {$refusedCount} refused";
        }

        return $result;
    }

    /**
     * Returns one escaped line per private folder the import skipped, with the reason; its stored questions stay as they are.
     *
     * @param ImportReport $report
     *
     * @return list<string>
     */
    private function skippedLines(ImportReport $report): array
    {
        $result = [];

        foreach ($report->skippedFolders as $skippedFolder) {
            $line = "{$report->pack->value}: skipped the folder {$skippedFolder->name}: {$skippedFolder->reason}";
            $result[] = OutputFormatter::escape($line);
        }

        return $result;
    }

    /**
     * Returns one escaped line per check entry the import refused, with the reason (app:checks:validate tells more).
     *
     * @param ImportReport $report
     *
     * @return list<string>
     */
    private function refusedCheckLines(ImportReport $report): array
    {
        $result = [];

        foreach ($report->refusedChecks as $refused) {
            $line = "{$report->pack->value}: refused the check of {$refused->stableKey}: {$refused->reason}";
            $result[] = OutputFormatter::escape($line);
        }

        return $result;
    }
}
