<?php

declare(strict_types=1);

namespace App\Tests\Bank;

use App\Bank\BankFolders;
use App\Bank\DocLinkMapper;
use App\Bank\PackReader;
use App\Bank\QuestionBuilder;
use App\Bank\Reader\CategoriesYamlReader;
use App\Bank\Reader\ChoicesJsonReader;
use App\DocLink\DocLinkMapFile;
use App\Enum\Pack;
use App\Tests\TempDirectoryTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use UnexpectedValueException;

final class PackReaderTest extends KernelTestCase
{
    use TempDirectoryTrait;
    private const int LOCKED_MODE = 0o000;

    private const int OWNER_FILE_MODE = 0o600;

    private const int OWNER_FOLDER_MODE = 0o700;

    private const string REAL_BANKS = __DIR__ . '/../../banks';

    private const string FIXTURES = __DIR__ . '/../Fixtures/banks';

    private const string NO_PRIVATE_BANKS = __DIR__ . '/../Fixtures/no-private-banks';

    /**
     * @return iterable<string, array{Pack}>
     */
    public static function publicPacks(): iterable
    {
        foreach (Pack::cases() as $pack) {
            if (Pack::Private !== $pack) {
                yield $pack->value => [$pack];
            }
        }
    }

    #[DataProvider('publicPacks')]
    public function testFilesHashCoversTheFilesAndEveryRuleFingerprint(Pack $pack): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $directory = self::REAL_BANKS . "/{$pack->value}";
        $format = QuestionBuilder::FORMAT_VERSION;
        $docLinks = $container->get(DocLinkMapFile::class)->load(self::REAL_BANKS . '/doc-links.json');
        $docs = $container->get(DocLinkMapper::class)->fingerprint($docLinks);
        $checksFile = self::REAL_BANKS . "/checks/{$pack->value}.json";
        $checks = is_file($checksFile) ? hash_file('sha256', $checksFile) : 'none';
        $reader = $container->get(CategoriesYamlReader::class);
        $readerFingerprint = $reader->fingerprint();
        $lines = ["format {$format}", "reader {$readerFingerprint}", "docs {$docs}", "checks {$checks}"];

        foreach ($reader->files($directory) as $file) {
            $name = substr($file, strlen($directory) + 1);
            $fileHash = hash_file('sha256', $file);
            $lines[] = "{$name} {$fileHash}";
        }

        $contents = $container->get(PackReader::class)->read($pack, new BankFolders(self::REAL_BANKS, self::NO_PRIVATE_BANKS));

