<?php

declare(strict_types=1);

namespace App\Tests\Enum;

use App\Enum\Certification;
use App\Enum\ExamTopic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExamTopicTest extends TestCase
{
    private const int FULL_SHARE = 100;

    /**
     * @return iterable<string, array{Certification, int, ExamTopic, string, string, int}>
     */
    public static function domains(): iterable
    {
        $architect = Certification::ClaudeArchitect;
        $developer = Certification::ClaudeDeveloper;

        yield 'architect domain 1' => [$architect, 0, ExamTopic::AgenticArchitecture, 'agentic_architecture', 'Agentic Architecture & Orchestration', 27];
        yield 'architect domain 2' => [$architect, 1, ExamTopic::ToolDesignMcp, 'tool_design_mcp', 'Tool Design & MCP Integration', 18];
        yield 'architect domain 3' => [$architect, 2, ExamTopic::ClaudeCode, 'claude_code', 'Claude Code Configuration & Workflows', 20];
        yield 'architect domain 4' => [$architect, 3, ExamTopic::PromptEngineering, 'prompt_engineering', 'Prompt Engineering & Structured Output', 20];
        yield 'architect domain 5' => [$architect, 4, ExamTopic::ContextManagement, 'context_management', 'Context Management & Reliability', 15];
        yield 'developer domain 1' => [$developer, 0, ExamTopic::DevAgentsWorkflows, 'dev_agents_workflows', 'Agents and Workflows', 17];
        yield 'developer domain 2' => [$developer, 1, ExamTopic::DevApplicationsIntegration, 'dev_applications_integration', 'Applications and Integration', 20];
        yield 'developer domain 3' => [$developer, 2, ExamTopic::DevClaudeCode, 'dev_claude_code', 'Claude Code', 8];
        yield 'developer domain 4' => [$developer, 3, ExamTopic::DevEvalTestingDebugging, 'dev_eval_testing_debugging', 'Eval, Testing, and Debugging', 10];
        yield 'developer domain 5' => [$developer, 4, ExamTopic::DevModelSelection, 'dev_model_selection', 'Model Selection and Optimization', 12];
        yield 'developer domain 6' => [$developer, 5, ExamTopic::DevPromptContext, 'dev_prompt_context', 'Prompt and Context Engineering', 15];
        yield 'developer domain 7' => [$developer, 6, ExamTopic::DevSecuritySafety, 'dev_security_safety', 'Security and Safety', 8];
        yield 'developer domain 8' => [$developer, 7, ExamTopic::DevToolsMcp, 'dev_tools_mcp', 'Tools and MCP', 10];
    }

    /**
     * @return iterable<string, array{Certification, int}>
     */
    public static function domainCounts(): iterable
    {
        yield 'architect' => [Certification::ClaudeArchitect, 5];
        yield 'developer' => [Certification::ClaudeDeveloper, 8];
    }

    #[DataProvider('domains')]
    public function testDomainHasItsCertificationPlaceValueLabelAndWeight(Certification $certification, int $position, ExamTopic $topic, string $value, string $label, int $weight): void
    {
        self::assertSame($certification, $topic->certification());
        self::assertSame($topic, ExamTopic::of($certification)[$position]);
        self::assertSame($value, $topic->value);
        self::assertSame($label, $topic->label());
        self::assertSame($weight, $topic->weight());
    }

    #[DataProvider('domainCounts')]
    public function testWeightsOfACertificationAddUpToTheWholeExam(Certification $certification, int $count): void
    {
        $topics = ExamTopic::of($certification);
        $weights = array_map(static fn (ExamTopic $topic): int => $topic->weight(), $topics);

        self::assertCount($count, $topics);
        self::assertSame(self::FULL_SHARE, array_sum($weights));
    }

    public function testListOfGivesTheNamedDomainsInExamOrderAndLeavesOutUnknownValues(): void
    {
        $topics = ExamTopic::listOf(['context_management', 'forms', 'agentic_architecture', 'context_management'], Certification::ClaudeArchitect);

        self::assertSame([ExamTopic::AgenticArchitecture, ExamTopic::ContextManagement], $topics);
        self::assertSame([], ExamTopic::listOf([], Certification::ClaudeArchitect));
    }

    public function testTryOfGivesTheNamedDomainOfTheCertificationOnly(): void
    {
        self::assertSame(ExamTopic::ClaudeCode, ExamTopic::tryOf('claude_code', Certification::ClaudeArchitect));
        self::assertSame(ExamTopic::DevClaudeCode, ExamTopic::tryOf('dev_claude_code', Certification::ClaudeDeveloper));
        self::assertNull(ExamTopic::tryOf('dev_claude_code', Certification::ClaudeArchitect));
        self::assertNull(ExamTopic::tryOf('claude_code', Certification::ClaudeDeveloper));
        self::assertNull(ExamTopic::tryOf('forms', Certification::ClaudeArchitect));
        self::assertNull(ExamTopic::tryOf('', Certification::ClaudeArchitect));
    }

    public function testListOfLeavesOutADomainOfAnotherCertification(): void
    {
        $values = ['dev_tools_mcp', 'claude_code', 'dev_claude_code'];

        self::assertSame([ExamTopic::ClaudeCode], ExamTopic::listOf($values, Certification::ClaudeArchitect));
        self::assertSame([ExamTopic::DevClaudeCode, ExamTopic::DevToolsMcp], ExamTopic::listOf($values, Certification::ClaudeDeveloper));
    }
}
