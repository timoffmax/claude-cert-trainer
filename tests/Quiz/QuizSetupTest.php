<?php

declare(strict_types=1);

namespace App\Tests\Quiz;

use App\Enum\AttemptMode;
use App\Enum\Certification;
use App\Enum\ExamTopic;
use App\Quiz\QuizSetup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QuizSetupTest extends TestCase
{
    #[DataProvider('postedLengths')]
    public function testPresetOfReturnsOnlyAnOfferedPreset(string $value, ?int $expected): void
    {
        self::assertSame($expected, QuizSetup::presetOf($value, Certification::ClaudeArchitect));
    }

    public function testTheTimedExamSkipsTheDoubtedQuestionsAndTheDrillKeepsThem(): void
    {
        self::assertTrue(QuizSetup::timedExam(Certification::ClaudeArchitect)->skipsDoubted);
        self::assertFalse(QuizSetup::drill(5, Certification::ClaudeArchitect)->skipsDoubted);
    }

    public function testAReviewIsAnUnweightedRunOfEveryDomainThatKeepsTheDoubtedQuestions(): void
    {
        $review = QuizSetup::review(20, Certification::ClaudeArchitect);

        self::assertSame([AttemptMode::Review, 20, []], [$review->mode, $review->length, $review->topics]);
        self::assertSame([false, false], [$review->skipsDoubted, $review->isWeighted()]);
    }

    public function testADrillIsNotWeighted(): void
    {
        $drill = QuizSetup::drill(60, Certification::ClaudeArchitect);

        self::assertSame([AttemptMode::Drill, 60, []], [$drill->mode, $drill->length, $drill->topics]);
        self::assertFalse($drill->isWeighted());
    }

    public function testADomainPracticeIsAShortUnweightedTrainingRunOfOneDomain(): void
    {
        $setup = QuizSetup::topicPractice(ExamTopic::ClaudeCode);

        self::assertSame(AttemptMode::Training, $setup->mode);
        self::assertSame([ExamTopic::ClaudeCode], $setup->topics);
        self::assertSame(Certification::ClaudeArchitect, $setup->certification);
        self::assertSame(10, $setup->length);
        self::assertFalse($setup->skipsDoubted);
        self::assertTrue($setup->hasTopics());
        self::assertFalse($setup->isWeighted());
    }

    #[DataProvider('weightedModes')]
    public function testATrainingOrExamRunIsWeightedOnlyWithoutTickedDomains(AttemptMode $mode): void
    {
        $all = new QuizSetup($mode, Certification::ClaudeArchitect, 20, skipsDoubted: false);
        $ticked = new QuizSetup($mode, Certification::ClaudeArchitect, 20, skipsDoubted: false, topics: [ExamTopic::ToolDesignMcp, ExamTopic::ContextManagement]);

        self::assertTrue($all->isWeighted());
        self::assertFalse($all->hasTopics());
        self::assertFalse($ticked->isWeighted());
        self::assertTrue($ticked->hasTopics());
    }

    #[DataProvider('unweightedModes')]
    public function testADrillOrAReviewIsNeverWeighted(AttemptMode $mode): void
    {
        $all = new QuizSetup($mode, Certification::ClaudeArchitect, 20, skipsDoubted: false);
        $ticked = new QuizSetup($mode, Certification::ClaudeArchitect, 20, skipsDoubted: false, topics: [ExamTopic::ToolDesignMcp]);

        self::assertFalse($all->isWeighted());
        self::assertFalse($ticked->isWeighted());
    }

    public function testTheTimedExamIsAWeightedRunOfTheRealExamLength(): void
    {
        $setup = QuizSetup::timedExam(Certification::ClaudeArchitect);

        self::assertSame([AttemptMode::TimedExam, 60, []], [$setup->mode, $setup->length, $setup->topics]);
        self::assertTrue($setup->isWeighted());
    }

    public function testTheDefaultLengthIsTheRealExamLengthOnlyForAnExamRun(): void
    {
        self::assertSame(60, QuizSetup::defaultLength(AttemptMode::Exam, Certification::ClaudeArchitect));
        self::assertSame(60, QuizSetup::defaultLength(AttemptMode::TimedExam, Certification::ClaudeArchitect));
        self::assertSame(10, QuizSetup::defaultLength(AttemptMode::Training, Certification::ClaudeArchitect));
        self::assertSame(10, QuizSetup::defaultLength(AttemptMode::Drill, Certification::ClaudeArchitect));
        self::assertSame(10, QuizSetup::defaultLength(AttemptMode::Review, Certification::ClaudeArchitect));
    }

    public function testTheLengthPresetsEndWithTheExamLengthOfTheCertification(): void
    {
        self::assertSame([5, 10, 20, 40, 60], QuizSetup::lengthPresets(Certification::ClaudeArchitect));
        self::assertSame([5, 10, 20, 40, 70], QuizSetup::lengthPresets(Certification::ClaudeDeveloper));
    }

    public function testThePresetsAndDefaultsOfTheDeveloperCertificationUseItsExamLength(): void
    {
        $developer = Certification::ClaudeDeveloper;

        self::assertSame(70, QuizSetup::presetOf('70', $developer));
        self::assertNull(QuizSetup::presetOf('60', $developer));
        self::assertNull(QuizSetup::presetOf('70', Certification::ClaudeArchitect));
        self::assertSame(70, QuizSetup::defaultLength(AttemptMode::Exam, $developer));
        self::assertSame(70, QuizSetup::defaultLength(AttemptMode::TimedExam, $developer));
        self::assertSame(10, QuizSetup::defaultLength(AttemptMode::Training, $developer));
    }

    public function testTheTimedExamOfTheDeveloperCertificationHasItsLength(): void
    {
        $setup = QuizSetup::timedExam(Certification::ClaudeDeveloper);

        self::assertSame([AttemptMode::TimedExam, Certification::ClaudeDeveloper, 70, []], [$setup->mode, $setup->certification, $setup->length, $setup->topics]);
        self::assertTrue($setup->isWeighted());
    }

    public function testEveryFactoryKeepsTheGivenCertification(): void
    {
        $developer = Certification::ClaudeDeveloper;

        self::assertSame($developer, QuizSetup::drill(5, $developer)->certification);
        self::assertSame($developer, QuizSetup::review(5, $developer)->certification);
        self::assertSame(Certification::ClaudeArchitect, QuizSetup::timedExam(Certification::ClaudeArchitect)->certification);
    }

    public function testADomainPracticeTakesTheCertificationOfItsDomain(): void
    {
        $setup = QuizSetup::topicPractice(ExamTopic::DevToolsMcp);

        self::assertSame(Certification::ClaudeDeveloper, $setup->certification);
        self::assertSame([ExamTopic::DevToolsMcp], $setup->topics);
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
