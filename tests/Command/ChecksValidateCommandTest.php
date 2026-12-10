<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Bank\BankFolders;
use App\Bank\BankImporter;
use App\Check\CheckValidator;
use App\Command\ChecksValidateCommand;
use App\Enum\Pack;
use App\Tests\BankFixtureTrait;
use App\Tests\CheckDataTrait;
use App\Tests\DatabaseReadTrait;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\TempDirectoryTrait;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\KernelInterface;

final class ChecksValidateCommandTest extends KernelTestCase
{
    use BankFixtureTrait;
    use CheckDataTrait;
    use DatabaseReadTrait;
    use MigratedDatabaseTrait;
    use TempDirectoryTrait;

    private const string OLD_HASH = '1111111111111111111111111111111111111111111111111111111111111111';

    private KernelInterface $bootedKernel;

    private Connection $connection;

    private BankFolders $folders;

    protected function setUp(): void
    {
        $this->bootedKernel = self::bootKernel();
        $this->connection = $this->resetDatabase($this->bootedKernel);
        $this->folders = $this->createFixtureBanks();
        self::getContainer()->get(BankImporter::class)->import([Pack::ClaudeArchitect, Pack::Private], $this->folders, ifChanged: false, dryRun: false);
    }

    protected function tearDown(): void
    {
        $this->removeFixtureBanks($this->folders);
        parent::tearDown();
    }

    public function testValidFilesPassAndAnOutdatedEntryIsOnlyCounted(): void
    {
        $this->writeChecks("{$this->folders->publicDirectory}/checks/claude-architect.json", [
            'claude-architect:ROUT-01' => $this->checkEntry($this->storedContentHash($this->connection, 'claude-architect:ROUT-01')),
            'claude-architect:ROUT-03' => $this->checkEntry(self::OLD_HASH, ['verdict' => 'wrong', 'suggested_keys' => [$this->storedAnswerKey($this->connection, 'claude-architect:ROUT-03', 1)]]),
        ]);
        $this->writeChecks("{$this->folders->privateDirectory}/mine/checks.json", ['private:mine:routing-02' => $this->checkEntry($this->storedContentHash($this->connection, 'private:mine:routing-02'))]);
        $output = new BufferedOutput();

        $exitCode = $this->command()($output);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame(
            "{$this->folders->publicDirectory}/checks/claude-architect.json: 2 entries, 1 outdated, 0 problems\n"
            . "{$this->folders->privateDirectory}/mine/checks.json: 1 entries, 0 outdated, 0 problems\n",
            $output->fetch(),
        );
    }

    public function testNamesEveryProblemAndFails(): void
    {
        $evidence = [['kind' => 'docs', 'url' => 'https://example.com/docs/tool-use', 'label' => 'Another site']];
        $this->writeChecks("{$this->folders->publicDirectory}/checks/claude-architect.json", [
            'claude-architect:ROUT-01' => $this->checkEntry(self::OLD_HASH, ['evidence' => $evidence]),
            'claude-architect:ROUT-03' => $this->checkEntry(self::OLD_HASH, ['verdict' => 'wrong', 'suggested_keys' => ['0123456789ab']]),
            'claude-architect:ROUT-99' => $this->checkEntry(self::OLD_HASH),
            'claude-architect:ROUT-04' => $this->checkEntry(self::OLD_HASH, ['trust' => -1]),
        ]);
        $this->writeChecks("{$this->folders->publicDirectory}/checks/nonsense.json", []);
        file_put_contents("{$this->folders->privateDirectory}/mine/checks.json", '[1]');
        $output = new BufferedOutput();

        $exitCode = $this->command()($output);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertSame(
            [
                "{$this->folders->publicDirectory}/checks/nonsense.json: 0 entries, 0 outdated, 1 problems",
                '  the file name is no public pack',
                "{$this->folders->publicDirectory}/checks/claude-architect.json: 4 entries, 1 outdated, 4 problems",
                '  claude-architect:ROUT-01: an evidence URL must be https on platform.claude.com, code.claude.com, docs.claude.com, claude.com, anthropic.com or modelcontextprotocol.io, with no query',
                '  claude-architect:ROUT-04: trust must be a whole number from 0 to 100',
                '  claude-architect:ROUT-03: the question has no answer with the suggested key 0123456789ab',
                '  claude-architect:ROUT-99: no question of the pack has this key',
                "{$this->folders->privateDirectory}/mine/checks.json: 0 entries, 0 outdated, 1 problems",
                "  the import skips this pack folder: {$this->folders->privateDirectory}/mine/checks.json must hold one JSON object of checks by stable key.",
                '',
            ],
            explode("\n", $output->fetch()),
        );
    }

