<?php

declare(strict_types=1);

namespace App\Tests\Quiz;

use App\Enum\DebriefFilter;
use App\Enum\ExamTopic;
use App\Quiz\AttemptDebrief;
use App\Quiz\DebriefTopic;
use App\Quiz\ItemView;
use App\Quiz\Verdict;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AttemptDebriefTest extends TestCase
{
    public function testCountsEachItemOncePerVerdict(): void
    {
        $debrief = AttemptDebrief::fromItems([
            $this->view(1, ExamTopic::AgenticArchitecture, Verdict::Correct),
            $this->view(2, ExamTopic::AgenticArchitecture, Verdict::Wrong),
            $this->view(3, ExamTopic::AgenticArchitecture, Verdict::NotKnown),
            $this->view(4, ExamTopic::AgenticArchitecture, Verdict::Unanswered),
            $this->view(5, ExamTopic::AgenticArchitecture, Verdict::Unanswered, wasScored: false),
            $this->view(6, ExamTopic::AgenticArchitecture, Verdict::Correct, wasScored: false),
            $this->view(7, ExamTopic::AgenticArchitecture, Verdict::Wrong, wasScored: false),
        ]);

        self::assertSame(
            [1, 2, 2, 2],
            [$debrief->correctCount, $debrief->wrongCount, $debrief->unansweredCount, $debrief->notScoredCount],
        );
    }

    public function testTopicsCountOnlyScoredItemsAndComeWorstFirst(): void
    {
        $debrief = AttemptDebrief::fromItems([
            $this->view(1, ExamTopic::AgenticArchitecture, Verdict::Correct),
            $this->view(2, ExamTopic::AgenticArchitecture, Verdict::Wrong),
            $this->view(3, ExamTopic::AgenticArchitecture, Verdict::Correct, wasScored: false),
            $this->view(4, ExamTopic::ToolDesignMcp, Verdict::Correct),
            $this->view(5, ExamTopic::ClaudeCode, Verdict::Unanswered),
            $this->view(6, ExamTopic::PromptEngineering, Verdict::Wrong, wasScored: false),
        ]);

        $rows = array_map(
            static fn (DebriefTopic $row): string => "{$row->topic->value} {$row->accuracy->correct}/{$row->accuracy->total}",
            $debrief->topics,
        );

        self::assertSame(['claude_code 0/1', 'agentic_architecture 1/2', 'tool_design_mcp 1/1'], $rows);
        self::assertSame([ExamTopic::ClaudeCode, ExamTopic::AgenticArchitecture], $debrief->mistakeTopics());
    }

    public function testEqualSharesPutTheTopicWithMoreMistakesFirst(): void
    {
        $debrief = AttemptDebrief::fromItems([
            $this->view(1, ExamTopic::ToolDesignMcp, Verdict::Wrong),
            $this->view(2, ExamTopic::AgenticArchitecture, Verdict::Wrong),
            $this->view(3, ExamTopic::AgenticArchitecture, Verdict::NotKnown),
        ]);

        self::assertSame([ExamTopic::AgenticArchitecture, ExamTopic::ToolDesignMcp], $debrief->mistakeTopics());
    }

    public function testMistakesAreTheScoredWrongNotKnownAndUnansweredQuestions(): void
    {
        $debrief = AttemptDebrief::fromItems([
            $this->view(1, ExamTopic::AgenticArchitecture, Verdict::Correct),
            $this->view(2, ExamTopic::AgenticArchitecture, Verdict::Wrong),
            $this->view(3, ExamTopic::AgenticArchitecture, Verdict::NotKnown),
            $this->view(4, ExamTopic::AgenticArchitecture, Verdict::Unanswered),
            $this->view(5, ExamTopic::AgenticArchitecture, Verdict::Unanswered, wasScored: false),
            $this->view(6, ExamTopic::AgenticArchitecture, Verdict::Wrong, wasScored: false),
        ]);

        self::assertSame([102, 103, 104], $debrief->mistakeQuestionIds);
        self::assertSame(3, $debrief->mistakeCount());
    }

    public function testAnAttemptWithoutAMistakeHasNoMistakeTopic(): void
    {
        $debrief = AttemptDebrief::fromItems([$this->view(1, ExamTopic::AgenticArchitecture, Verdict::Correct)]);

        self::assertSame([], $debrief->mistakeTopics());
        self::assertSame(0, $debrief->mistakeCount());
    }

    public function testNoItemGivesAnEmptyDebrief(): void
    {
        $debrief = AttemptDebrief::fromItems([]);

        self::assertSame([], $debrief->topics);
        self::assertSame([], $debrief->mistakeTopics());
    }

    /**
     * @return iterable<string, array{DebriefFilter, Verdict, bool, bool, bool}>
     */
    public static function filterCases(): iterable
    {
        yield 'all keeps a correct item' => [DebriefFilter::All, Verdict::Correct, false, true, true];
        yield 'all keeps an unscored item' => [DebriefFilter::All, Verdict::Wrong, false, false, true];
        yield 'wrong keeps a wrong item' => [DebriefFilter::Wrong, Verdict::Wrong, false, true, true];
        yield 'wrong keeps a not known item' => [DebriefFilter::Wrong, Verdict::NotKnown, false, true, true];
        yield 'wrong keeps an unanswered item' => [DebriefFilter::Wrong, Verdict::Unanswered, false, true, true];
        yield 'wrong keeps an unanswered item that is not scored' => [DebriefFilter::Wrong, Verdict::Unanswered, false, false, true];
        yield 'wrong drops a wrong item that is not scored' => [DebriefFilter::Wrong, Verdict::Wrong, false, false, false];
        yield 'wrong drops a not known item that is not scored' => [DebriefFilter::Wrong, Verdict::NotKnown, false, false, false];
        yield 'wrong drops a correct item' => [DebriefFilter::Wrong, Verdict::Correct, true, true, false];
        yield 'wrong drops an ungraded item' => [DebriefFilter::Wrong, Verdict::NotGraded, false, false, false];
        yield 'flagged keeps a flagged item' => [DebriefFilter::Flagged, Verdict::Correct, true, true, true];
        yield 'flagged drops an unflagged item' => [DebriefFilter::Flagged, Verdict::Wrong, false, true, false];
    }

    #[DataProvider('filterCases')]
    public function testFilterKeepsTheItemsOfItsView(DebriefFilter $filter, Verdict $verdict, bool $isFlagged, bool $wasScored, bool $isKept): void
    {
        self::assertSame($isKept, $filter->keeps($verdict, $isFlagged, $wasScored));
    }

    private function view(int $position, ExamTopic $topic, Verdict $verdict, bool $wasScored = true): ItemView
    {
        return new ItemView(
            $position,
            "Question {$position}?",
            $topic,
            [],
            isFlagged: false,
            revealsAnswers: true,
            verdict: $verdict,
            wasScored: $wasScored,
            docUrl: null,
            help: null,
            fixStatus: null,
            fixNote: null,
            textBlocks: [],
            questionId: 100 + $position,
        );
    }
}
