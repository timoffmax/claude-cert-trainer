<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Enum\Certification;
use App\Enum\ExamTopic;
use App\Enum\ReadinessState;
use App\Stats\Accuracy;
use App\Stats\AnswerEvent;
use App\Stats\ReadinessEstimator;
use App\Stats\ReadinessRules;
use App\Stats\TopicReadiness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReadinessEstimatorTest extends TestCase
{
    use AccuracyTotalsTrait;

    public function testOnlyTheLatestAnswerOfEachQuestionCounts(): void
    {
        $events = [
            new AnswerEvent(1, isCorrect: true, answeredAt: '2026-12-03 10:00:00', topic: ExamTopic::AgenticArchitecture),
            new AnswerEvent(1, isCorrect: false, answeredAt: '2026-12-01 10:00:00', topic: ExamTopic::AgenticArchitecture),
            new AnswerEvent(1, isCorrect: false, answeredAt: '2026-12-02 10:00:00', topic: ExamTopic::AgenticArchitecture),
            new AnswerEvent(2, isCorrect: true, answeredAt: '2026-12-01 10:00:00', topic: ExamTopic::AgenticArchitecture),
            new AnswerEvent(2, isCorrect: false, answeredAt: '2026-12-04 10:00:00', topic: ExamTopic::AgenticArchitecture),
            new AnswerEvent(3, isCorrect: false, answeredAt: '2026-12-01 10:00:00', topic: ExamTopic::ToolDesignMcp),
        ];

        $estimates = new ReadinessEstimator()->estimate($events, [], Certification::ClaudeArchitect);

        self::assertSame([2, 1], $this->totals($estimates[ExamTopic::AgenticArchitecture->value]->latest));
        self::assertSame([1, 0], $this->totals($estimates[ExamTopic::ToolDesignMcp->value]->latest));
    }

    public function testOfTwoAnswersOfOneTimeTheLaterInTheListCounts(): void
    {
        $events = [
            new AnswerEvent(1, isCorrect: false, answeredAt: '2026-12-01 10:00:00', topic: ExamTopic::AgenticArchitecture),
            new AnswerEvent(1, isCorrect: true, answeredAt: '2026-12-01 10:00:00', topic: ExamTopic::AgenticArchitecture),
        ];

        $estimates = new ReadinessEstimator()->estimate($events, [], Certification::ClaudeArchitect);

        self::assertSame([1, 1], $this->totals($estimates[ExamTopic::AgenticArchitecture->value]->latest));
    }

    public function testRetiredQuestionCountsNowhere(): void
    {
        $events = [
            new AnswerEvent(1, isCorrect: true, answeredAt: '2026-12-01 10:00:00', topic: ExamTopic::AgenticArchitecture),
            new AnswerEvent(2, isCorrect: false, answeredAt: '2026-12-01 10:00:00', topic: ExamTopic::AgenticArchitecture, isRetired: true),
            new AnswerEvent(2, isCorrect: false, answeredAt: '2026-12-02 10:00:00', topic: ExamTopic::AgenticArchitecture, isRetired: true),
        ];

        $estimates = new ReadinessEstimator()->estimate($events, [], Certification::ClaudeArchitect);

        self::assertSame([1, 1], $this->totals($estimates[ExamTopic::AgenticArchitecture->value]->latest));
    }

    public function testEveryTopicHasAnEstimateWithItsCoverageAndATopiclessEventCountsNowhere(): void
    {
        $events = [new AnswerEvent(1, isCorrect: true, answeredAt: '2026-12-01 10:00:00')];
        $coverage = [ExamTopic::ToolDesignMcp->value => ['pool' => 40, 'seen' => 12]];

        $estimates = new ReadinessEstimator()->estimate($events, $coverage, Certification::ClaudeArchitect);

        self::assertSame(array_column(ExamTopic::of(Certification::ClaudeArchitect), 'value'), array_keys($estimates));
        $tools = $estimates[ExamTopic::ToolDesignMcp->value];
        self::assertSame([ExamTopic::ToolDesignMcp, 40, 12, 0], [$tools->topic, $tools->poolCount, $tools->seenCount, $tools->latest->total]);
        self::assertSame([0, 0], [$estimates[ExamTopic::AgenticArchitecture->value]->poolCount, $estimates[ExamTopic::AgenticArchitecture->value]->seenCount]);
        self::assertSame(0, array_sum(array_map(static fn (TopicReadiness $estimate): int => $estimate->latest->total, $estimates)));
        self::assertFalse($tools->hasEnoughData());
    }

    public function testEstimateHoldsTheTopicsOfTheCertificationAndAnAnswerOfAnotherOneCountsNowhere(): void
    {
        $events = [
            new AnswerEvent(1, isCorrect: true, answeredAt: '2026-12-01 10:00:00', topic: ExamTopic::DevClaudeCode),
            new AnswerEvent(2, isCorrect: true, answeredAt: '2026-12-01 10:00:00', topic: ExamTopic::ClaudeCode),
        ];
        $coverage = [ExamTopic::DevClaudeCode->value => ['pool' => 8, 'seen' => 1], ExamTopic::ClaudeCode->value => ['pool' => 9, 'seen' => 1]];

        $estimates = new ReadinessEstimator()->estimate($events, $coverage, Certification::ClaudeDeveloper);

        self::assertSame(array_column(ExamTopic::of(Certification::ClaudeDeveloper), 'value'), array_keys($estimates));
        self::assertSame([1, 1], $this->totals($estimates[ExamTopic::DevClaudeCode->value]->latest));
        self::assertSame([8, 1], [$estimates[ExamTopic::DevClaudeCode->value]->poolCount, $estimates[ExamTopic::DevClaudeCode->value]->seenCount]);
        self::assertSame(1, array_sum(array_map(static fn (TopicReadiness $estimate): int => $estimate->latest->total, $estimates)));
    }

    /**
     * @return iterable<string, array{Certification}>
     */
    public static function everyCertification(): iterable
    {
        foreach (Certification::cases() as $certification) {
            yield $certification->value => [$certification];
        }
    }

    #[DataProvider('everyCertification')]
    public function testBandsLieAroundThePassLineOfTheCertification(Certification $certification): void
    {
        $estimator = new ReadinessEstimator();
        $passMark = $certification->passMarkPercent();
        $atRiskBelow = $passMark - ReadinessRules::BORDERLINE_MARGIN_POINTS;
        $readyFrom = $passMark + ReadinessRules::BORDERLINE_MARGIN_POINTS;

        self::assertSame(ReadinessState::AtRisk, $estimator->stateOf(new Accuracy(100, $atRiskBelow - 1), $certification));
        self::assertSame(ReadinessState::Borderline, $estimator->stateOf(new Accuracy(100, $atRiskBelow), $certification));
        self::assertSame(ReadinessState::Borderline, $estimator->stateOf(new Accuracy(100, $readyFrom - 1), $certification));
        self::assertSame(ReadinessState::Ready, $estimator->stateOf(new Accuracy(100, $readyFrom), $certification));
    }

    /**
     * @return iterable<string, array{int, int, ReadinessState}>
     */
    public static function accuracies(): iterable
    {
        yield 'nothing answered' => [0, 0, ReadinessState::NotEnoughData];
        yield 'one question short of the minimum' => [9, 9, ReadinessState::NotEnoughData];
        yield 'the minimum, all wrong' => [10, 0, ReadinessState::AtRisk];
        yield 'just below the at-risk line' => [100, 66, ReadinessState::AtRisk];
        yield 'a share that rounds down below the at-risk line' => [60, 40, ReadinessState::AtRisk];
        yield 'on the at-risk line' => [100, 67, ReadinessState::Borderline];
        yield 'just below the pass line' => [100, 71, ReadinessState::Borderline];
        yield 'on the pass line' => [25, 18, ReadinessState::Borderline];
        yield 'just above the pass line' => [100, 73, ReadinessState::Borderline];
        yield 'just below the ready line' => [100, 76, ReadinessState::Borderline];
        yield 'a share that rounds down below the ready line' => [13, 10, ReadinessState::Borderline];
        yield 'on the ready line' => [100, 77, ReadinessState::Ready];
        yield 'all right' => [10, 10, ReadinessState::Ready];
    }

    #[DataProvider('accuracies')]
    public function testStateFollowsTheMinimumCountAndTheBandAroundThePassLine(int $total, int $correct, ReadinessState $expected): void
    {
        $events = [];

        for ($questionId = 1; $questionId <= $total; ++$questionId) {
            $events[] = new AnswerEvent($questionId, ($questionId <= $correct), '2026-12-01 10:00:00', ExamTopic::ClaudeCode);
        }

        $estimator = new ReadinessEstimator();
        $routing = $estimator->estimate($events, [], Certification::ClaudeArchitect)[ExamTopic::ClaudeCode->value];

        self::assertSame($expected, $routing->state);
        self::assertSame($expected, $estimator->stateOf(new Accuracy($total, $correct), Certification::ClaudeArchitect));
        self::assertSame((ReadinessState::NotEnoughData !== $expected), $routing->hasEnoughData());
    }
}