    public function testADuplicateTheImportLeavesOutIsNamedAndASkippedFolderGetsOneProblem(): void
    {
        $private = $this->folders->privateDirectory;
        mkdir("{$private}/twin");
        copy("{$private}/mine/SOURCE", "{$private}/twin/SOURCE");
        copy("{$private}/mine/tool-design-mcp.json", "{$private}/twin/tool-design-mcp.json");
        $this->writeChecks("{$private}/twin/checks.json", ['private:twin:routing-01' => $this->checkEntry(self::OLD_HASH)]);
        mkdir("{$private}/wrecked");
        file_put_contents("{$private}/wrecked/SOURCE", "version 1\n");
        $this->writeChecks("{$private}/wrecked/checks.json", [
            'private:wrecked:a' => $this->checkEntry(self::OLD_HASH),
            'private:wrecked:b' => $this->checkEntry(self::OLD_HASH),
        ]);
        $output = new BufferedOutput();

        $exitCode = $this->command()($output);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertSame(
            [
                "{$private}/twin/checks.json: 1 entries, 0 outdated, 1 problems",
                '  private:twin:routing-01: the import leaves this question out as a duplicate of an earlier pack or folder',
                "{$private}/wrecked/checks.json: 0 entries, 0 outdated, 1 problems",
                "  the import skips this pack folder: {$private}/wrecked/SOURCE needs a \"format\" line.",
                '',
            ],
            explode("\n", $output->fetch()),
        );
    }

    public function testAPackThatCannotBeReadIsNamed(): void
    {
        $this->writeChecks("{$this->folders->publicDirectory}/checks/claude-architect.json", []);
        unlink("{$this->folders->publicDirectory}/claude-architect/SOURCE");
        $output = new BufferedOutput();

        $exitCode = $this->command()($output);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('needs a "version" line', $output->fetch());
    }

    public function testAPublicCheckFileThatIsNoObjectGetsItsReportAndTheOtherFilesTheirs(): void
    {
        file_put_contents("{$this->folders->publicDirectory}/checks/claude-architect.json", '[1]');
        $this->writeChecks("{$this->folders->privateDirectory}/mine/checks.json", ['private:mine:routing-02' => $this->checkEntry($this->storedContentHash($this->connection, 'private:mine:routing-02'))]);
        $output = new BufferedOutput();

        $exitCode = $this->command()($output);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertSame(
            [
                "{$this->folders->publicDirectory}/checks/claude-architect.json: 0 entries, 0 outdated, 1 problems",
                "  {$this->folders->publicDirectory}/checks/claude-architect.json must hold one JSON object of checks by stable key.",
                "{$this->folders->privateDirectory}/mine/checks.json: 1 entries, 0 outdated, 0 problems",
                '',
            ],
            explode("\n", $output->fetch()),
        );
    }

    public function testABankDataFileTheReaderRefusesIsReportedAsAProblemOfItsCheckFile(): void
    {
        file_put_contents("{$this->folders->publicDirectory}/claude-architect/claude-code.yml", "questions: []\n");
        file_put_contents("{$this->folders->publicDirectory}/checks/claude-architect.json", '{}');
        $output = new BufferedOutput();

        $exitCode = $this->command()($output);

        self::assertSame(Command::FAILURE, $exitCode);
        $display = $output->fetch();
        self::assertStringContainsString("{$this->folders->publicDirectory}/checks/claude-architect.json: 0 entries, 0 outdated, 1 problems", $display);
        self::assertStringContainsString("  {$this->folders->publicDirectory}/claude-architect/claude-code.yml needs a \"categories\" list.", $display);
    }

    public function testAProblemWithConsoleMarkupIsPrintedAsText(): void
    {
        $this->writeChecks("{$this->folders->publicDirectory}/checks/claude-architect.json", ['claude-architect:<fg=nope>' => $this->checkEntry('0000')]);
        $output = new BufferedOutput();

        $exitCode = $this->command()($output);

        self::assertSame(Command::FAILURE, $exitCode);
        $display = $output->fetch();
        self::assertStringContainsString('<fg=nope>', $display);
        self::assertStringNotContainsString('\\<fg=nope>', $display);
    }

    public function testTheConsoleRunsItAndTheCommittedBanksPass(): void
    {
        $tester = new CommandTester(new Application($this->bootedKernel)->find('app:checks:validate'));

        $exitCode = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());
    }

    private function command(): ChecksValidateCommand
    {
        $validator = self::getContainer()->get(CheckValidator::class);

        return new ChecksValidateCommand($validator, $this->folders->publicDirectory, $this->folders->privateDirectory);
    }
}
