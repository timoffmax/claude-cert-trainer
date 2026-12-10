<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Bank\BankImporter;
use App\Command\BankImportCommand;
use App\Enum\Pack;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\TempDirectoryTrait;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;

final class BankImportCommandTest extends KernelTestCase
{
    use MigratedDatabaseTrait;
    use TempDirectoryTrait;

    private const string BANKS = __DIR__ . '/../../banks';

    /** The line of the public pack after a first import: every question is new, whatever their count and the version are. */
    private const string IMPORTED_LINE = '/^claude-architect \\S+: ([1-9]\\d*) questions, \\1 inserted, 0 updated, 0 retired, 0 revived; left out: 0 duplicate, \\d+ out of scope, 0 invalid$/m';

    public function testImportsThenSkipsWithIfChanged(): void
    {
        $tester = $this->tester();
        $packCount = count(Pack::publicPacks());

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        $display = $tester->getDisplay();
        self::assertMatchesRegularExpression(self::IMPORTED_LINE, $display);
        self::assertSame($packCount, substr_count($display, ' questions, '));
        self::assertStringNotContainsString('private', $display);

        self::assertSame(Command::SUCCESS, $tester->execute(['--if-changed' => true]));
        self::assertSame($packCount, substr_count($tester->getDisplay(), 'unchanged since the last import: skipped'));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertSame($packCount, substr_count($tester->getDisplay(), '0 inserted, 0 updated, 0 retired, 0 revived'));
    }

    public function testDryRunSaysSoAndWritesNothing(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true]));

        self::assertSame(count(Pack::publicPacks()), substr_count($tester->getDisplay(), '(dry run, nothing written)'));
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $count = $connection->fetchOne('SELECT COUNT(*) FROM question');
        self::assertIsNumeric($count);
        self::assertSame(0, (int)$count);
    }

    public function testNamesAPrivateFolderItSkipped(): void
    {
        $this->tester();
        $private = $this->createTempDirectory('private');
        mkdir("{$private}/broken");
        file_put_contents("{$private}/broken/SOURCE", "version 1\nformat xml\n");
        $command = new BankImportCommand(self::getContainer()->get(BankImporter::class), self::BANKS, $private);
        $output = new BufferedOutput();

        try {
            $exitCode = $command($output, ifChanged: false, dryRun: true);
        } finally {
            $this->removeTempDirectory($private);
        }

        self::assertSame(Command::SUCCESS, $exitCode);
        $display = $output->fetch();
        self::assertStringContainsString('private broken skipped: 0 questions', $display);
        self::assertStringContainsString('private: skipped the folder broken: ', $display);
        self::assertStringContainsString('names the unknown format "xml"', $display);
    }

    public function testASkipReasonWithConsoleMarkupIsPrintedAsText(): void
    {
        $this->tester();
        $private = $this->createTempDirectory('private');
        mkdir("{$private}/broken");
        file_put_contents("{$private}/broken/SOURCE", "version 1\nformat <fg=nope>\n");
        $command = new BankImportCommand(self::getContainer()->get(BankImporter::class), self::BANKS, $private);
        $output = new BufferedOutput();

        try {
            $exitCode = $command($output, ifChanged: false, dryRun: true);
        } finally {
            $this->removeTempDirectory($private);
        }

        self::assertSame(Command::SUCCESS, $exitCode);
        $display = $output->fetch();
        self::assertStringContainsString('<fg=nope>', $display);
        self::assertStringNotContainsString('\\<fg=nope>', $display);
    }

    private function tester(): CommandTester
    {
        $kernel = self::bootKernel();
        $this->resetDatabase($kernel);
        $application = new Application($kernel);

        return new CommandTester($application->find('app:bank:import'));
    }
}
