<?php

declare(strict_types=1);

namespace App\Tests\Bank;

use App\Bank\BankFolders;
use App\Bank\BankImporter;
use App\Bank\ImportReport;
use App\Command\BankImportCommand;
use App\Doctrine\DbValue;
use App\Enum\Pack;
use App\Tests\BankFixtureTrait;
use App\Tests\CheckDataTrait;
use App\Tests\DatabaseReadTrait;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\TempDirectoryTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\BufferedOutput;
use UnexpectedValueException;

final class BankImporterChecksTest extends KernelTestCase
{
    use BankFixtureTrait;
    use CheckDataTrait;
    use DatabaseReadTrait;
    use MigratedDatabaseTrait;
    use TempDirectoryTrait;

    private const array PACKS = [Pack::ClaudeArchitect, Pack::Private];

    private const string OLD_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    private Connection $connection;

    private BankFolders $folders;

    private string $publicChecks;

    private string $privateChecks;

    protected function setUp(): void
    {
        $kernel = self::bootKernel();
        $this->connection = $this->resetDatabase($kernel);
        $this->folders = $this->createFixtureBanks();
        $this->publicChecks = "{$this->folders->publicDirectory}/checks/claude-architect.json";
        $this->privateChecks = "{$this->folders->privateDirectory}/mine/checks.json";
    }

    protected function tearDown(): void
    {
        $this->removeFixtureBanks($this->folders);
        parent::tearDown();
    }

