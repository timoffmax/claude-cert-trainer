<?php

declare(strict_types=1);

namespace App\Tests\Backup;

use App\Backup\BackupKind;
use App\Backup\BackupStatus;
use App\Backup\DatabaseBackup;
use App\Backup\IntegrityChecker;
use App\Backup\SqliteIntegrityChecker;
use App\Command\DbBackupCommand;
use App\File\AtomicFileWriter;
use App\Fix\FixExporter;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\QuestionFactoryTrait;
use App\Tests\TempDirectoryTrait;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\KernelInterface;

final class DatabaseBackupTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use MigratedDatabaseTrait;
    use QuestionFactoryTrait;
    use TempDirectoryTrait;

    private KernelInterface $bootedKernel;

    private Connection $connection;

    private string $directory;

    protected function setUp(): void
    {
        $this->bootedKernel = self::bootKernel();
        $this->connection = $this->resetDatabase($this->bootedKernel);
        self::mockTime(new DateTimeImmutable('2026-12-07 03:30:00 UTC'));
        $this->directory = $this->createTempDirectory('backup');
    }

    protected function tearDown(): void
    {
        $this->removeTempDirectory($this->directory);
        parent::tearDown();
    }

    public function testCopiesTheCurrentRowsAndExportsTheFixes(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($this->makeQuestion('kept', [true, false]));
        $entityManager->flush();

        $report = $this->backup()->run($this->directory);

        self::assertSame(BackupStatus::Created, $report->status);
        self::assertSame("{$this->directory}/cert-20261207T033000Z.sqlite", $report->databaseFile);
        self::assertSame("{$this->directory}/fixes-20261207T033000Z.json", $report->fixesFile);
        self::assertSame([], $report->prunedStamps);
        self::assertSame(['cert-20261207T033000Z.sqlite', 'fixes-20261207T033000Z.json'], $this->names());

        $copy = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $report->databaseFile]);
        $count = $copy->fetchOne('SELECT COUNT(*) FROM question');
        self::assertIsNumeric($count);
        self::assertSame(1, (int)$count);
        $copy->close();

        $fixes = json_decode((string)file_get_contents($report->fixesFile), associative: true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($fixes);
        self::assertSame([], $fixes['fixes']);
    }

    public function testCreatesTheFolderWithOwnerOnlyAccess(): void
    {
        $folder = "{$this->directory}/nested/backups";

        $report = $this->backup()->run($folder);

        self::assertSame(BackupStatus::Created, $report->status);
        self::assertSame(0o700, fileperms($folder) & 0o777);
    }

    public function testKeepsTheNewestFourteenBackups(): void
    {
        for ($day = 1; $day <= 15; ++$day) {
            $stamp = sprintf('202611%02dT033000Z', $day);
            touch("{$this->directory}/cert-{$stamp}.sqlite");
            touch("{$this->directory}/fixes-{$stamp}.json");
        }

        touch("{$this->directory}/notes.txt");
        touch("{$this->directory}/cert-20200101T000000Z.json");

        $report = $this->backup()->run($this->directory);

        self::assertSame(['20261102T033000Z', '20261101T033000Z'], $report->prunedStamps);
        $names = $this->names();
        self::assertNotContains('cert-20261101T033000Z.sqlite', $names);
        self::assertNotContains('fixes-20261102T033000Z.json', $names);
        self::assertContains('cert-20261103T033000Z.sqlite', $names);
        self::assertContains('cert-20261207T033000Z.sqlite', $names);
        self::assertContains('notes.txt', $names);
        self::assertContains('cert-20200101T000000Z.json', $names);
        self::assertCount(DatabaseBackup::KEEP_COUNT * 2 + 2, $names);
    }

    public function testDoesNothingWithoutADatabaseFile(): void
    {
        $missing = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => "{$this->directory}/missing.sqlite"]);
        $backup = new DatabaseBackup(
            $missing,
            self::getContainer()->get(FixExporter::class),
            new AtomicFileWriter(),
            new SqliteIntegrityChecker(),
            new MockClock(),
        );
        $folder = "{$this->directory}/backups";

        $report = $backup->run($folder);

        self::assertSame(BackupStatus::NoDatabase, $report->status);
        self::assertTrue($report->status->isSuccess());
        self::assertDirectoryDoesNotExist($folder);
        self::assertFileDoesNotExist("{$this->directory}/missing.sqlite");
    }

    public function testCommandPrintsTheFilesAndSucceeds(): void
    {
        $application = new Application($this->bootedKernel);
        $tester = new CommandTester($application->find('app:db:backup'));

        self::assertSame(Command::SUCCESS, $tester->execute(['--dir' => $this->directory]));

        $display = $tester->getDisplay();
        self::assertStringContainsString("Database copied to {$this->directory}/cert-20261207T033000Z.sqlite (integrity_check: ok).", $display);
        self::assertStringContainsString("Fixes exported to {$this->directory}/fixes-20261207T033000Z.json.", $display);
        self::assertStringContainsString('Removed 0 old backup(s); the newest 14 stay.', $display);
    }

    public function testFailedIntegrityCheckKeepsNoCopyAndPrunesNothing(): void
    {
        $this->seedStamps($this->directory, '202611', 15);
        $before = $this->names();

        $report = $this->failingCheckBackup()->run($this->directory);

        self::assertSame(BackupStatus::IntegrityFailed, $report->status);
        self::assertSame(['page 3 is damaged'], $report->problems);
        self::assertNull($report->databaseFile);
        self::assertFileDoesNotExist("{$this->directory}/cert-20261207T033000Z.sqlite");
        self::assertFileDoesNotExist("{$this->directory}/cert-20261207T033000Z.sqlite.tmp");
        self::assertSame($before, $this->names());
    }

    public function testCommandFailsWhenTheIntegrityCheckFails(): void
    {
        $application = new ConsoleApplication();
        $application->addCommand(new DbBackupCommand($this->failingCheckBackup(), $this->directory));
        $tester = new CommandTester($application->find('app:db:backup'));

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('The copy failed integrity_check and was deleted: page 3 is damaged', $tester->getDisplay());
        self::assertSame([], $this->names());
    }

    public function testFailedFixesWriteKeepsTheCopyAndPrunesNothing(): void
    {
        $this->seedStamps($this->directory, '202611', 15);
        mkdir("{$this->directory}/fixes-20261207T033000Z.json/blocker", recursive: true);
        $before = $this->names();

        $report = $this->backup()->run($this->directory);

        self::assertSame(BackupStatus::FixesNotWritten, $report->status);
        self::assertSame("{$this->directory}/cert-20261207T033000Z.sqlite", $report->databaseFile);
        self::assertSame([], $report->prunedStamps);
        self::assertFileExists("{$this->directory}/cert-20261207T033000Z.sqlite");
        self::assertFileDoesNotExist("{$this->directory}/fixes-20261207T033000Z.json.tmp");
        $expected = [...$before, 'cert-20261207T033000Z.sqlite'];
        sort($expected);
        self::assertSame($expected, $this->names());
    }

    public function testCommandFailsWhenTheFixesExportFails(): void
    {
        mkdir("{$this->directory}/fixes-20261207T033000Z.json/blocker", recursive: true);
        $application = new Application($this->bootedKernel);
        $tester = new CommandTester($application->find('app:db:backup'));

        self::assertSame(Command::FAILURE, $tester->execute(['--dir' => $this->directory]));
        self::assertStringContainsString("Could not write the fixes export in {$this->directory}.", $tester->getDisplay());
    }

    public function testPreStartRunNeverRemovesDailyCopies(): void
    {
        $preStart = "{$this->directory}/" . DatabaseBackup::PRE_START_DIRECTORY;
        mkdir($preStart);
        $this->seedStamps($this->directory, '202611', 20);
        $this->seedStamps($preStart, '202612', 5);
        $dailyBefore = $this->names();
        $databaseFile = null;

        for ($minute = 0; $minute < 7; ++$minute) {
            self::mockTime(new DateTimeImmutable("2026-12-07 03:0{$minute}:00 UTC"));
            $report = $this->backup()->run($this->directory, BackupKind::PreStart);
            self::assertSame(BackupStatus::Created, $report->status);
            $databaseFile = $report->databaseFile;
        }

        self::assertSame("{$preStart}/cert-20261207T030600Z.sqlite", $databaseFile);
        self::assertSame($dailyBefore, $this->names());
        $preStartNames = array_values(array_diff(scandir($preStart), ['.', '..']));
        // The 7 new copies come without a fixes export; 3 seeded pairs fill the 10 kept stamps.
        self::assertCount(7 + 3 * 2, $preStartNames);
        self::assertNotContains('cert-20261202T033000Z.sqlite', $preStartNames);
        self::assertContains('cert-20261203T033000Z.sqlite', $preStartNames);
    }

    public function testPreStartCopyWorksWhileTheMappingIsAheadOfTheSchema(): void
    {
        // A release that maps a new column starts with the old schema: the pre-start copy runs before the migrations.
        $this->connection->executeStatement('ALTER TABLE question_fix RENAME COLUMN note TO note_before_release');

        try {
            $report = $this->backup()->run($this->directory, BackupKind::PreStart);
        } finally {
            $this->connection->executeStatement('ALTER TABLE question_fix RENAME COLUMN note_before_release TO note');
        }

        self::assertSame(BackupStatus::Created, $report->status);
        self::assertNull($report->fixesFile);
        self::assertFileExists("{$this->directory}/pre-start/cert-20261207T033000Z.sqlite");
        self::assertSame(['cert-20261207T033000Z.sqlite'], array_values(array_diff(scandir("{$this->directory}/pre-start"), ['.', '..'])));
    }

    public function testCommandPreStartPrintsItsOwnKeepCount(): void
    {
        $application = new Application($this->bootedKernel);
        $tester = new CommandTester($application->find('app:db:backup'));

        self::assertSame(Command::SUCCESS, $tester->execute(['--dir' => $this->directory, '--pre-start' => true]));

        $display = $tester->getDisplay();
        self::assertStringContainsString("Database copied to {$this->directory}/pre-start/cert-20261207T033000Z.sqlite (integrity_check: ok).", $display);
        self::assertStringNotContainsString('Fixes exported', $display);
        self::assertStringContainsString('Removed 0 old backup(s); the newest 10 stay.', $display);
        self::assertSame(['pre-start'], $this->names());
    }

    private function backup(): DatabaseBackup
    {
        return self::getContainer()->get(DatabaseBackup::class);
    }

    private function failingCheckBackup(): DatabaseBackup
    {
        $checker = new class implements IntegrityChecker {
            public function problems(string $file): array
            {
                return ['page 3 is damaged'];
            }
        };

        return new DatabaseBackup(
            $this->connection,
            self::getContainer()->get(FixExporter::class),
            new AtomicFileWriter(),
            $checker,
            Clock::get(),
        );
    }

    private function seedStamps(string $directory, string $month, int $count): void
    {
        for ($day = 1; $day <= $count; ++$day) {
            $stamp = sprintf('%s%02dT033000Z', $month, $day);
            touch("{$directory}/cert-{$stamp}.sqlite");
            touch("{$directory}/fixes-{$stamp}.json");
        }
    }

    /**
     * @return list<string>
     */
    private function names(): array
    {
        return array_values(array_diff(scandir($this->directory), ['.', '..']));
    }
}
