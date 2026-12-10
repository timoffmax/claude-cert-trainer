<?php

declare(strict_types=1);

namespace App\Command;

use App\Bank\BankFolders;
use App\Check\CheckFileReport;
use App\Check\CheckValidator;
use App\Enum\Pack;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Validates the answer check files (banks/checks/ and each banks-private/<folder>/checks.json) and names every
 * problem. It never connects.
 */
#[AsCommand(
    name: 'app:checks:validate',
    description: 'Validate the answer check files against their packs',
)]
final readonly class ChecksValidateCommand
{
    /**
     * Takes the validator and the two bank folders.
     *
     * @param CheckValidator $validator
     * @param string $banksDirectory
     * @param string $privateBanksDirectory
     */
    public function __construct(
        private CheckValidator $validator,
        #[Autowire(param: 'app.banks_dir')]
        private string $banksDirectory,
        #[Autowire(param: 'app.private_banks_dir')]
        private string $privateBanksDirectory,
    ) {
    }

    /**
     * Prints one line per check file and one per problem; fails when any file has a problem.
     *
     * @param OutputInterface $output
     *
     * @return int
     */
    public function __invoke(OutputInterface $output): int
    {
        $packs = Pack::cases();
        $folders = new BankFolders($this->banksDirectory, $this->privateBanksDirectory);
        $reports = $this->validator->validate($packs, $folders);

        return $this->printReports($output, $reports);
    }

    /**
     * Prints the reports and returns the exit code: a failure when any report has a problem.
     *
     * @param OutputInterface $output
     * @param list<CheckFileReport> $reports
     *
     * @return int
     */
    private function printReports(OutputInterface $output, array $reports): int
    {
        $result = Command::SUCCESS;

        if ([] === $reports) {
            $output->writeln('No answer check files.');
        }

        foreach ($reports as $report) {
            $problemCount = count($report->problems);
            $shownFile = OutputFormatter::escape($report->file);
            $output->writeln("{$shownFile}: {$report->entryCount} entries, {$report->staleCount} outdated, {$problemCount} problems");

            foreach ($report->problems as $problem) {
                $shownProblem = OutputFormatter::escape($problem);
                $output->writeln("  {$shownProblem}");
            }

            if (0 < $problemCount) {
                $result = Command::FAILURE;
            }
        }

        return $result;
    }
}
