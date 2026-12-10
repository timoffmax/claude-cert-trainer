<?php

declare(strict_types=1);

namespace App\Tests\Quiz;

use App\Enum\AttemptMode;
use App\Enum\ExamTopic;
use App\Quiz\ExamRules;
use App\Quiz\QuizSetup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QuizSetupTest extends TestCase
{
    #[DataProvider('postedLengths')]
    public function testPresetOfReturnsOnlyAnOfferedPreset(string $value, ?int $expected): void
    {
        self::assertSame($expected, QuizSetup::presetOf($value));
    }

    public function testTheTimedExamSkipsTheDoubtedQuestionsAndTheDrillKeepsThem(): void
    {
        self::assertTrue(QuizSetup::timedExam()->skipsDoubted);
        self::assertFalse(QuizSetup::drill(5)->skipsDoubted);
    }

    public function testAReviewIsAnUnweightedRunOfEveryDomainThatKeepsTheDoubtedQuestions(): void
    {
        $review = QuizSetup::review(20);

        self::assertSame([AttemptMode::Review, 20, []], [$review->mode, $review->length, $review->topics]);
        self::assertSame([false, false], [$review->skipsDoubted, $review->isWeighted()]);
    }

    public function testADrillIsNotWeighted(): void
    {
        $drill = QuizSetup::drill(ExamRules::TIMED_EXAM_LENGTH);

        self::assertSame([AttemptMode::Drill, ExamRules::TIMED_EXAM_LENGTH, []], [$drill->mode, $drill->length, $drill->topics]);
        self::assertFalse($drill->isWeighted());
    }

    public function testADomainPracticeIsAShortUnweightedTrainingRunOfOneDomain(): void
    {
        $setup = QuizSetup::topicPractice(ExamTopic::ClaudeCode);

        self::assertSame(AttemptMode::Training, $setup->mode);
        self::assertSame([ExamTopic::ClaudeCode], $setup->topics);
        self::assertSame(10, $setup->length);
        self::assertFalse($setup->skipsDoubted);
        self::assertTrue($setup->hasTopics());
        self::assertFalse($setup->isWeighted());
    }

    #[DataProvider('weightedModes')]
    public function testATrainingOrExamRunIsWeightedOnlyWithoutTickedDomains(AttemptMode $mode): void
    {
        $all = new QuizSetup($mode, 20, skipsDoubted: false);
        $ticked = new QuizSetup($mode, 20, skipsDoubted: false, topics: [ExamTopic::ToolDesignMcp, ExamTopic::ContextManagement]);

        self::assertTrue($all->isWeighted());
        self::assertFalse($all->hasTopics());
        self::assertFalse($ticked->isWeighted());
        self::assertTrue($ticked->hasTopics());
    }

    #[DataProvider('unweightedModes')]
    public function testADrillOrAReviewIsNeverWeighted(AttemptMode $mode): void
    {
        $all = new QuizSetup($mode, 20, skipsDoubted: false);
        $ticked = new QuizSetup($mode, 20, skipsDoubted: false, topics: [ExamTopic::ToolDesignMcp]);

        self::assertFalse($all->isWeighted());
        self::assertFalse($ticked->isWeighted());
    }

    public function testTheTimedExamIsAWeightedRunOfTheRealExamLength(): void
    {
        $setup = QuizSetup::timedExam();

        self::assertSame([AttemptMode::TimedExam, 60, []], [$setup->mode, $setup->length, $setup->topics]);
        self::assertTrue($setup->isWeighted());
    }

    public function testTheDefaultLengthIsTheRealExamLengthOnlyForAnExamRun(): void
    {
        self::assertSame(60, QuizSetup::defaultLength(AttemptMode::Exam));
        self::assertSame(60, QuizSetup::defaultLength(AttemptMode::TimedExam));
        self::assertSame(10, QuizSetup::defaultLength(AttemptMode::Training));
        self::assertSame(10, QuizSetup::defaultLength(AttemptMode::Drill));
        self::assertSame(10, QuizSetup::defaultLength(AttemptMode::Review));
    }

    /**
     * @return iterable<string, array{AttemptMode}>
     */
    public static function weightedModes(): iterable
    {
        yield 'training' => [AttemptMode::Training];
        yield 'exam' => [AttemptMode::Exam];
        yield 'timed exam' => [AttemptMode::TimedExam];
    }

    /**
     * @return iterable<string, array{AttemptMode}>
     */
    public static function unweightedModes(): iterable
    {
        yield 'drill' => [AttemptMode::Drill];
        yield 'review' => [AttemptMode::Review];
    }

    /**
     * @return iterable<string, array{string, int|null}>
     */
    public static function postedLengths(): iterable
    {
        yield 'the smallest preset' => ['5', 5];
        yield 'the long default' => ['60', 60];
        yield 'the old long default' => ['75', null];
        yield 'empty' => ['', null];
        yield 'between two presets' => ['17', null];
        yield 'a preset with a leading zero' => ['05', null];
        yield 'a preset with a space' => [' 10', null];
        yield 'a word' => ['ten', null];
    }
}
