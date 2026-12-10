<?php

declare(strict_types=1);

namespace App\Tests\Bank;

use App\Bank\Reader\ChoicesJsonReader;
use App\Bank\Reader\ReaderSupport;
use App\Bank\SourceAnswer;
use App\Bank\SourceTopicMap;
use App\Enum\ExamTopic;
use App\Tests\JsonErrorPatternTrait;
use App\Tests\TempDirectoryTrait;
use PHPUnit\Framework\TestCase;
use Throwable;
use UnexpectedValueException;

final class ChoicesJsonReaderTest extends TestCase
{
    use JsonErrorPatternTrait;
    use TempDirectoryTrait;

    private const string FIXTURE = __DIR__ . '/../Fixtures/banks/choices';

    private ChoicesJsonReader $reader;

    protected function setUp(): void
    {
        $this->reader = new ChoicesJsonReader(new ReaderSupport(), new SourceTopicMap());
    }

    public function testCorrectIndexesMarkTheChoicesAndTheCodeGoesBelowTheStem(): void
    {
        $result = $this->reader->read(self::FIXTURE, 'pack:');

        self::assertCount(2, $result->questions);
        [$trueFalse, $multiple] = $result->questions;
        self::assertSame('pack:routing-01', $trueFalse->sourceId);
        self::assertFalse($trueFalse->shuffleAnswers);
        self::assertSame([false, true], array_map(static fn (SourceAnswer $answer): bool => $answer->correct, $trueFalse->answers));
        self::assertSame('Attributes are enough.', $trueFalse->explanation);
        self::assertTrue($multiple->shuffleAnswers);
        self::assertSame(['A', 'B', 'C'], array_map(static fn (SourceAnswer $answer): string => $answer->label, $multiple->answers));
        self::assertSame([true, false, true], array_map(static fn (SourceAnswer $answer): bool => $answer->correct, $multiple->answers));
        self::assertSame("What happens for /blog/abc?\n\nblog_show:\n    path: /blog/{id}\n    requirements:\n        id: '\\d+'", $multiple->text);
        self::assertSame('https://symfony.com/doc/8.0/routing.html#parameters-validation', $multiple->docPath);
    }

    public function testFileNameGivesTheTopicAndTheCategory(): void
    {
        $question = $this->reader->read(self::FIXTURE)->questions[0];

        self::assertSame(ExamTopic::ToolDesignMcp, $question->assignment->topic);
        self::assertSame('Tool Design & MCP Integration', $question->category);
        self::assertSame('routing-01', $question->sourceId);
    }

    public function testSkipsAndCountsAQuestionWithoutACorrectChoice(): void
    {
        self::assertSame(1, $this->reader->read(self::FIXTURE)->invalidCount);
    }

    public function testFileThatIsNoListFails(): void
    {
        $this->expectFailure('{"id": "x"}', UnexpectedValueException::class, 'needs a question list');
    }

    public function testBrokenJsonFails(): void
    {
        $errorEnd = self::JSON_SYNTAX_ERROR_END;
        $pattern = "~/claude-code\\.json {$errorEnd}~";
        $this->expectFailureMatching('[{', UnexpectedValueException::class, $pattern);
    }

    public function testEntryWithoutIdFails(): void
    {
        $this->expectFailure('[{"stem": "No id?", "choices": ["a"], "correct": [0]}]', UnexpectedValueException::class, 'needs a string id and stem');
    }

    public function testEntryWithoutChoiceListFails(): void
    {
        $this->expectFailure('[{"id": "x", "stem": "No choices?", "correct": [0]}]', UnexpectedValueException::class, 'needs a choice list and a correct list');
    }

    /**
     * @param class-string<Throwable> $exception
     */
    private function expectFailure(string $json, string $exception, string $message): void
    {
        $this->expectExceptionMessageIsOrContains($message);
        $this->readFailing($json, $exception);
    }

    /**
     * @param class-string<Throwable> $exception
     */
    private function readFailing(string $json, string $exception): void
    {
        $directory = $this->createTempDirectory('choices');
        file_put_contents("{$directory}/claude-code.json", $json);

        try {
            $this->expectException($exception);
            $this->reader->read($directory);
        } finally {
            $this->removeTempDirectory($directory);
        }
    }

    /**
     * @param class-string<Throwable> $exception
     */
    private function expectFailureMatching(string $json, string $exception, string $pattern): void
    {
        $this->expectExceptionMessageMatches($pattern);
        $this->readFailing($json, $exception);
    }
}
