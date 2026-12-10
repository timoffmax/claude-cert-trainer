<?php

declare(strict_types=1);

namespace App\Tests\Bank;

use App\Bank\DocLinkMapper;
use App\DocLink\DocLinkEntry;
use App\DocLink\DocLinkMap;
use App\Enum\DocLinkStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DocLinkMapperTest extends TestCase
{
    /**
     * @return iterable<string, array{string|null, string|null}>
     */
    public static function docPaths(): iterable
    {
        yield 'absolute link' => ['https://platform.claude.com/docs/en/build-with-claude/tool-use', 'https://platform.claude.com/docs/en/build-with-claude/tool-use'];
        yield 'absolute link with fragment' => ['https://code.claude.com/docs/en/hooks#hook-events', 'https://code.claude.com/docs/en/hooks#hook-events'];
        yield 'link on another host' => ['https://example.com/guide.html', 'https://example.com/guide.html'];
        yield 'http link' => ['http://example.com/guide.html', 'http://example.com/guide.html'];
        yield 'fragment with a quote' => ['https://code.claude.com/docs/en/hooks#a"b', null];
        yield 'absolute link with query' => ['https://example.com/?tenant=acme', null];
        yield 'no path' => [null, null];
        yield 'relative path' => ['docs/en/hooks', null];
        yield 'old doc path prefix' => ['sf-doc/console.rst', null];
        yield 'javascript link' => ['javascript:alert(1)', null];
        yield 'trailing line feed' => ["https://code.claude.com/docs/en/hooks\n", null];
    }

    #[DataProvider('docPaths')]
    public function testMapsDocPaths(?string $docPath, ?string $expectedUrl): void
    {
        self::assertSame($expectedUrl, new DocLinkMapper()->map($docPath, new DocLinkMap()));
    }

    /**
     * @return iterable<string, array{string, DocLinkStatus, string|null, string}>
     */
    public static function checkedLinks(): iterable
    {
        $bankLink = 'https://docs.claude.com/en/docs/old-page#old-anchor';
        $page = 'https://platform.claude.com/docs/en/build-with-claude/tool-use';

        yield 'ok link' => [$bankLink, DocLinkStatus::Ok, "{$page}#tools", "{$page}#tools"];
        yield 'redirected link' => [$bankLink, DocLinkStatus::Redirected, $page, $page];
        yield 'anchor missing: the page' => [$bankLink, DocLinkStatus::AnchorMissing, $page, $page];
        yield 'page missing: the bank link' => [$bankLink, DocLinkStatus::PageMissing, null, $bankLink];
        yield 'unknown link: the bank link' => [$bankLink, DocLinkStatus::Unknown, $page, $bankLink];
        yield 'a host the map may not hold: the bank link' => [$bankLink, DocLinkStatus::Ok, 'https://example.com/tool-use', $bankLink];
        yield 'an http url: the bank link' => [$bankLink, DocLinkStatus::Ok, 'http://platform.claude.com/docs/en/x', $bankLink];
        yield 'a url with a query: the bank link' => [$bankLink, DocLinkStatus::Ok, "{$page}?x=1", $bankLink];
        yield 'model context protocol page' => [$bankLink, DocLinkStatus::Ok, 'https://modelcontextprotocol.io/docs/learn/architecture', 'https://modelcontextprotocol.io/docs/learn/architecture'];
    }

    #[DataProvider('checkedLinks')]
    public function testTheMapReplacesALinkOnlyWithACheckedPage(string $docPath, DocLinkStatus $status, ?string $checkedUrl, string $expectedUrl): void
    {
        $docLinks = new DocLinkMap([$docPath => new DocLinkEntry($checkedUrl, $status, '2026-12-08')]);

        self::assertSame($expectedUrl, new DocLinkMapper()->map($docPath, $docLinks));
    }

    public function testAPathWithoutABankLinkGetsNoMapUrl(): void
    {
        $docLinks = new DocLinkMap(['docs/en/x' => new DocLinkEntry('https://platform.claude.com/docs/en/x', DocLinkStatus::Ok, '2026-12-08')]);

        self::assertNull(new DocLinkMapper()->map('docs/en/x', $docLinks));
        self::assertNull(new DocLinkMapper()->map(null, $docLinks));
    }

    public function testTheFingerprintCoversTheMap(): void
    {
        $mapper = new DocLinkMapper();
        $docLinks = new DocLinkMap(['https://docs.claude.com/en/docs/old-page' => new DocLinkEntry(null, DocLinkStatus::PageMissing, '2026-12-08')]);

        self::assertNotSame($mapper->fingerprint(new DocLinkMap()), $mapper->fingerprint($docLinks));
    }
}
