<?php

declare(strict_types=1);

namespace App\Tests\Check;

use App\Check\EvidenceUrlRules;
use App\DocLink\DocLinkMapFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EvidenceUrlRulesTest extends TestCase
{
    private const string MESSAGE = 'an evidence URL must be https on platform.claude.com, code.claude.com, docs.claude.com, claude.com, anthropic.com or modelcontextprotocol.io, with no query';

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
        yield 'with an anchor' => ['https://platform.claude.com/docs/en/agents-and-tools/tool-use/overview#how-tool-use-works'];
        yield 'the root page' => ['https://modelcontextprotocol.io/'];
    }

    #[DataProvider('allowedUrls')]
    public function testAnHttpsUrlOnAnAllowedHostPasses(string $url): void
    {
        $rules = new EvidenceUrlRules();

        self::assertTrue($rules->isAllowed($url));
        self::assertNull($rules->problem($url));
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
        yield 'a source permalink' => ['https://github.com/symfony/symfony/blob/v8.2.0/src/x.php#L1'];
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
        yield 'a script link' => ['javascript:alert(1)'];
        yield 'an empty text' => [''];
    }

    #[DataProvider('refusedUrls')]
    public function testAUrlOffTheAllowListIsRefusedWithTheAllowedHostsInTheMessage(string $url): void
    {
        $rules = new EvidenceUrlRules();

        self::assertFalse($rules->isAllowed($url));
        self::assertSame(self::MESSAGE, $rules->problem($url));
    }

    #[DataProvider('allowedUrls')]
    #[DataProvider('refusedUrls')]
    public function testEvidenceAndTheDocLinkMapShareOneAllowList(string $url): void
    {
        $isMapUrl = (1 === preg_match(DocLinkMapFile::CHECKED_URL_PATTERN, $url));

        self::assertSame($isMapUrl, new EvidenceUrlRules()->isAllowed($url));
    }
}