        self::assertNotNull($contents);
        self::assertSame(hash('sha256', implode("\n", $lines)), $contents->filesHash);
    }

    public function testReaderFingerprintsDifferPerReader(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $categories = $container->get(CategoriesYamlReader::class)->fingerprint();
        $choices = $container->get(ChoicesJsonReader::class)->fingerprint();

        self::assertNotSame($categories, $choices);
        self::assertSame(64, strlen($categories));
        self::assertSame(64, strlen($choices));
    }

    public function testMissingPrivateFolderReadsAsNoPack(): void
    {
        self::bootKernel();

        $contents = self::getContainer()->get(PackReader::class)->read(Pack::Private, new BankFolders(self::REAL_BANKS, self::NO_PRIVATE_BANKS));

        self::assertNull($contents);
    }

    public function testPrivateFolderWithoutAPackReadsAsAnEmptyPack(): void
    {
        self::bootKernel();
        $private = $this->createTempDirectory('private');
        file_put_contents("{$private}/notes.txt", "not a pack\n");

        try {
            $contents = self::getContainer()->get(PackReader::class)->read(Pack::Private, new BankFolders(self::REAL_BANKS, $private));
        } finally {
            $this->removeTempDirectory($private);
        }

        self::assertNotNull($contents);
        self::assertSame([], $contents->questions);
        self::assertSame([], $contents->skippedFolders);
        self::assertSame('none', $contents->version);
    }

    public function testPrivateFolderJoinsItsPacksWithPrefixedIdsInBothFormats(): void
    {
        self::bootKernel();
        $private = $this->createTempDirectory('private');
        $this->copyPrivatePack('choices', "{$private}/beta", "version 2\nformat choices-json\n");
        $this->copyPrivatePack('categories', "{$private}/alpha", "version 1\nformat categories-yaml\n");

        try {
            $contents = self::getContainer()->get(PackReader::class)->read(Pack::Private, new BankFolders(self::REAL_BANKS, $private));
        } finally {
            $this->removeTempDirectory($private);
        }

        self::assertNotNull($contents);
        self::assertSame(Pack::Private, $contents->pack);
        self::assertSame('alpha 1, beta 2', $contents->version);
        $ids = array_map(static fn ($question): string => $question->sourceId, $contents->questions);
        self::assertSame(['alpha:PHP-01', 'alpha:ROUT-01', 'alpha:ROUT-03', 'beta:routing-01', 'beta:routing-02'], $ids);
        self::assertSame(1, $contents->outOfScopeCount);
        self::assertSame(2, $contents->invalidCount);
    }

    public function testUnreadablePrivateFoldersAreSkippedAndNamedNextToAGoodOne(): void
    {
        self::bootKernel();
        $private = $this->createTempDirectory('private');
        $this->copyPrivatePack('categories', "{$private}/alpha", "version 1\nformat categories-yaml\n");
        $this->copyPrivatePack('choices', "{$private}/bad-format", "version 2\nformat xml\n");
        $this->copyPrivatePack('choices', "{$private}/no-format", "version 2\n");
        mkdir("{$private}/no-source");
        $this->copyPrivatePack('choices', "{$private}/unknown-topic", "version 4\nformat choices-json\n");
        rename("{$private}/unknown-topic/tool-design-mcp.json", "{$private}/unknown-topic/nonsense.json");

        try {
            $contents = self::getContainer()->get(PackReader::class)->read(Pack::Private, new BankFolders(self::REAL_BANKS, $private));
        } finally {
            $this->removeTempDirectory($private);
        }

        self::assertNotNull($contents);
        self::assertSame('alpha 1, bad-format skipped, no-format skipped, no-source skipped, unknown-topic skipped', $contents->version);
        $ids = array_map(static fn ($question): string => $question->sourceId, $contents->questions);
        self::assertSame(['alpha:PHP-01', 'alpha:ROUT-01', 'alpha:ROUT-03'], $ids);
        $reasons = [];

        foreach ($contents->skippedFolders as $skipped) {
            $reasons[$skipped->name] = $skipped->reason;
        }

        self::assertSame(['bad-format', 'no-format', 'no-source', 'unknown-topic'], array_keys($reasons));
        self::assertStringContainsString('names the unknown format "xml"', $reasons['bad-format']);
        self::assertStringContainsString('needs a "format" line', $reasons['no-format']);
        self::assertStringContainsString('needs a "format" line', $reasons['no-source']);
        self::assertStringContainsString('The topic file "nonsense" has no exam topic.', $reasons['unknown-topic']);
        self::assertSame('unknown-topic:', $contents->skippedFolders[3]->idPrefix);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function textsTheImportCannotUse(): iterable
    {
        yield 'question text' => ['question: !!binary /w==', 'is not valid UTF-8'];
        yield 'answer text' => ["question: 'Which one?'\n        answers:\n          - { value: !!binary /w==, correct: true }", 'is not valid UTF-8'];
        yield 'explanation' => ["question: 'Which one?'\n        explanation: !!binary /w==", 'is not valid UTF-8'];
        yield 'custom tag' => ['question: !custom Which one?', 'Tags support is not enabled'];
    }

    #[DataProvider('textsTheImportCannotUse')]
    public function testPrivateFolderThatTheImportCannotUseIsSkippedNextToAGoodOne(string $questionLines, string $reason): void
    {
        self::bootKernel();
        $private = $this->createTempDirectory('private');
        $this->copyPrivatePack('categories', "{$private}/alpha", "version 1\nformat categories-yaml\n");
        mkdir("{$private}/binary");
        file_put_contents("{$private}/binary/SOURCE", "version 5\nformat categories-yaml\n");
        $answers = str_contains($questionLines, 'answers:') ? '' : "\n        answers:\n          - { value: 'One', correct: true }";
        $yaml = "categories:\n  - name: 'Routing'\n    questions:\n      - id: 'BIN-01'\n        {$questionLines}{$answers}\n";
        file_put_contents("{$private}/binary/tool-design-mcp.yml", $yaml);

        try {
            $contents = self::getContainer()->get(PackReader::class)->read(Pack::Private, new BankFolders(self::REAL_BANKS, $private));
        } finally {
            $this->removeTempDirectory($private);
        }

        self::assertNotNull($contents);
        self::assertSame('alpha 1, binary skipped', $contents->version);
        $ids = array_map(static fn ($question): string => $question->sourceId, $contents->questions);
        self::assertSame(['alpha:PHP-01', 'alpha:ROUT-01', 'alpha:ROUT-03'], $ids);
        self::assertCount(1, $contents->skippedFolders);
        self::assertSame('binary', $contents->skippedFolders[0]->name);
        self::assertStringContainsString($reason, $contents->skippedFolders[0]->reason);
    }

    public function testUnreadablePrivateFolderIsSkippedWithoutAWarning(): void
    {
        self::bootKernel();
        $private = $this->createTempDirectory('private');
        $this->copyPrivatePack('categories', "{$private}/alpha", "version 1\nformat categories-yaml\n");
        $this->copyPrivatePack('choices', "{$private}/locked", "version 2\nformat choices-json\n");
        chmod("{$private}/locked", self::LOCKED_MODE);

        try {
            if (is_readable("{$private}/locked")) {
                self::markTestSkipped('This user reads every folder (root).');
            }

            $contents = self::getContainer()->get(PackReader::class)->read(Pack::Private, new BankFolders(self::REAL_BANKS, $private));
        } finally {
            chmod("{$private}/locked", self::OWNER_FOLDER_MODE);
            $this->removeTempDirectory($private);
        }

        self::assertNotNull($contents);
        self::assertSame('alpha 1, locked skipped', $contents->version);
        self::assertSame("Cannot read {$private}/locked.", $contents->skippedFolders[0]->reason);
    }

    public function testUnreadableFilesSkipTheirFolderAndAFixChangesTheInputHash(): void
    {
        self::bootKernel();
        $private = $this->createTempDirectory('private');
        $this->copyPrivatePack('categories', "{$private}/alpha", "version 1\nformat categories-yaml\n");
        $this->copyPrivatePack('choices', "{$private}/data", "version 2\nformat choices-json\n");
        $this->copyPrivatePack('choices', "{$private}/source", "version 3\nformat choices-json\n");
        $reader = self::getContainer()->get(PackReader::class);
        $folders = new BankFolders(self::REAL_BANKS, $private);
        chmod("{$private}/data/tool-design-mcp.json", self::LOCKED_MODE);
        chmod("{$private}/source/SOURCE", self::LOCKED_MODE);

        try {
            if (is_readable("{$private}/data/tool-design-mcp.json")) {
                self::markTestSkipped('This user reads every file (root).');
            }

            $locked = $reader->read(Pack::Private, $folders);
            chmod("{$private}/data/tool-design-mcp.json", self::OWNER_FILE_MODE);
            chmod("{$private}/source/SOURCE", self::OWNER_FILE_MODE);
            $fixed = $reader->read(Pack::Private, $folders);
        } finally {
            chmod("{$private}/data/tool-design-mcp.json", self::OWNER_FILE_MODE);
            chmod("{$private}/source/SOURCE", self::OWNER_FILE_MODE);
            $this->removeTempDirectory($private);
        }

        self::assertNotNull($locked);
        self::assertSame('alpha 1, data skipped, source skipped', $locked->version);
        self::assertStringContainsString('Cannot read', $locked->skippedFolders[0]->reason);
        self::assertStringContainsString('tool-design-mcp.json', $locked->skippedFolders[0]->reason);
        self::assertStringContainsString('Cannot read', $locked->skippedFolders[1]->reason);
        self::assertStringContainsString('SOURCE', $locked->skippedFolders[1]->reason);
        self::assertNotNull($fixed);
        self::assertSame([], $fixed->skippedFolders);
        self::assertNotSame($locked->filesHash, $fixed->filesHash);
    }

    /**
     * @return iterable<string, array{string, list<string>, string}>
     */
    public static function idsThatCouldShareAKey(): iterable
    {
        yield 'separator in the id' => ['z', ['b:c'], 'holds ":" or "#"'];
        yield 'repeat mark in the id' => ['z', ['x', 'x#2'], 'holds ":" or "#"'];
        yield 'id there twice' => ['z', ['x', 'x'], 'The id "x" is there twice.'];
        yield 'separator in the folder name' => ['z:b', ['c'], 'The folder name "z:b" holds ":"'];
        yield 'pattern character in the folder name' => ['z[1]', ['c'], 'holds a file pattern or escape character'];
        yield 'backslash in the folder name' => ['z\\b', ['c'], 'holds a file pattern or escape character'];
        yield 'key longer than a stable key' => ['z', [str_repeat('x', 71)], 'gives the key "private:z:xxx'];
        yield 'folder name too long for a stable key' => [str_repeat('z', 71), ['c'], 'characters, more than the 80 that a stable key may hold.'];
    }

    /**
     * @param list<string> $ids
     */
    #[DataProvider('idsThatCouldShareAKey')]
    public function testPrivateFolderWhoseIdsCouldShareAKeyIsSkipped(string $folder, array $ids, string $reason): void
    {
        self::bootKernel();
        $private = $this->createTempDirectory('private');
        $this->copyPrivatePack('categories', "{$private}/alpha", "version 1\nformat categories-yaml\n");
        $entries = [];

        foreach ($ids as $index => $id) {
            $entries[] = ['id' => $id, 'type' => 'single', 'stem' => "Question {$index}?", 'choices' => ['Yes', 'No'], 'correct' => [0]];
        }

        mkdir("{$private}/{$folder}");
        file_put_contents("{$private}/{$folder}/SOURCE", "version 2\nformat choices-json\n");
        file_put_contents("{$private}/{$folder}/tool-design-mcp.json", json_encode($entries, JSON_THROW_ON_ERROR));

        try {
            $contents = self::getContainer()->get(PackReader::class)->read(Pack::Private, new BankFolders(self::REAL_BANKS, $private));
        } finally {
            $this->removeTempDirectory($private);
        }

        self::assertNotNull($contents);
        self::assertSame("alpha 1, {$folder} skipped", $contents->version);
        self::assertStringContainsString($reason, $contents->skippedFolders[0]->reason);
        $ids = array_map(static fn ($question): string => $question->sourceId, $contents->questions);
        self::assertSame(['alpha:PHP-01', 'alpha:ROUT-01', 'alpha:ROUT-03'], $ids);
    }

    public function testPrivateDataFileOverTheSizeLimitSkipsItsFolderBeforeItIsRead(): void
    {
        self::bootKernel();
        $private = $this->createTempDirectory('private');
        $this->copyPrivatePack('categories', "{$private}/alpha", "version 1\nformat categories-yaml\n");
        $this->copyPrivatePack('choices', "{$private}/huge", "version 2\nformat choices-json\n");
        $handle = fopen("{$private}/huge/tool-design-mcp.json", 'r+');
        self::assertNotFalse($handle);
        ftruncate($handle, PackReader::MAX_PRIVATE_FILE_BYTES + 1);
        fclose($handle);

        try {
            $contents = self::getContainer()->get(PackReader::class)->read(Pack::Private, new BankFolders(self::REAL_BANKS, $private));
        } finally {
            $this->removeTempDirectory($private);
        }

        self::assertNotNull($contents);
        self::assertSame('alpha 1, huge skipped', $contents->version);
        $limit = PackReader::MAX_PRIVATE_FILE_BYTES;
        self::assertStringContainsString("more than the {$limit} that a private pack file may hold", $contents->skippedFolders[0]->reason);
    }

    public function testPrivateSourceOverTheSizeLimitSkipsItsFolderBeforeItIsRead(): void
    {
        self::bootKernel();
        $private = $this->createTempDirectory('private');
        $this->copyPrivatePack('categories', "{$private}/alpha", "version 1\nformat categories-yaml\n");
        $this->copyPrivatePack('choices', "{$private}/huge", "version 2\nformat choices-json\n");
        $handle = fopen("{$private}/huge/SOURCE", 'r+');
        self::assertNotFalse($handle);
        ftruncate($handle, PackReader::MAX_PRIVATE_FILE_BYTES + 1);
        fclose($handle);

        try {
            $contents = self::getContainer()->get(PackReader::class)->read(Pack::Private, new BankFolders(self::REAL_BANKS, $private));
        } finally {
            $this->removeTempDirectory($private);
        }

        self::assertNotNull($contents);
        self::assertSame('alpha 1, huge skipped', $contents->version);
        self::assertStringContainsString('SOURCE holds', $contents->skippedFolders[0]->reason);
    }

    public function testPrivateFolderWithNoDataFileOfItsFormatIsSkipped(): void
    {
        self::bootKernel();
        $private = $this->createTempDirectory('private');
        $this->copyPrivatePack('categories', "{$private}/alpha", "version 1\nformat categories-yaml\n");
        $this->copyPrivatePack('categories', "{$private}/wrong", "version 2\nformat choices-json\n");

        try {
            $contents = self::getContainer()->get(PackReader::class)->read(Pack::Private, new BankFolders(self::REAL_BANKS, $private));
        } finally {
            $this->removeTempDirectory($private);
        }

        self::assertNotNull($contents);
        self::assertSame('alpha 1, wrong skipped', $contents->version);
        self::assertSame('The folder "wrong" holds no data file of the format "choices-json".', $contents->skippedFolders[0]->reason);
    }

    public function testFixedSkippedFolderChangesTheInputHash(): void
    {
        self::bootKernel();
        $private = $this->createTempDirectory('private');
        $this->copyPrivatePack('choices', "{$private}/beta", "version 2\nformat xml\n");
        $reader = self::getContainer()->get(PackReader::class);
        $folders = new BankFolders(self::REAL_BANKS, $private);

        try {
            $broken = $reader->read(Pack::Private, $folders);
            file_put_contents("{$private}/beta/SOURCE", "version 2\nformat choices-json\n");
            $fixed = $reader->read(Pack::Private, $folders);
        } finally {
            $this->removeTempDirectory($private);
        }

        self::assertNotNull($broken);
        self::assertNotNull($fixed);
        self::assertNotSame($broken->filesHash, $fixed->filesHash);
        self::assertSame([], $fixed->skippedFolders);
    }

    public function testBrokenPublicPackStillFails(): void
    {
        self::bootKernel();
        $banks = $this->createTempDirectory('banks');
        mkdir("{$banks}/claude-architect");
        copy(self::FIXTURES . '/categories/tool-design-mcp.yml', "{$banks}/claude-architect/tool-design-mcp.yml");

        try {
            $this->expectException(UnexpectedValueException::class);
            $this->expectExceptionMessageIsOrContains('needs a "version" line');
            self::getContainer()->get(PackReader::class)->read(Pack::ClaudeArchitect, new BankFolders($banks, self::NO_PRIVATE_BANKS));
        } finally {
            $this->removeTempDirectory($banks);
        }
    }

    public function testPublicPackLeavesOutTheQuestionsOfAnotherCertificationAndCountsThemAsInvalid(): void
    {
        self::bootKernel();
        $banks = $this->createTempDirectory('banks');
        mkdir("{$banks}/claude-developer");
        file_put_contents("{$banks}/claude-developer/SOURCE", "version 1\n");
        copy(self::FIXTURES . '/categories/tool-design-mcp.yml', "{$banks}/claude-developer/tool-design-mcp.yml");
        copy(self::FIXTURES . '/developer/dev-tools-mcp.yml', "{$banks}/claude-developer/dev-tools-mcp.yml");

        try {
            $contents = self::getContainer()->get(PackReader::class)->read(Pack::ClaudeDeveloper, new BankFolders($banks, self::NO_PRIVATE_BANKS));
        } finally {
            $this->removeTempDirectory($banks);
        }

        self::assertNotNull($contents);
        $ids = array_map(static fn ($question): string => $question->sourceId, $contents->questions);
        self::assertSame(['D8O1-01', 'D8O1-02'], $ids);
        self::assertSame(1, $contents->outOfScopeCount);
        self::assertSame(3, $contents->invalidCount);
    }

    private function copyPrivatePack(string $fixture, string $target, string $source): void
    {
        mkdir($target);
        file_put_contents("{$target}/SOURCE", $source);

        foreach ($this->globbed(self::FIXTURES . "/{$fixture}/*") as $file) {
            copy($file, "{$target}/" . basename($file));
        }
    }

    /**
     * @return list<string>
     */
    private function globbed(string $pattern, int $flags = 0): array
    {
        $paths = glob($pattern, $flags);

        return (false === $paths) ? [] : $paths;
    }
}
