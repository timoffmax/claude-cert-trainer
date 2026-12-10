<?php

declare(strict_types=1);

namespace App\Tests\Enum;

use App\Enum\ExamTopic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExamTopicTest extends TestCase
{
    private const int FULL_SHARE = 100;

    /**
     * @return iterable<string, array{int, ExamTopic, string, string, int}>
     */
    public static function domains(): iterable
    {
        yield 'domain 1' => [0, ExamTopic::AgenticArchitecture, 'agentic_architecture', 'Agentic Architecture & Orchestration', 27];
        yield 'domain 2' => [1, ExamTopic::ToolDesignMcp, 'tool_design_mcp', 'Tool Design & MCP Integration', 18];
        yield 'domain 3' => [2, ExamTopic::ClaudeCode, 'claude_code', 'Claude Code Configuration & Workflows', 20];
        yield 'domain 4' => [3, ExamTopic::PromptEngineering, 'prompt_engineering', 'Prompt Engineering & Structured Output', 20];
        yield 'domain 5' => [4, ExamTopic::ContextManagement, 'context_management', 'Context Management & Reliability', 15];
    }

    #[DataProvider('domains')]
    public function testDomainHasItsPlaceValueLabelAndWeight(int $position, ExamTopic $topic, string $value, string $label, int $weight): void
    {
        self::assertSame($topic, ExamTopic::cases()[$position]);
        self::assertSame($value, $topic->value);
        self::assertSame($label, $topic->label());
        self::assertSame($weight, $topic->weight());
    }

    public function testWeightsAddUpToTheWholeExam(): void
    {
        $weights = array_map(static fn (ExamTopic $topic): int => $topic->weight(), ExamTopic::cases());

        self::assertSame(self::FULL_SHARE, array_sum($weights));
    }

    public function testListOfGivesTheNamedDomainsInExamOrderAndLeavesOutUnknownValues(): void
    {
        $topics = ExamTopic::listOf(['context_management', 'forms', 'agentic_architecture', 'context_management']);

        self::assertSame([ExamTopic::AgenticArchitecture, ExamTopic::ContextManagement], $topics);
        self::assertSame([], ExamTopic::listOf([]));
    }
}
