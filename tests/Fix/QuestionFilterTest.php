<?php

declare(strict_types=1);

namespace App\Tests\Fix;

use App\Enum\Bank;
use App\Enum\Certification;
use App\Enum\CheckFilter;
use App\Enum\ExamTopic;
use App\Enum\FixFilter;
use App\Enum\Relevance;
use App\Fix\QuestionFilter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QuestionFilterTest extends TestCase
{
    use QuestionFilterTrait;

    public function testKnownValuesAreReadFromTheQuery(): void
    {
        $filter = $this->filter(['bank' => 'private', 'topic' => 'tool_design_mcp', 'relevance' => 'legacy', 'fix' => 'stale', 'check' => 'low-trust', 'q' => 'builder', 'retired' => '1', 'page' => '3']);

        self::assertSame(Bank::Private, $filter->bank);
        self::assertSame(ExamTopic::ToolDesignMcp, $filter->topic);
        self::assertSame(Relevance::Legacy, $filter->relevance);
        self::assertSame(FixFilter::Stale, $filter->fix);
        self::assertSame(CheckFilter::LowTrust, $filter->check);
        self::assertSame('builder', $filter->search);
        self::assertTrue($filter->includesRetired);
        self::assertSame(3, $filter->page);
    }

    public function testUnknownValuesMeanNoFilter(): void
    {
        $filter = $this->filter(['bank' => 'other', 'topic' => 'Twig', 'relevance' => '', 'fix' => 'all', 'check' => 'correct', 'retired' => '0']);

        self::assertNull($filter->bank);
        self::assertNull($filter->topic);
        self::assertNull($filter->relevance);
        self::assertNull($filter->fix);
        self::assertNull($filter->check);
        self::assertFalse($filter->includesRetired);
    }

    public function testUnknownRetiredValueMeansNoFilter(): void
    {
        self::assertFalse($this->filter(['retired' => 'maybe'])->includesRetired);
    }

    public function testSearchIsTrimmedAndCutToItsMaximumLength(): void
    {
        $long = str_repeat('é', QuestionFilter::SEARCH_MAX_LENGTH + 5);

        $trimmed = $this->filter(['q' => "  form builder \n"]);
        $cut = $this->filter(['q' => $long]);

        self::assertSame('form builder', $trimmed->search);
        self::assertSame(QuestionFilter::SEARCH_MAX_LENGTH, mb_strlen($cut->search));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function pages(): iterable
    {
        yield 'plain number' => ['12', 12];
        yield 'six digits' => ['999999', 999999];
        yield 'seven digits' => ['1000000', QuestionFilter::FIRST_PAGE];
        yield 'zero' => ['0', QuestionFilter::FIRST_PAGE];
        yield 'leading zero' => ['07', QuestionFilter::FIRST_PAGE];
        yield 'negative' => ['-2', QuestionFilter::FIRST_PAGE];
        yield 'text' => ['two', QuestionFilter::FIRST_PAGE];
        yield 'empty' => ['', QuestionFilter::FIRST_PAGE];
    }

    #[DataProvider('pages')]
    public function testPageIsAPositiveNumberOfAtMostSixDigitsElseTheFirstPage(string $page, int $expected): void
    {
        self::assertSame($expected, $this->filter(['page' => $page])->page);
    }

    public function testQueryLeavesOutEveryUnsetValue(): void
    {
        $filter = $this->filter(['page' => '1']);

        self::assertSame(['page' => 1], $filter->toQuery());
    }

    public function testQueryOfAFilterReadsBackAsTheSameFilter(): void
    {
        $filter = $this->filter(['bank' => 'claude-architect', 'topic' => 'agentic_architecture', 'relevance' => 'current', 'fix' => 'any', 'check' => 'open', 'q' => 'form', 'retired' => '1', 'page' => '2']);

        $query = $filter->toQuery();

        self::assertSame(['bank' => 'claude-architect', 'topic' => 'agentic_architecture', 'relevance' => 'current', 'fix' => 'any', 'check' => 'open', 'q' => 'form', 'retired' => 1, 'page' => 2], $query);
        self::assertEquals($filter, $this->filter(array_map('strval', $query)));
    }

    public function testOnPageChangesOnlyThePage(): void
    {
        $filter = $this->filter(['bank' => 'claude-architect', 'check' => 'wrong', 'q' => 'form', 'page' => '4']);

        $moved = $filter->onPage(2);

        self::assertSame(2, $moved->page);
        self::assertSame(4, $filter->page);
        self::assertSame(['bank' => 'claude-architect', 'check' => 'wrong', 'q' => 'form', 'page' => 2], $moved->toQuery());
    }

    public function testATopicOfAnotherCertificationMeansNoFilter(): void
    {
        $foreign = $this->filter(['topic' => 'dev_tools_mcp']);
        $own = $this->filter(['topic' => 'dev_tools_mcp'], Certification::ClaudeDeveloper);

        self::assertNull($foreign->topic);
        self::assertSame(Certification::ClaudeArchitect, $foreign->certification);
        self::assertSame(ExamTopic::DevToolsMcp, $own->topic);
        self::assertSame(Certification::ClaudeDeveloper, $own->certification);
        self::assertNull($this->filter(['topic' => 'tool_design_mcp'], Certification::ClaudeDeveloper)->topic);
    }

    public function testABankOfAnotherCertificationMeansNoFilter(): void
    {
        self::assertNull($this->filter(['bank' => 'claude-developer'])->bank);
        self::assertNull($this->filter(['bank' => 'claude-architect'], Certification::ClaudeDeveloper)->bank);
        self::assertSame(Bank::ClaudeDeveloper, $this->filter(['bank' => 'claude-developer'], Certification::ClaudeDeveloper)->bank);
        self::assertSame(Bank::Private, $this->filter(['bank' => 'private'], Certification::ClaudeDeveloper)->bank);
        self::assertSame(['page' => 1], $this->filter(['bank' => 'claude-developer'])->toQuery());
    }

    public function testAnotherPageKeepsTheCertification(): void
    {
        $filter = $this->filter(['page' => '4'], Certification::ClaudeDeveloper);

        self::assertSame(Certification::ClaudeDeveloper, $filter->onPage(2)->certification);
        self::assertSame(['page' => 2], $filter->onPage(2)->toQuery());
    }
}
