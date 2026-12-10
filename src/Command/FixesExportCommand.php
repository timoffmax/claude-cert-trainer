<?php

declare(strict_types=1);

namespace App\Command;

use App\File\AtomicFileWriter;
use App\Fix\FixExporter;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Writes the JSON copy of every owner fix to a file (through a temp file and a rename) or to stdout.
 */
#[AsCommand(
    name: 'app:fixes:export',
    description: 'Export the owner fixes as JSON, keyed by stable key and answer text',
)]
final readonly class FixesExportCommand
{
    private const string STDOUT = '-';

    /**
     * Takes the exporter and the file writer.
     *
     * @param FixExporter $exporter
     * @param AtomicFileWriter $fileWriter
     */
    public function __construct(
        private FixExporter $exporter,
        private AtomicFileWriter $fileWriter,
    ) {
    }

    /**
     * Exports the fixes; without a file (or with "-") the JSON goes to stdout.
     *
     * @param OutputInterface $output
     * @param string $file
     *
     * @return int
     */
    public function __invoke(
        OutputInterface $output,
        #[Argument(description: 'The file to write; "-" or none writes to stdout')]
        string $file = self::STDOUT,
    ): int {
        $json = $this->exporter->exportJson();
        $result = Command::SUCCESS;

        if (self::STDOUT === $file) {
            $output->write($json, options: OutputInterface::OUTPUT_RAW);
        }

        if (self::STDOUT !== $file) {
            $result = $this->writeFile($output, $file, $json);
        }

        return $result;
    }

    /**
     * Writes the JSON through the atomic writer and says where it went.
     *
     * @param OutputInterface $output
     * @param string $file
     * @param string $json
     *
     * @return int
     */
    private function writeFile(OutputInterface $output, string $file, string $json): int
    {
        $result = Command::FAILURE;
        $isWritten = $this->fileWriter->write($file, $json);

        if ($isWritten) {
            $output->writeln("Wrote the fixes to {$file}.");
            $result = Command::SUCCESS;
        }

        if (false === $isWritten) {
            $output->writeln("Could not write {$file}.");
        }

        return $result;
    }
}
