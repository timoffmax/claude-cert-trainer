<?php

declare(strict_types=1);

namespace App\Tests\DocLink;

use App\DocLink\DocLinkEntry;
use App\DocLink\DocLinkMap;
use App\Enum\DocLinkStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DocLinkMapTest extends TestCase
{
    private const string SOURCE = 'https://docs.claude.com/en/docs/build-with-claude/tool-use';

    private const string URL = 'https://platform.claude.com/docs/en/agents-and-tools/tool-use/overview';

    /**
     * @return iterable<string, array{DocLinkStatus, string|null}>
     */
    public static function statuses(): iterable
    {
        yield 'ok' => [DocLinkStatus::Ok, self::URL];
        yield 'redirected' => [DocLinkStatus::Redirected, self::URL];
        yield 'anchor missing' => [DocLinkStatus::AnchorMissing, self::URL];
        yield 'page missing' => [DocLinkStatus::PageMissing, null];
        yield 'unknown' => [DocLinkStatus::Unknown, null];
    }

    #[DataProvider('statuses')]
    public function testOnlyACheckedPageReplacesTheLink(DocLinkStatus $status, ?string $expected): void
    {
        $map = new DocLinkMap([self::SOURCE => new DocLinkEntry(self::URL, $status, '2026-12-08')]);

        self::assertSame($expected, $map->replacementUrl(self::SOURCE));
        self::assertNull($map->replacementUrl('https://docs.claude.com/en/docs/other'));
    }

    public function testFindReturnsTheEntryOfTheSourceLinkOnly(): void
    {
        $entry = new DocLinkEntry(self::URL, DocLinkStatus::Ok, '2026-12-08');
        $map = new DocLinkMap([self::SOURCE => $entry]);

        self::assertSame($entry, $map->find(self::SOURCE));
        self::assertNull($map->find(self::URL));
        self::assertNull(new DocLinkMap()->find(self::SOURCE));
    }

    public function testWithKeepsItsOwnEntryOverTheOthers(): void
    {
        $own = new DocLinkEntry(self::URL, DocLinkStatus::Ok, '2026-12-08');
        $other = new DocLinkEntry(null, DocLinkStatus::PageMissing, '2026-12-01');
        $extra = new DocLinkEntry(null, DocLinkStatus::Unknown, '2026-12-01');

        $map = new DocLinkMap([self::SOURCE => $own])->with(new DocLinkMap([self::SOURCE => $other, 'https://docs.claude.com/en/docs/x' => $extra]));

        self::assertSame($own, $map->find(self::SOURCE));
        self::assertSame($extra, $map->find('https://docs.claude.com/en/docs/x'));
    }

    public function testTheFingerprintFollowsTheEntriesNotTheirOrder(): void
    {
        $first = new DocLinkEntry(self::URL, DocLinkStatus::Ok, '2026-12-08');
        $second = new DocLinkEntry(null, DocLinkStatus::Unknown, '2026-12-08');

        $fingerprint = new DocLinkMap(['a' => $first, 'b' => $second])->fingerprint();

        self::assertSame($fingerprint, new DocLinkMap(['b' => $second, 'a' => $first])->fingerprint());
        self::assertNotSame($fingerprint, new DocLinkMap(['a' => $first])->fingerprint());
        self::assertSame(64, strlen($fingerprint));
    }
}