    public function testAttachesTheChecksOfAPublicAndAPrivatePackAndCountsWhatDoesNotFit(): void
    {
        $this->import();
        $this->writeChecks($this->publicChecks, [
            'claude-architect:ROUT-01' => $this->checkEntry($this->storedContentHash($this->connection, 'claude-architect:ROUT-01'), ['verdict' => 'wrong', 'trust' => 10, 'suggested_keys' => [$this->storedAnswerKey($this->connection, 'claude-architect:ROUT-01', 1)]]),
            'claude-architect:ROUT-03' => $this->checkEntry(self::OLD_HASH),
            'claude-architect:ROUT-99' => $this->checkEntry(self::OLD_HASH),
            'claude-architect:ROUT-04' => $this->checkEntry(self::OLD_HASH, ['verdict' => 'fine']),
        ]);
        $this->writeChecks($this->privateChecks, ['private:mine:routing-01' => $this->checkEntry($this->storedContentHash($this->connection, 'private:mine:routing-01'))]);

        $reports = $this->import();

        $public = $reports[Pack::ClaudeArchitect->value];
        self::assertSame([2, 1, 1], [$public->checkCount, $public->staleCheckCount, $public->unmatchedCheckCount]);
        self::assertSame('claude-architect:ROUT-04', $public->refusedChecks[0]->stableKey);
        self::assertSame(0, $public->changeCount());
        self::assertSame([1, 0, 0], [$reports[Pack::Private->value]->checkCount, $reports[Pack::Private->value]->staleCheckCount, $reports[Pack::Private->value]->unmatchedCheckCount]);
        self::assertSame(3, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM question_check'));
        $row = $this->connection->fetchAssociative('SELECT c.* FROM question_check c JOIN question q ON q.id = c.question_id WHERE q.stable_key = ?', ['claude-architect:ROUT-01']);
        self::assertIsArray($row);
        self::assertSame(10, DbValue::toInt($row['trust']));
        self::assertSame('wrong', $row['verdict']);
        self::assertSame('2026-12-08', $row['checked_on']);
        self::assertSame([$this->storedAnswerKey($this->connection, 'claude-architect:ROUT-01', 1)], json_decode(DbValue::toString($row['suggested_keys']), associative: true));
        $evidence = json_decode(DbValue::toString($row['evidence']), associative: true);
        self::assertIsArray($evidence);
        self::assertIsArray($evidence[0]);
        self::assertSame('docs', $evidence[0]['kind']);
    }

    public function testACurrentCheckWithASuggestedKeyTheQuestionLacksIsCountedAndNotAttached(): void
    {
        $this->import();
        $hash = $this->storedContentHash($this->connection, 'claude-architect:ROUT-01');
        $this->writeChecks($this->publicChecks, ['claude-architect:ROUT-01' => $this->checkEntry($hash)]);
        $this->import();
        self::assertSame(1, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM question_check'));

        $this->writeChecks($this->publicChecks, [
            'claude-architect:ROUT-01' => $this->checkEntry($hash, ['verdict' => 'wrong', 'trust' => 10, 'suggested_keys' => ['0123456789ab']]),
            'claude-architect:ROUT-03' => $this->checkEntry(self::OLD_HASH, ['verdict' => 'wrong', 'trust' => 10, 'suggested_keys' => ['0123456789ab']]),
        ]);
        $report = $this->import()[Pack::ClaudeArchitect->value];

        self::assertSame([1, 1, 0, 1], [$report->checkCount, $report->staleCheckCount, $report->unmatchedCheckCount, $report->unknownKeyCheckCount]);
        self::assertSame(0, $this->fetchInt($this->connection, "SELECT COUNT(*) FROM question_check c JOIN question q ON q.id = c.question_id WHERE q.stable_key = 'claude-architect:ROUT-01'"));
        self::assertSame(1, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM question_check'));
    }

    public function testAChangedEntryUpdatesItsRowAndARemovedOneRemovesIt(): void
    {
        $this->import();
        $hash = $this->storedContentHash($this->connection, 'claude-architect:ROUT-01');
        $this->writeChecks($this->publicChecks, ['claude-architect:ROUT-01' => $this->checkEntry($hash), 'claude-architect:ROUT-03' => $this->checkEntry($this->storedContentHash($this->connection, 'claude-architect:ROUT-03'))]);
        $this->import();
        $idBefore = $this->fetchInt($this->connection, 'SELECT id FROM question_check WHERE trust = 92 ORDER BY id LIMIT 1');

        $this->writeChecks($this->publicChecks, ['claude-architect:ROUT-01' => $this->checkEntry($hash, ['trust' => 55, 'checked' => '2026-12-09'])]);
        $this->import();

        self::assertSame(1, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM question_check'));
        self::assertSame($idBefore, $this->fetchInt($this->connection, 'SELECT id FROM question_check'));
        self::assertSame(55, $this->fetchInt($this->connection, 'SELECT trust FROM question_check'));
        self::assertSame('2026-12-09', $this->fetchNullableString($this->connection, 'SELECT checked_on FROM question_check'));
    }

    public function testIfChangedImportsAgainWhenTheChecksOrTheDocLinkMapChange(): void
    {
        $this->import();
        self::assertTrue($this->import(ifChanged: true)[Pack::ClaudeArchitect->value]->isSkipped);

        $this->writeChecks($this->publicChecks, ['claude-architect:ROUT-01' => $this->checkEntry($this->storedContentHash($this->connection, 'claude-architect:ROUT-01'))]);
        $afterChecks = $this->import(ifChanged: true);

        self::assertFalse($afterChecks[Pack::ClaudeArchitect->value]->isSkipped);
        self::assertSame(1, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM question_check'));

        $url = 'https://platform.claude.com/docs/en/agents-and-tools/tool-use/overview';
        file_put_contents("{$this->folders->publicDirectory}/doc-links.json", json_encode([
            'https://symfony.com/doc/8.0/routing.html' => ['url' => $url, 'status' => 'ok', 'checked' => '2026-12-08'],
        ], JSON_THROW_ON_ERROR));
        $afterMap = $this->import(ifChanged: true);

        self::assertFalse($afterMap[Pack::ClaudeArchitect->value]->isSkipped);
        self::assertSame(1, $afterMap[Pack::ClaudeArchitect->value]->updatedCount);
        self::assertSame($url, $this->fetchNullableString($this->connection, "SELECT doc_url FROM question WHERE stable_key = 'claude-architect:ROUT-03'"));
        self::assertSame(1, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM question_check'));

        self::assertTrue($this->import(ifChanged: true)[Pack::Private->value]->isSkipped);
        $this->writeChecks($this->privateChecks, ['private:mine:routing-01' => $this->checkEntry(self::OLD_HASH)]);
        self::assertFalse($this->import(ifChanged: true)[Pack::Private->value]->isSkipped);
    }

    public function testDryRunCountsTheChecksAndWritesNone(): void
    {
        $this->import();
        $this->writeChecks($this->publicChecks, ['claude-architect:ROUT-01' => $this->checkEntry(self::OLD_HASH)]);

        $report = $this->import(dryRun: true)[Pack::ClaudeArchitect->value];

        self::assertSame([1, 1, 0], [$report->checkCount, $report->staleCheckCount, $report->unmatchedCheckCount]);
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM question_check'));
    }

    public function testDocsEvidenceNeedsNoEntryInTheDocLinkMap(): void
    {
        self::assertFileDoesNotExist("{$this->folders->publicDirectory}/doc-links.json");
        $this->writeChecks($this->publicChecks, ['claude-architect:ROUT-01' => $this->checkEntry(self::OLD_HASH)]);

        $report = $this->import()[Pack::ClaudeArchitect->value];

        self::assertSame(1, $report->checkCount);
        self::assertSame([], $report->refusedChecks);
    }

    public function testEvidenceOnAHostOutsideTheAllowListIsRefused(): void
    {
        $evidence = [['kind' => 'docs', 'url' => 'https://symfony.com/doc/8.0/routing.html', 'label' => 'Routing']];
        $this->writeChecks($this->publicChecks, ['claude-architect:ROUT-01' => $this->checkEntry(self::OLD_HASH, ['evidence' => $evidence])]);

        $report = $this->import()[Pack::ClaudeArchitect->value];

        self::assertSame(0, $report->checkCount);
        self::assertSame('claude-architect:ROUT-01', $report->refusedChecks[0]->stableKey);
        self::assertStringContainsString('an evidence URL must be https on platform.claude.com', $report->refusedChecks[0]->reason);
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM question_check'));
    }

    public function testAPrivateCheckFileIsNoTopicFileAndABrokenOneSkipsItsFolder(): void
    {
        $this->writeChecks($this->privateChecks, []);
        self::assertSame(2, $this->import()[Pack::Private->value]->insertedCount);

        file_put_contents($this->privateChecks, '{broken');
        $report = $this->import()[Pack::Private->value];

        self::assertSame('mine', $report->skippedFolders[0]->name);
        self::assertStringContainsString('checks.json is no valid JSON', $report->skippedFolders[0]->reason);
        self::assertSame(0, $report->retiredCount);
    }

    public function testABrokenPublicCheckFileStopsTheImport(): void
    {
        file_put_contents($this->publicChecks, '[1]');

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIsOrContains('must hold one JSON object of checks by stable key');

        $this->import();
    }

    public function testTheImportCommandPrintsTheCheckCountsAndEachRefusedCheck(): void
    {
        $this->writeChecks($this->publicChecks, [
            'claude-architect:ROUT-01' => $this->checkEntry(self::OLD_HASH),
            'claude-architect:ROUT-03' => $this->checkEntry(self::OLD_HASH, ['trust' => 101]),
        ]);
        $output = new BufferedOutput();
        $command = new BankImportCommand(self::getContainer()->get(BankImporter::class), $this->folders->publicDirectory, $this->folders->privateDirectory);

        $exitCode = $command($output);

        self::assertSame(Command::SUCCESS, $exitCode);
        $lines = explode("\n", $output->fetch());
        self::assertSame('claude-architect 1: 2 questions, 2 inserted, 0 updated, 0 retired, 0 revived; left out: 0 duplicate, 1 out of scope, 1 invalid; checks: 1 attached (1 outdated), 0 without a question, 0 with an unknown suggested key, 1 refused', $lines[0]);
        self::assertSame('claude-architect: refused the check of claude-architect:ROUT-03: trust must be a whole number from 0 to 100', $lines[1]);
        self::assertStringStartsWith('claude-developer 1: 0 questions, 0 inserted', $lines[2]);
        self::assertStringStartsWith('private mine 3: 2 questions, 2 inserted', $lines[3]);
        self::assertStringNotContainsString('checks:', $lines[3]);
    }

    /**
     * @return array<string, ImportReport>
     */
    private function import(bool $ifChanged = false, bool $dryRun = false): array
    {
        $result = [];
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        foreach (self::getContainer()->get(BankImporter::class)->import(self::PACKS, $this->folders, $ifChanged, $dryRun) as $report) {
            $result[$report->pack->value] = $report;
        }

        return $result;
    }
}
