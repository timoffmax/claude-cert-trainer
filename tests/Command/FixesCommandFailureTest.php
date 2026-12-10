<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Tests\DatabaseReadTrait;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\TempDirectoryTrait;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\KernelInterface;

final class FixesCommandFailureTest extends KernelTestCase
{
    use DatabaseReadTrait;
    use MigratedDatabaseTrait;
    use TempDirectoryTrait;

    /** One byte above the import's size limit. */
    private const int TOO_LARGE_BYTES = 10_000_001;

    private KernelInterface $bootedKernel;

    private Connection $connection;

    private string $directory;

    protected function setUp(): void
    {
        $this->bootedKernel = self::bootKernel();
        $this->connection = $this->resetDatabase($this->bootedKernel);
        $this->directory = $this->createTempDirectory('fix-commands');
    }

    protected function tearDown(): void
    {
        $this->removeTempDirectory($this->directory);
        parent::tearDown();
    }

    public function testExportIntoAMissingFolderFailsAndLeavesNoFile(): void
    {
        $file = "{$this->directory}/missing/fixes.json";
        $tester = $this->tester('app:fixes:export');

        $exitCode = $tester->execute(['file' => $file]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertSame("Could not write {$file}.\n", $tester->getDisplay());
        self::assertFileDoesNotExist($file);
        self::assertFileDoesNotExist("{$file}.tmp");
    }

    public function testExportWithADashWritesTheJsonToStdout(): void
    {
        $tester = $this->tester('app:fixes:export');

        $exitCode = $tester->execute(['file' => '-']);

        self::assertSame(Command::SUCCESS, $exitCode);
        $data = json_decode($tester->getDisplay(), associative: true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertSame([], $data['fixes'] ?? null);
    }

    public function testImportOfAMissingFileFailsWithTheSizeLimitInTheMessage(): void
    {
        $file = "{$this->directory}/none.json";
        $tester = $this->tester('app:fixes:import');

        $exitCode = $tester->execute(['file' => $file]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertSame("Could not read {$file}, or it is larger than 10 MB.\n", $tester->getDisplay());
    }

    public function testImportOfAFolderFails(): void
    {
        $tester = $this->tester('app:fixes:import');

        $exitCode = $tester->execute(['file' => $this->directory]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringStartsWith("Could not read {$this->directory},", $tester->getDisplay());
    }

    public function testImportOfAFileAboveTheSizeLimitFailsAndWritesNothing(): void
    {
        $file = "{$this->directory}/large.json";
        file_put_contents($file, str_repeat(' ', self::TOO_LARGE_BYTES));
        $tester = $this->tester('app:fixes:import');

        $exitCode = $tester->execute(['file' => $file]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringStartsWith("Could not read {$file},", $tester->getDisplay());
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM question_fix'));
    }

    public function testImportOfAFileThatIsNoJsonFailsWithTheImporterMessage(): void
    {
        $file = "{$this->directory}/broken.json";
        file_put_contents($file, '{not json');
        $tester = $this->tester('app:fixes:import');

        $exitCode = $tester->execute(['file' => $file]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertSame("The file is not valid JSON.\n", $tester->getDisplay());
    }

    public function testImportOfAnEmptyExportReportsZeroCounts(): void
    {
        $file = "{$this->directory}/empty.json";
        $this->tester('app:fixes:export')->execute(['file' => $file]);
        $tester = $this->tester('app:fixes:import');

        $exitCode = $tester->execute(['file' => $file, '--dry-run' => true]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame("Fixes: 0 created, 0 updated, 0 unchanged, 0 skipped (dry run, nothing written)\n", $tester->getDisplay());
    }

    private function tester(string $command): CommandTester
    {
        $application = new Application($this->bootedKernel);

        return new CommandTester($application->find($command));
    }
}
