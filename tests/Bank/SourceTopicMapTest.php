<?php

declare(strict_types=1);

namespace App\Tests\Bank;

use App\Bank\SourceTopicMap;
use App\Enum\Certification;
use App\Enum\ExamTopic;
use App\Enum\Relevance;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class SourceTopicMapTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ExamTopic}>
     */
    public static function domainFiles(): iterable
    {
        yield 'agentic architecture' => ['agentic-architecture', ExamTopic::AgenticArchitecture];
        yield 'tool design' => ['tool-design-mcp', ExamTopic::ToolDesignMcp];
        yield 'claude code' => ['claude-code', ExamTopic::ClaudeCode];
        yield 'prompt engineering' => ['prompt-engineering', ExamTopic::PromptEngineering];
        yield 'context management' => ['context-management', ExamTopic::ContextManagement];
        yield 'developer: agents and workflows' => ['dev-agents-workflows', ExamTopic::DevAgentsWorkflows];
        yield 'developer: applications' => ['dev-applications-integration', ExamTopic::DevApplicationsIntegration];
        yield 'developer: claude code' => ['dev-claude-code', ExamTopic::DevClaudeCode];
        yield 'developer: eval' => ['dev-eval-testing-debugging', ExamTopic::DevEvalTestingDebugging];
        yield 'developer: model selection' => ['dev-model-selection', ExamTopic::DevModelSelection];
        yield 'developer: prompt and context' => ['dev-prompt-context', ExamTopic::DevPromptContext];
        yield 'developer: security' => ['dev-security-safety', ExamTopic::DevSecuritySafety];
        yield 'developer: tools' => ['dev-tools-mcp', ExamTopic::DevToolsMcp];
    }

    #[DataProvider('domainFiles')]
    public function testFileNameGivesItsDomainAsCurrent(string $name, ExamTopic $topic): void
    {
        $assignment = new SourceTopicMap()->fileTopic($name);

        self::assertSame($topic, $assignment->topic);
        self::assertSame(Relevance::Current, $assignment->relevance);
    }

    /**
     * @return iterable<string, array{Certification}>
     */
    public static function certifications(): iterable
    {
        foreach (Certification::cases() as $certification) {
            yield $certification->value => [$certification];
        }
    }

    #[DataProvider('certifications')]
    public function testEveryDomainHasExactlyOneFileNameInTheOrderOfTheExamGuide(Certification $certification): void
    {
        $topics = [];

        foreach (SourceTopicMap::FILE_TOPICS as [$topic]) {
            if ($certification === $topic->certification()) {
                $topics[] = $topic;
            }
        }

        self::assertSame(ExamTopic::of($certification), $topics);
    }

    public function testFileNameIsTheDomainValueWithHyphensSoNoTwoCertificationsShareAName(): void
    {
        $names = [];

        foreach (SourceTopicMap::FILE_TOPICS as [$topic]) {
            $names[] = str_replace('_', '-', $topic->value);
        }

        self::assertSame($names, array_keys(SourceTopicMap::FILE_TOPICS));
        self::assertSame($names, array_values(array_unique($names)));
    }

    public function testUnknownFileFails(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIsOrContains('The topic file "cooking" has no exam topic.');

        new SourceTopicMap()->fileTopic('cooking');
    }

    public function testFingerprintIsAStableHash(): void
    {
        self::assertSame(new SourceTopicMap()->fingerprint(), new SourceTopicMap()->fingerprint());
        self::assertSame(64, strlen(new SourceTopicMap()->fingerprint()));
    }
}
