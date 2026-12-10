<?php

declare(strict_types=1);

namespace App\Tests\Quiz;

use App\Bank\ImportedQuestion;
use App\Entity\QuestionFix;
use App\Enum\Bank;
use App\Enum\ExamTopic;
use App\Enum\FixStatus;
use App\Enum\Relevance;
use App\Quiz\Scorer;
use App\Tests\QuestionFactoryTrait;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class ScorerTest extends TestCase
{
    use QuestionFactoryTrait;

    private Scorer $scorer;

    protected function setUp(): void
    {
        $this->scorer = new Scorer();
    }

    public function testExactKeySetIsCorrectInAnyOrder(): void
    {
        $question = $this->makeQuestion('q', [true, false, true, false]);

        $grade = $this->scorer->grade($question, null, ['q-c', 'q-a'], countsUnanswered: false);

        self::assertTrue($grade->isCorrect);
        self::assertTrue($grade->wasScored);
        self::assertSame(['q-a', 'q-c'], $grade->correctKeys);
    }

    public function testKeysThatLookNumericMatchInEveryOrder(): void
    {
        // Under SORT_REGULAR these compare in a cycle: 1e.. < 5f.. and 5f.. < 90.. as strings, 90.. < 1e.. as numbers.
        $keys = ['1e1111111111', '5f0000000000', '900000000000'];
        $orders = [[0, 1, 2], [0, 2, 1], [1, 0, 2], [1, 2, 0], [2, 0, 1], [2, 1, 0]];
        $question = $this->makeQuestion('q', [true, true, true]);
        $fix = new QuestionFix($question, FixStatus::Overridden, $keys, null, null, new DateTimeImmutable('2026-12-07 12:00:00'));

        foreach ($orders as $order) {
            $selected = array_map(static fn (int $index): string => $keys[$index], $order);

            $grade = $this->scorer->grade($question, $fix, $selected, countsUnanswered: false);

            self::assertTrue($grade->isCorrect, implode(',', $selected));
        }
    }

    public function testPartOfTheCorrectKeysIsWrong(): void
    {
        $question = $this->makeQuestion('q', [true, false, true, false]);

        $grade = $this->scorer->grade($question, null, ['q-a'], countsUnanswered: false);

        self::assertFalse($grade->isCorrect);
        self::assertTrue($grade->wasScored);
    }

    public function testCorrectKeysPlusAWrongOneIsWrong(): void
    {
        $question = $this->makeQuestion('q', [true, false, true, false]);

        $grade = $this->scorer->grade($question, null, ['q-a', 'q-b', 'q-c'], countsUnanswered: false);

        self::assertFalse($grade->isCorrect);
    }

    public function testRepeatedKeyStillMatches(): void
    {
        $question = $this->makeQuestion('q', [true, false]);

        $grade = $this->scorer->grade($question, null, ['q-a', 'q-a'], countsUnanswered: false);

        self::assertTrue($grade->isCorrect);
    }

    public function testUnansweredIsUngradedInTraining(): void
    {
        $question = $this->makeQuestion('q');

        $grade = $this->scorer->grade($question, null, null, countsUnanswered: false);

        self::assertNull($grade->isCorrect);
        self::assertFalse($grade->wasScored);
    }

    public function testUnansweredIsWrongWhenTheRunCountsIt(): void
    {
        $question = $this->makeQuestion('q');

        $grade = $this->scorer->grade($question, null, null, countsUnanswered: true);

        self::assertFalse($grade->isCorrect);
        self::assertTrue($grade->wasScored);
    }

    public function testOverriddenFixReplacesTheBankKeys(): void
    {
        $question = $this->makeQuestion('q', [true, false]);
        $fix = new QuestionFix($question, FixStatus::Overridden, ['q-b'], note: null, docUrl: null, now: new DateTimeImmutable());

        $bankAnswer = $this->scorer->grade($question, $fix, ['q-a'], countsUnanswered: false);
        $fixAnswer = $this->scorer->grade($question, $fix, ['q-b'], countsUnanswered: false);

        self::assertFalse($bankAnswer->isCorrect);
        self::assertTrue($fixAnswer->isCorrect);
        self::assertTrue($fixAnswer->wasScored);
        self::assertSame(['q-b'], $fixAnswer->correctKeys);
    }

    public function testDisputedQuestionIsGradedButNotScored(): void
    {
        $question = $this->makeQuestion('q', [true, false]);
        $fix = new QuestionFix($question, FixStatus::Disputed, [], note: null, docUrl: null, now: new DateTimeImmutable());

        $answered = $this->scorer->grade($question, $fix, ['q-a'], countsUnanswered: false);
        $unanswered = $this->scorer->grade($question, $fix, null, countsUnanswered: true);

        self::assertTrue($answered->isCorrect);
        self::assertFalse($answered->wasScored);
        self::assertSame(['q-a'], $answered->correctKeys);
        self::assertFalse($unanswered->wasScored);
    }

    public function testExcludedQuestionIsNotScored(): void
    {
        $question = $this->makeQuestion('q', [true, false]);
        $fix = new QuestionFix($question, FixStatus::Excluded, [], note: null, docUrl: null, now: new DateTimeImmutable());

        $grade = $this->scorer->grade($question, $fix, ['q-b'], countsUnanswered: false);

        self::assertFalse($grade->isCorrect);
        self::assertFalse($grade->wasScored);
    }

    public function testStaleOverrideFallsBackToTheBankKeysAndIsNotScored(): void
    {
        $question = $this->makeQuestion('q', [true, false]);
        $fix = new QuestionFix($question, FixStatus::Overridden, ['q-b'], note: null, docUrl: null, now: new DateTimeImmutable());
        $answers = [
            ['key' => 'q-a', 'label' => 'A', 'text' => 'Answer a of q', 'correct' => true],
            ['key' => 'q-new', 'label' => 'B', 'text' => 'Edited answer', 'correct' => false],
        ];
        $question->applyImport(new ImportedQuestion('claude-architect:q', Bank::ClaudeArchitect, '1.1 Agentic loops', ExamTopic::AgenticArchitecture, Relevance::Current, 'Question q?', $answers, shuffleAnswers: true, docPath: null, docUrl: null, help: null, contentHash: hash('sha256', 'edited')));
        self::assertTrue($fix->isStale());

        $answered = $this->scorer->grade($question, $fix, ['q-a'], countsUnanswered: false);
        $unanswered = $this->scorer->grade($question, $fix, null, countsUnanswered: true);

        self::assertTrue($answered->isCorrect);
        self::assertFalse($answered->wasScored);
        self::assertSame(['q-a'], $answered->correctKeys);
        self::assertFalse($unanswered->wasScored);
    }
}
