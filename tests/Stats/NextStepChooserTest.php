<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Enum\Certification;
use App\Enum\ExamTopic;
use App\Enum\NextStepKind;
use App\Stats\Accuracy;
use App\Stats\DashboardSummary;
use App\Stats\ExamScore;
use App\Stats\NextStepChooser;
use App\Stats\ReadinessEstimator;
use App\Stats\TopicReadiness;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NextStepChooserTest extends TestCase
{
    private const string NOW = '2026-12-09 12:00:00';

    private const string RECENT_EXAM = '2026-12-02 12:00:00';

    private const string OLD_EXAM = '2026-12-02 11:59:59';

    private const int EXAM_LENGTH = 60;

    /** 48 of 60 is 80%: above the pass line. */
    private const int PASSED_CORRECT = 48;

    /** 44 of 60 is 73%: the fewest right answers that reach the pass line of 72%. */
    private const int JUST_PASSED_CORRECT = 44;

    /** 43 of 60 is 71%: one percent below the pass line. */
    private const int FAILED_CORRECT = 43;

    /** With 100 questions the right answers are the percent. */
    private const int PERCENT_EXAM_LENGTH = 100;

    private const int POOL = 500;

    private const int SMALL_POOL = 40;

    public function testWithoutAScoredAnswerTheStepIsTheWelcomeWhateverElseHolds(): void
    {
        $summary = $this->summary(scored: 0, dueCount: 3, weakCount: 2);

        self::assertSame([NextStepKind::Welcome, 0], $this->choose($summary));
    }

    public function testDueReviewsComeBeforeWeakQuestions(): void
    {
        $summary = $this->summary(dueCount: 3, weakCount: 2, seenCount: NextStepChooser::EXAM_MIN_SEEN);

        self::assertSame([NextStepKind::Review, 3], $this->choose($summary));
    }

    public function testWeakQuestionsComeBeforeTheTimedExam(): void
    {
        $summary = $this->summary(weakCount: 2, seenCount: NextStepChooser::EXAM_MIN_SEEN);

        self::assertSame([NextStepKind::Drill, 2], $this->choose($summary));
    }

    public function testATopicAtRiskIsNoStepOfItsOwn(): void
    {
        $topics = [$this->topic(ExamTopic::AgenticArchitecture, 10, 6), $this->topic(ExamTopic::ToolDesignMcp, 10, 2), $this->topic(ExamTopic::ClaudeCode, 5, 0)];

        self::assertSame([NextStepKind::TimedExam, 0], $this->choose($this->summary(seenCount: NextStepChooser::EXAM_MIN_SEEN, topics: $topics)));
        self::assertSame([NextStepKind::Training, 0], $this->choose($this->summary(lastExamAt: self::RECENT_EXAM, seenCount: NextStepChooser::EXAM_MIN_SEEN, topics: $topics)));
    }

    public function testTimedExamWhenEveryRatedTopicIsReadyEvenRightAfterAnExam(): void
    {
        $topics = [$this->topic(ExamTopic::AgenticArchitecture, 10, 9), $this->topic(ExamTopic::ToolDesignMcp, 100, 77), $this->topic(ExamTopic::ClaudeCode, 5, 0)];
        $summary = $this->summary(lastExamAt: self::NOW, seenCount: NextStepChooser::EXAM_MIN_SEEN, topics: $topics);

        self::assertSame([NextStepKind::TimedExam, 0], $this->choose($summary));
    }

    public function testAFailedLastExamTakesTheReadyTopicsReasonAwayUntilThePauseIsOver(): void
    {
        $ready = [$this->topic(ExamTopic::AgenticArchitecture, 10, 9)];
        $seen = NextStepChooser::EXAM_MIN_SEEN;
        $failedRecently = $this->summary(lastExamAt: self::RECENT_EXAM, seenCount: $seen, topics: $ready, lastExamCorrect: self::FAILED_CORRECT);
        $failedLongAgo = $this->summary(lastExamAt: self::OLD_EXAM, seenCount: $seen, topics: $ready, lastExamCorrect: self::FAILED_CORRECT);
        $passedRecently = $this->summary(lastExamAt: self::RECENT_EXAM, seenCount: $seen, topics: $ready);
        $justPassedRecently = $this->summary(lastExamAt: self::RECENT_EXAM, seenCount: $seen, topics: $ready, lastExamCorrect: self::JUST_PASSED_CORRECT);

        self::assertSame([NextStepKind::Training, 0], $this->choose($failedRecently));
        self::assertSame([NextStepKind::TimedExam, 0], $this->choose($failedLongAgo));
        self::assertSame([NextStepKind::TimedExam, 0], $this->choose($passedRecently));
        self::assertSame([NextStepKind::TimedExam, 0], $this->choose($justPassedRecently));
    }

    public function testAPoolSmallerThanTheMinimumNeedsOnlyEveryQuestionSeen(): void
    {
        $chooser = new NextStepChooser();
        $allSeen = $this->summary(seenCount: self::SMALL_POOL, poolCount: self::SMALL_POOL);
        $oneUnseen = $this->summary(seenCount: self::SMALL_POOL - 1, poolCount: self::SMALL_POOL);

        self::assertSame([NextStepKind::TimedExam, 0], $this->choose($allSeen));
        self::assertSame([NextStepKind::Training, 0], $this->choose($oneUnseen));
        self::assertSame(self::SMALL_POOL, $chooser->examMinSeen($allSeen));
        self::assertSame(NextStepChooser::EXAM_MIN_SEEN, $chooser->examMinSeen($this->summary()));
    }

    public function testTimedExamWithoutOneInTheLastSevenDays(): void
    {
        $borderline = [$this->topic(ExamTopic::AgenticArchitecture, 10, 7)];

        self::assertSame([NextStepKind::TimedExam, 0], $this->choose($this->summary(seenCount: NextStepChooser::EXAM_MIN_SEEN, topics: $borderline)));
        self::assertSame([NextStepKind::TimedExam, 0], $this->choose($this->summary(lastExamAt: self::OLD_EXAM, seenCount: NextStepChooser::EXAM_MIN_SEEN, topics: $borderline)));
    }

    public function testBelowTheMinimumOfSeenQuestionsTheStepIsTrainingInPlaceOfTheTimedExam(): void
    {
        $ready = [$this->topic(ExamTopic::AgenticArchitecture, 10, 9)];
        $belowMinimum = NextStepChooser::EXAM_MIN_SEEN - 1;

        self::assertSame([NextStepKind::Training, 0], $this->choose($this->summary(seenCount: $belowMinimum, topics: $ready)));
        self::assertSame([NextStepKind::Training, 0], $this->choose($this->summary(lastExamAt: self::OLD_EXAM, seenCount: $belowMinimum)));
        self::assertSame([NextStepKind::TimedExam, 0], $this->choose($this->summary(seenCount: NextStepChooser::EXAM_MIN_SEEN, topics: $ready)));
    }

    public function testTrainingAfterARecentExamWhileATopicIsBorderlineOrNoTopicIsRated(): void
    {
        $borderline = [$this->topic(ExamTopic::AgenticArchitecture, 10, 9), $this->topic(ExamTopic::ToolDesignMcp, 10, 7)];
        $unrated = [$this->topic(ExamTopic::AgenticArchitecture, 9, 9)];

        self::assertSame([NextStepKind::Training, 0], $this->choose($this->summary(lastExamAt: self::RECENT_EXAM, seenCount: NextStepChooser::EXAM_MIN_SEEN, topics: $borderline)));
        self::assertSame([NextStepKind::Training, 0], $this->choose($this->summary(lastExamAt: self::RECENT_EXAM, seenCount: NextStepChooser::EXAM_MIN_SEEN, topics: $unrated)));
    }

    public function testWeakestTopicsAreTheRatedOnesLowestFirstInExamOrderOnATieCutToTheLimit(): void
    {
        $topics = [
            $this->topic(ExamTopic::AgenticArchitecture, 10, 8),
            $this->topic(ExamTopic::ToolDesignMcp, 10, 5),
            $this->topic(ExamTopic::ClaudeCode, 9, 0),
            $this->topic(ExamTopic::PromptEngineering, 20, 10),
            $this->topic(ExamTopic::ContextManagement, 10, 10),
        ];
        $summary = $this->summary(topics: $topics);

        $weakest = array_map(static fn (TopicReadiness $topic): ExamTopic => $topic->topic, $summary->weakestTopics(3));

        self::assertSame([ExamTopic::ToolDesignMcp, ExamTopic::PromptEngineering, ExamTopic::AgenticArchitecture], $weakest);
        self::assertFalse($summary->isEveryRatedTopicReady());
        self::assertSame([], $this->summary()->weakestTopics(3));
        self::assertFalse($this->summary()->isEveryRatedTopicReady());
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
    public function testTheLastExamIsComparedWithThePassLineOfTheCertificationOfTheSummary(Certification $certification): void
    {
        $passMark = $certification->passMarkPercent();
        $ready = [$this->topic($certification->topics()[0], 10, 10)];
        $seen = NextStepChooser::EXAM_MIN_SEEN;
        $onTheLine = $this->summary(lastExamAt: self::RECENT_EXAM, seenCount: $seen, topics: $ready, lastExamCorrect: $passMark, examLength: self::PERCENT_EXAM_LENGTH, certification: $certification);
        $below = $this->summary(lastExamAt: self::RECENT_EXAM, seenCount: $seen, topics: $ready, lastExamCorrect: $passMark - 1, examLength: self::PERCENT_EXAM_LENGTH, certification: $certification);

        self::assertSame($certification, $onTheLine->certification);
        self::assertSame([NextStepKind::TimedExam, 0], $this->choose($onTheLine));
        self::assertSame([NextStepKind::Training, 0], $this->choose($below));
    }

    /**
     * @param list<TopicReadiness> $topics
     */
    private function summary(
        int $scored = 20,
        int $dueCount = 0,
        int $weakCount = 0,
        ?string $lastExamAt = null,
        int $seenCount = 20,
        array $topics = [],
        int $lastExamCorrect = self::PASSED_CORRECT,
        int $poolCount = self::POOL,
        int $examLength = self::EXAM_LENGTH,
        Certification $certification = Certification::ClaudeArchitect,
    ): DashboardSummary {
        $lastExam = null;

        if (null !== $lastExamAt) {
            $lastExam = new ExamScore(1, new DateTimeImmutable($lastExamAt), new Accuracy($examLength, $lastExamCorrect));
        }

        return new DashboardSummary($certification, new Accuracy($scored, $scored), new Accuracy($scored, $scored), $lastExam, $seenCount, $poolCount, $weakCount, $dueCount, $topics);
    }

    private function topic(ExamTopic $topic, int $total, int $correct): TopicReadiness
    {
        $latest = new Accuracy($total, $correct);

        return new TopicReadiness($topic, $latest, 50, $total, new ReadinessEstimator()->stateOf($latest, $topic->certification()));
    }

    /**
     * @return array{NextStepKind, int}
     */
    private function choose(DashboardSummary $summary): array
    {
        $step = new NextStepChooser()->choose($summary, new DateTimeImmutable(self::NOW));

        return [$step->kind, $step->count];
    }
}
