<?php

declare(strict_types=1);

namespace App\Tests\DocLink;

use App\DocLink\DocLinkEntry;
use App\DocLink\DocLinkMap;
use App\DocLink\DocLinkMapFile;
use App\Enum\DocLinkStatus;
use App\File\AtomicFileWriter;
use App\Tests\TempDirectoryTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class DocLinkMapFileTest extends TestCase
{
    use TempDirectoryTrait;

    private const string SOURCE = 'https://docs.claude.com/en/docs/build-with-claude/tool-use';

    private const string URL = 'https://platform.claude.com/docs/en/agents-and-tools/tool-use/overview#how-tool-use-works';

    private string $directory;

    private DocLinkMapFile $mapFile;

    protected function setUp(): void
    {
        $this->directory = $this->createTempDirectory('doc-links');
        $this->mapFile = new DocLinkMapFile(new AtomicFileWriter());
    }

    protected function tearDown(): void
    {
        $this->removeTempDirectory($this->directory);
    }

    public function testAMissingFileIsAnEmptyMap(): void
    {
        $map = $this->mapFile->load("{$this->directory}/doc-links.json");

        self::assertSame([], $map->entries);
    }

    public function testSaveWritesSortedBlocksWithAFinalLineFeedAndLoadReadsThemBack(): void
    {
        $file = $this->mapFile->path($this->directory);
        $map = new DocLinkMap([
            self::SOURCE => new DocLinkEntry(self::URL, DocLinkStatus::Ok, '2026-12-08'),
            'http://docs.anthropic.com/en/docs/old-page' => new DocLinkEntry(null, DocLinkStatus::Unknown, '2026-12-07'),
        ]);

        $this->mapFile->save($file, $map);

        $expected = <<<'JSON'
            {
                "http://docs.anthropic.com/en/docs/old-page": {
                    "url": null,
                    "status": "unknown",
                    "checked": "2026-12-07"
                },
                "https://docs.claude.com/en/docs/build-with-claude/tool-use": {
                    "url": "https://platform.claude.com/docs/en/agents-and-tools/tool-use/overview#how-tool-use-works",
                    "status": "ok",
                    "checked": "2026-12-08"
                }
            }

            JSON;
        self::assertSame("{$this->directory}/doc-links.json", $file);
        self::assertSame($expected, file_get_contents($file));
        self::assertEquals($map->entries[self::SOURCE], $this->mapFile->load($file)->find(self::SOURCE));
        self::assertSame($map->fingerprint(), $this->mapFile->load($file)->fingerprint());
    }

    public function testAnEmptyMapIsSavedAsAnObject(): void
    {
        $file = $this->mapFile->path($this->directory);

        $this->mapFile->save($file, new DocLinkMap());

        self::assertSame("{}\n", file_get_contents($file));
        self::assertSame([], $this->mapFile->load($file)->entries);
    }

    public function testSaveIntoAMissingFolderFails(): void
    {
        $this->expectException(UnexpectedValueException::class);

        $this->mapFile->save("{$this->directory}/missing/doc-links.json", new DocLinkMap());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedFiles(): iterable
    {
        yield 'no json' => ['{not json'];
        yield 'a list' => ['[1, 2]'];
        yield 'a missing status' => ['{"a": {"url": null, "checked": "2026-12-08"}}'];
        yield 'an unknown status' => ['{"a": {"url": null, "status": "fine", "checked": "2026-12-08"}}'];
        yield 'an extra field' => ['{"a": {"url": null, "status": "ok", "checked": "2026-12-08", "note": "x"}}'];
        yield 'a url that is no text' => ['{"a": {"url": 7, "status": "ok", "checked": "2026-12-08"}}'];
        yield 'a quote in the url' => ['{"a": {"url": "https://platform.claude.com/docs/en/x#a\"b", "status": "ok", "checked": "2026-12-08"}}'];
        yield 'no real date' => ['{"a": {"url": null, "status": "ok", "checked": "2026-02-30"}}'];
        yield 'an empty key' => ['{"": {"url": null, "status": "ok", "checked": "2026-12-08"}}'];
    }

    #[DataProvider('malformedFiles')]
    public function testAMalformedFileFails(string $json): void
    {
        $file = "{$this->directory}/doc-links.json";
        file_put_contents($file, $json);

        $this->expectException(UnexpectedValueException::class);

        $this->mapFile->load($file);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function allowedUrls(): iterable
    {
        yield 'platform.claude.com' => ['https://platform.claude.com/docs/en/build-with-claude/prompt-caching'];
        yield 'code.claude.com' => ['https://code.claude.com/docs/en/hooks'];
        yield 'docs.claude.com' => ['https://docs.claude.com/en/docs/intro'];
        yield 'claude.com' => ['https://claude.com/blog/building-effective-agents'];
        yield 'www.claude.com' => ['https://www.claude.com/platform/api'];
        yield 'anthropic.com' => ['https://anthropic.com/engineering/building-effective-agents'];
        yield 'www.anthropic.com' => ['https://www.anthropic.com/engineering/building-effective-agents'];
        yield 'modelcontextprotocol.io' => ['https://modelcontextprotocol.io/docs/learn/architecture'];
        yield 'with an anchor' => [self::URL];
        yield 'the root page' => ['https://modelcontextprotocol.io/'];
    }

    #[DataProvider('allowedUrls')]
    public function testAnHttpsUrlOnAnAllowedHostIsRead(string $url): void
    {
        $file = $this->writeEntryWithUrl($url);

        self::assertSame($url, $this->mapFile->load($file)->replacementUrl('a'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedUrls(): iterable
    {
        yield 'http' => ['http://platform.claude.com/docs/en/x'];
        yield 'a query string' => ['https://platform.claude.com/docs/en/x?q=1'];
        yield 'a query string before the anchor' => ['https://platform.claude.com/docs/en/x?q=1#a'];
        yield 'a foreign host' => ['https://example.com/docs/en/x'];
        yield 'the old docs host' => ['https://symfony.com/doc/8.2/routing.html'];
        yield 'another subdomain' => ['https://evil.claude.com/docs/en/x'];
        yield 'an allowed host as a suffix' => ['https://claude.com.example.com/x'];
        yield 'an allowed host as a prefix' => ['https://notclaude.com/x'];
        yield 'an allowed host in the user part' => ['https://claude.com@example.com/x'];
        yield 'a port' => ['https://platform.claude.com:8443/docs/en/x'];
        yield 'no path' => ['https://platform.claude.com'];
        yield 'an upper case host' => ['https://PLATFORM.claude.com/docs/en/x'];
        yield 'a trailing line feed' => ["https://platform.claude.com/docs/en/x\n"];
        yield 'a space' => ['https://platform.claude.com/docs/en/x y'];
        yield 'an empty anchor' => ['https://platform.claude.com/docs/en/x#'];
    }

    #[DataProvider('refusedUrls')]
    public function testAUrlOffTheAllowListIsRefusedWithTheAllowedHostsInTheMessage(string $url): void
    {
        $file = $this->writeEntryWithUrl($url);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIsOrContains('an https link on platform.claude.com, code.claude.com, docs.claude.com, claude.com, anthropic.com or modelcontextprotocol.io, or null');

        $this->mapFile->load($file);
    }

    public function testAnUnreadableFileFails(): void
    {
        $file = "{$this->directory}/doc-links.json";
        file_put_contents($file, '{}');
        chmod($file, 0o000);

        try {
            if (is_readable($file)) {
                self::markTestSkipped('This user reads every file (root).');
            }

            $this->expectException(UnexpectedValueException::class);
            $this->mapFile->load($file);
        } finally {
            chmod($file, 0o600);
        }
    }

    private function writeEntryWithUrl(string $url): string
    {
        $result = "{$this->directory}/doc-links.json";
        $rows = ['a' => ['url' => $url, 'status' => 'ok', 'checked' => '2026-12-08']];
        file_put_contents($result, json_encode($rows, JSON_THROW_ON_ERROR));

        return $result;
    }
}
