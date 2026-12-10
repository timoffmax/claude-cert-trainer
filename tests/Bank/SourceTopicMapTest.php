<?php

declare(strict_types=1);

namespace App\Tests\Bank;

use App\Bank\SourceTopicMap;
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
    }

    #[DataProvider('domainFiles')]
    public function testFileNameGivesItsDomainAsCurrent(string $name, ExamTopic $topic): void
    {
        $assignment = new SourceTopicMap()->fileTopic($name);

        self::assertSame($topic, $assignment->topic);
        self::assertSame(Relevance::Current, $assignment->relevance);
    }

    public function testEveryDomainHasExactlyOneFileNameInTheOrderOfTheExamGuide(): void
    {
        $map = new SourceTopicMap();
        $topics = array_map(static fn (string $name): ExamTopic => $map->fileTopic($name)->topic, array_keys(SourceTopicMap::FILE_TOPICS));

        self::assertSame(ExamTopic::cases(), $topics);
    }

    public function testFileNameIsTheDomainValueWithHyphens(): void
    {
        $names = array_map(static fn (ExamTopic $topic): string => str_replace('_', '-', $topic->value), ExamTopic::cases());

        self::assertSame($names, array_keys(SourceTopicMap::FILE_TOPICS));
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
