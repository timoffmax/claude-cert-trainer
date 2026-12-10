<?php

declare(strict_types=1);

namespace App\Tests\Check;

use App\Bank\BankFolders;
use App\Check\CheckEntryParser;
use App\Check\CheckFileReader;
use App\Check\EvidenceUrlRules;
use App\Check\RefusedCheck;
use App\Enum\Pack;
use App\Tests\CheckDataTrait;
use App\Tests\TempDirectoryTrait;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class CheckFileReaderTest extends TestCase
{
    use CheckDataTrait;
    use TempDirectoryTrait;

    private const string PREFIX = 'claude-architect:';

    private const string HASH = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private string $directory;

    private CheckFileReader $reader;

    protected function setUp(): void
    {
        $this->directory = $this->createTempDirectory('checks');
        $this->reader = new CheckFileReader(new CheckEntryParser(new EvidenceUrlRules()));
    }

    protected function tearDown(): void
    {
        $this->removeTempDirectory($this->directory);
    }

    public function testReadsTheUsableEntriesAndNamesTheRefusedOnes(): void
    {
        $file = "{$this->directory}/claude-architect.json";
        $this->writeChecks($file, [
            'claude-architect:D1T1-01' => $this->checkEntry(self::HASH),
            'claude-architect:D1T1-03' => $this->checkEntry(self::HASH, ['trust' => 200]),
            'other:x' => $this->checkEntry(self::HASH),
            'claude-architect:D1T1-04' => $this->checkEntry(self::HASH, ['evidence' => [['kind' => 'docs', 'url' => 'https://example.com/x', 'label' => 'x']]]),
        ]);

        $checks = $this->reader->read($file, self::PREFIX);

        self::assertSame(['claude-architect:D1T1-01'], array_keys($checks->entries));
        self::assertSame(['claude-architect:D1T1-03', 'other:x', 'claude-architect:D1T1-04'], array_map(static fn (RefusedCheck $refused): string => $refused->stableKey, $checks->refused));
        self::assertSame('trust must be a whole number from 0 to 100', $checks->refused[0]->reason);
        self::assertSame('the key must be a stable key of this pack ("claude-architect:...")', $checks->refused[1]->reason);
        self::assertStringStartsWith('an evidence URL must be https on platform.claude.com', $checks->refused[2]->reason);
        self::assertSame(hash_file('sha256', $file), $checks->fingerprint);
    }

    public function testAMissingFileHoldsNoChecksAndAnEmptyObjectIsFine(): void
    {
        $missing = $this->reader->read("{$this->directory}/none.json", self::PREFIX);
        file_put_contents("{$this->directory}/empty.json", '{}');
        $empty = $this->reader->read("{$this->directory}/empty.json", self::PREFIX);

        self::assertSame([], $missing->entries);
        self::assertSame('none', $missing->fingerprint);
        self::assertSame([], $missing->refused);
        self::assertSame([], $empty->entries);
        self::assertSame(hash('sha256', '{}'), $empty->fingerprint);
    }

    public function testAFileThatIsNoJsonObjectFails(): void
    {
        file_put_contents("{$this->directory}/list.json", '[{"a": 1}]');

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIsOrContains('must hold one JSON object of checks by stable key');

        $this->reader->read("{$this->directory}/list.json", self::PREFIX);
    }

    public function testAFileThatIsNoJsonFails(): void
    {
        file_put_contents("{$this->directory}/broken.json", '{"a":');

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIsOrContains('is no valid JSON');

        $this->reader->read("{$this->directory}/broken.json", self::PREFIX);
    }

    public function testAFileAboveTheSizeLimitFailsBeforeItIsRead(): void
    {
        $file = "{$this->directory}/large.json";
        file_put_contents($file, str_repeat(' ', CheckFileReader::MAX_FILE_BYTES + 1));

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIsOrContains('more than the 8388608 that a check file may hold');

        $this->reader->read($file, self::PREFIX);
    }

    public function testAnUnreadableFileFails(): void
    {
        $file = "{$this->directory}/locked.json";
        file_put_contents($file, '{}');
        chmod($file, 0o000);

        try {
            if (is_readable($file)) {
                self::markTestSkipped('This user reads every file (root).');
            }

            $this->expectException(UnexpectedValueException::class);
            $this->expectExceptionMessageIsOrContains("Cannot read {$file}.");
            $this->reader->read($file, self::PREFIX);
        } finally {
            chmod($file, 0o600);
        }
    }

    public function testNamesTheCheckFilesOfThePacks(): void
    {
        mkdir("{$this->directory}/mine");
        mkdir("{$this->directory}/.hidden");
        file_put_contents("{$this->directory}/doc-links.json", '{}');
        $folders = new BankFolders('/banks', $this->directory);

        self::assertSame('/banks/checks/claude-architect.json', $this->reader->publicFile($folders, Pack::ClaudeArchitect));
        self::assertSame("{$this->directory}/mine/checks.json", $this->reader->privateFile("{$this->directory}/mine"));
        self::assertSame(["{$this->directory}/mine/checks.json" => 'private:mine:'], $this->reader->privateFiles($this->directory));
        self::assertSame([], $this->reader->privateFiles("{$this->directory}/missing"));
    }
}
