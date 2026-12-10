<?php

declare(strict_types=1);

namespace App\Tests\Bank;

use App\Bank\Reader\CategoriesYamlReader;
use App\Bank\Reader\ReaderSupport;
use App\Bank\SourceAnswer;
use App\Bank\SourceQuestion;
use App\Bank\SourceTopicMap;
use App\Enum\ExamTopic;
use App\Enum\Relevance;
use App\Tests\TempDirectoryTrait;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class CategoriesYamlReaderTest extends TestCase
{
    use TempDirectoryTrait;

    private const string FIXTURE = __DIR__ . '/../Fixtures/banks/categories';

    private CategoriesYamlReader $reader;

    protected function setUp(): void
    {
        $this->reader = new CategoriesYamlReader(new ReaderSupport(), new SourceTopicMap());
    }

    public function testReadsTheQuestionsInFileOrderWithIdsTopicsAndExplanations(): void
    {
        $result = $this->reader->read(self::FIXTURE);

        self::assertSame(['PHP-01', 'ROUT-01', 'ROUT-03'], array_map(static fn (SourceQuestion $question): string => $question->sourceId, $result->questions));
        [$php, $route, $trueFalse] = $result->questions;
        self::assertSame(ExamTopic::AgenticArchitecture, $php->assignment->topic);
        self::assertSame(['3', '3.5'], array_map(static fn (SourceAnswer $answer): string => $answer->text, $php->answers));
        self::assertSame(ExamTopic::ToolDesignMcp, $route->assignment->topic);
        self::assertSame(Relevance::Current, $route->assignment->relevance);
        self::assertSame('Routing - Configuration', $route->category);
        self::assertSame('Which class is the route attribute?', $route->text);
        self::assertSame(['A', 'B'], array_map(static fn (SourceAnswer $answer): string => $answer->label, $route->answers));
        self::assertSame([true, false], array_map(static fn (SourceAnswer $answer): bool => $answer->correct, $route->answers));
        self::assertSame("The attribute is `#[Route]` in the Attribute namespace.\nThe <b>Annotation</b> alias is gone.", $route->explanation);
        self::assertSame('https://symfony.com/doc/8.0/routing.html#creating-routes-as-attributes', $route->docPath);
        self::assertTrue($route->shuffleAnswers);
        self::assertFalse($trueFalse->shuffleAnswers);
        self::assertSame('Routing - Matching', $trueFalse->category);
    }

    public function testCountsTheOutOfScopeAndTheInvalidEntries(): void
    {
        $result = $this->reader->read(self::FIXTURE);

        self::assertSame(1, $result->outOfScopeCount);
        self::assertSame(1, $result->invalidCount);
    }

    public function testIdPrefixKeepsSeveralFoldersApart(): void
    {
        $result = $this->reader->read(self::FIXTURE, 'mine:');

        self::assertSame('mine:PHP-01', $result->questions[0]->sourceId);
    }

    public function testEmptyFolderHoldsNoQuestion(): void
    {
        $directory = $this->createTempDirectory('categories');
        file_put_contents("{$directory}/README.md", "# not a bank file\n");

        try {
            $result = $this->reader->read($directory);
        } finally {
            $this->removeTempDirectory($directory);
        }

        self::assertSame([], $result->questions);
        self::assertSame(0, $result->invalidCount);
    }

    public function testUnknownTopicFileFails(): void
    {
        $directory = $this->createTempDirectory('categories');
        file_put_contents("{$directory}/cooking.yml", "categories: []\n");

        try {
            $this->expectException(UnexpectedValueException::class);
            $this->expectExceptionMessageIsOrContains('The topic file "cooking" has no exam topic.');
            $this->reader->read($directory);
        } finally {
            $this->removeTempDirectory($directory);
        }
    }

    public function testQuestionWithoutIdFails(): void
    {
        $directory = $this->createTempDirectory('categories');
        file_put_contents("{$directory}/claude-code.yml", "categories:\n  - name: 3.1 Settings\n    questions:\n      - question: 'No id?'\n        answers: [{value: a, correct: true}]\n");

        try {
            $this->expectException(UnexpectedValueException::class);
            $this->expectExceptionMessageIsOrContains('needs a string id and question');
            $this->reader->read($directory);
        } finally {
            $this->removeTempDirectory($directory);
        }
    }

    public function testFileWithoutCategoriesFails(): void
    {
        $directory = $this->createTempDirectory('categories');
        file_put_contents("{$directory}/claude-code.yml", "questions: []\n");

        try {
            $this->expectException(UnexpectedValueException::class);
            $this->expectExceptionMessageIsOrContains('needs a "categories" list');
            $this->reader->read($directory);
        } finally {
            $this->removeTempDirectory($directory);
        }
    }

    public function testCategoryWithoutNameFails(): void
    {
        $directory = $this->createTempDirectory('categories');
        file_put_contents("{$directory}/claude-code.yml", "categories:\n  - questions: []\n");

        try {
            $this->expectException(UnexpectedValueException::class);
            $this->expectExceptionMessageIsOrContains('needs a name and a question list');
            $this->reader->read($directory);
        } finally {
            $this->removeTempDirectory($directory);
        }
    }
}
