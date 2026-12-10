<?php

declare(strict_types=1);

namespace App\Tests\Check;

use App\Check\CheckEntryParser;
use App\Check\Evidence;
use App\Check\EvidenceUrlRules;
use App\Enum\CheckVerdict;
use App\Enum\EvidenceKind;
use App\Tests\CheckDataTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class CheckEntryParserTest extends TestCase
{
    use CheckDataTrait;

    private const string PREFIX = 'claude-architect:';

    private const string KEY = 'claude-architect:D1T1-01';

    private const string PAGE_URL = 'https://platform.claude.com/docs/en/build-with-claude/prompt-caching';

    private const string URL_MESSAGE = 'an evidence URL must be https on platform.claude.com, code.claude.com, docs.claude.com, claude.com, anthropic.com or modelcontextprotocol.io, with no query';

    private const string HASH = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function testReadsAValidEntry(): void
    {
        $entry = $this->parser()->parse(self::KEY, $this->checkEntry(self::HASH), self::PREFIX);

        self::assertSame(self::KEY, $entry->stableKey);
        self::assertSame(self::HASH, $entry->contentHash);
        self::assertSame(92, $entry->trust);
        self::assertSame(CheckVerdict::Correct, $entry->verdict);
        self::assertSame([], $entry->suggestedKeys);
        self::assertSame('2026-12-08', $entry->checked);
        self::assertSame([EvidenceKind::Docs, EvidenceKind::Docs], array_map(static fn (Evidence $evidence): EvidenceKind => $evidence->kind, $entry->evidence));
        self::assertSame([self::DOCS_EVIDENCE_URL, self::SECOND_EVIDENCE_URL], array_map(static fn (Evidence $evidence): string => $evidence->url, $entry->evidence));
        self::assertSame('Tool use: How tool use works', $entry->evidence[0]->label);
    }

    public function testAWrongVerdictMayNameTheRightAnswersAndTheOptionalFieldsMayBeLeftOut(): void
    {
        $raw = $this->checkEntry(self::HASH, ['verdict' => 'wrong', 'trust' => 5, 'suggested_keys' => ['0123456789ab', 'abcdef012345#2']]);
        $minimal = $this->checkEntry(self::HASH, ['suggested_keys' => null, 'evidence' => [], 'verdict' => 'unsure', 'trust' => 0]);

        self::assertSame(['0123456789ab', 'abcdef012345#2'], $this->parser()->parse(self::KEY, $raw, self::PREFIX)->suggestedKeys);
        self::assertSame([], $this->parser()->parse(self::KEY, $minimal, self::PREFIX)->evidence);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function malformedFields(): iterable
    {
        yield 'short hash' => [['content_hash' => 'abc'], 'content_hash must be'];
        yield 'upper case hash' => [['content_hash' => str_repeat('A', 64)], 'content_hash must be'];
        yield 'hash with a final line feed' => [['content_hash' => str_repeat('a', 64) . "\n"], 'content_hash must be'];
        yield 'trust above 100' => [['trust' => 101], 'trust must be a whole number from 0 to 100'];
        yield 'trust as text' => [['trust' => '90'], 'trust must be'];
        yield 'trust as a fraction' => [['trust' => 0.9], 'trust must be'];
        yield 'unknown verdict' => [['verdict' => 'maybe'], 'verdict must be'];
        yield 'suggestion without a wrong verdict' => [['suggested_keys' => ['0123456789ab']], 'only for a "wrong" verdict'];
        yield 'repeated suggestion' => [['verdict' => 'wrong', 'suggested_keys' => ['0123456789ab', '0123456789ab']], 'different answer keys'];
        yield 'letter as suggestion' => [['verdict' => 'wrong', 'suggested_keys' => ['B']], 'different answer keys'];
        yield 'suggestions as an object' => [['verdict' => 'wrong', 'suggested_keys' => ['a' => '0123456789ab']], 'different answer keys'];
        yield 'empty explanation' => [['explanation' => '   '], 'explanation must be a text of 1 to 1000'];
        yield 'long explanation' => [['explanation' => str_repeat('x', 1001)], 'explanation must be'];
        yield 'evidence as an object' => [['evidence' => ['kind' => 'docs']], 'evidence must be a list'];
        yield 'too much evidence' => [['evidence' => array_fill(0, 11, ['kind' => 'docs', 'url' => self::PAGE_URL, 'label' => 'x'])], 'at most 10'];
        yield 'evidence without a label' => [['evidence' => [['kind' => 'docs', 'url' => self::PAGE_URL]]], 'needs a known kind, a url and a label'];
        yield 'evidence with an extra field' => [['evidence' => [['kind' => 'docs', 'url' => self::PAGE_URL, 'label' => 'x', 'note' => 'x']]], 'and nothing else'];
        yield 'evidence of an unknown kind' => [['evidence' => [['kind' => 'blog', 'url' => self::PAGE_URL, 'label' => 'x']]], 'needs a known kind'];
        yield 'evidence of a removed kind' => [['evidence' => [['kind' => 'symfony-docs', 'url' => self::PAGE_URL, 'label' => 'x']]], 'needs a known kind'];
        yield 'evidence with a url that is no text' => [['evidence' => [['kind' => 'docs', 'url' => 7, 'label' => 'x']]], 'needs a known kind, a url and a label'];
        yield 'evidence with an empty label' => [['evidence' => [['kind' => 'docs', 'url' => self::PAGE_URL, 'label' => '']]], 'label must be a text'];
        yield 'evidence with a long label' => [['evidence' => [['kind' => 'docs', 'url' => self::PAGE_URL, 'label' => str_repeat('x', 161)]]], 'label must be a text of 1 to 160'];
        yield 'http evidence' => [['evidence' => [['kind' => 'docs', 'url' => 'http://platform.claude.com/docs/en/x', 'label' => 'x']]], self::URL_MESSAGE];
        yield 'evidence on another host' => [['evidence' => [['kind' => 'docs', 'url' => 'https://example.com/x', 'label' => 'x']]], self::URL_MESSAGE];
        yield 'evidence with a final line feed' => [['evidence' => [['kind' => 'docs', 'url' => self::PAGE_URL . "\n", 'label' => 'x']]], self::URL_MESSAGE];
        yield 'evidence with a query' => [['evidence' => [['kind' => 'docs', 'url' => self::PAGE_URL . '?q=x', 'label' => 'x']]], self::URL_MESSAGE];
        yield 'no real date' => [['checked' => '2026-13-01'], 'checked must be a YYYY-MM-DD date'];
        yield 'missing date' => [['checked' => null], 'checked must be'];
        yield 'unknown field' => [['note' => 'x'], 'only these fields'];
    }

    /**
     * @param array<string, mixed> $changes
     */
    #[DataProvider('malformedFields')]
    public function testRefusesAMalformedField(array $changes, string $message): void
    {
        $raw = $this->checkEntry(self::HASH, $changes);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIsOrContains($message);

        $this->parser()->parse(self::KEY, $raw, self::PREFIX);
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function malformedEntries(): iterable
    {
        yield 'key of another pack' => ['private:mine:x', []];
        yield 'bare prefix' => [self::PREFIX, []];
        yield 'key longer than a stable key' => [self::PREFIX . str_repeat('x', 80), []];
        yield 'a list' => [self::KEY, [1, 2]];
        yield 'a text' => [self::KEY, 'correct'];
    }

    #[DataProvider('malformedEntries')]
    public function testRefusesAKeyOfAnotherPackOrAnEntryThatIsNoObject(string $key, mixed $raw): void
    {
        $entry = ([] === $raw) ? $this->checkEntry(self::HASH) : $raw;

        $this->expectException(UnexpectedValueException::class);

        $this->parser()->parse($key, $entry, self::PREFIX);
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function evidenceKinds(): iterable
    {
        yield 'docs' => ['docs', 'Docs'];
        yield 'upper case' => ['Docs', null];
        yield 'symfony docs' => ['symfony-docs', null];
        yield 'symfony source' => ['symfony-source', null];
        yield 'php docs' => ['php-docs', null];
        yield 'project source' => ['project-source', null];
    }

    #[DataProvider('evidenceKinds')]
    public function testDocsIsTheOnlyEvidenceKind(string $value, ?string $label): void
    {
        $kind = EvidenceKind::tryFrom($value);

        self::assertSame($label, $kind?->label());
        self::assertSame($label, (true === $kind?->isDocs()) ? 'Docs' : null);
    }

    public function testAnEntryOfAPrivatePackIsReadWithThatPacksPrefix(): void
    {
        $entry = $this->parser()->parse('private:mine:routing-01', $this->checkEntry(self::HASH), 'private:mine:');

        self::assertSame('private:mine:routing-01', $entry->stableKey);
    }

    private function parser(): CheckEntryParser
    {
        return new CheckEntryParser(new EvidenceUrlRules());
    }
}
