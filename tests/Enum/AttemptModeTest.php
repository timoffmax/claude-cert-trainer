<?php

declare(strict_types=1);

namespace App\Tests\Enum;

use App\Enum\AttemptMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AttemptModeTest extends TestCase
{
    #[DataProvider('modes')]
    public function testEveryModeButTheDrillAndTheReviewPrefersUnseenQuestions(AttemptMode $mode, bool $expected): void
    {
        self::assertSame($expected, $mode->prefersUnseenQuestions());
    }

    #[DataProvider('modes')]
    public function testEveryModeButTheDrillAndTheReviewPicksDomains(AttemptMode $mode, bool $expected): void
    {
        self::assertSame($expected, $mode->picksDomains());
    }

    #[DataProvider('doubtDefaults')]
    public function testOnlyTheExamModesSkipTheDoubtedQuestionsByDefault(AttemptMode $mode, bool $expected): void
    {
        self::assertSame($expected, $mode->skipsDoubtedByDefault());
    }

    public function testOnlyTheExamModesHideTheVerdictsAndEveryModeHasALabel(): void
    {
        $examRuns = array_filter(AttemptMode::cases(), static fn (AttemptMode $mode): bool => $mode->isExamRun());
        $labels = array_map(static fn (AttemptMode $mode): string => $mode->label(), AttemptMode::cases());

        self::assertSame([AttemptMode::Exam, AttemptMode::TimedExam], array_values($examRuns));
        self::assertSame(['Training', 'Exam', 'Timed exam', 'Drill', 'Review'], $labels);
    }

    /**
     * @return iterable<string, array{AttemptMode, bool}>
     */
    public static function doubtDefaults(): iterable
    {
        yield 'training' => [AttemptMode::Training, false];
        yield 'exam' => [AttemptMode::Exam, true];
        yield 'timed exam' => [AttemptMode::TimedExam, true];
        yield 'drill' => [AttemptMode::Drill, false];
        yield 'review' => [AttemptMode::Review, false];
    }

    /**
     * @return iterable<string, array{AttemptMode, bool}>
     */
    public static function modes(): iterable
    {
        yield 'training' => [AttemptMode::Training, true];
        yield 'exam' => [AttemptMode::Exam, true];
        yield 'timed exam' => [AttemptMode::TimedExam, true];
        yield 'drill' => [AttemptMode::Drill, false];
        yield 'review' => [AttemptMode::Review, false];
    }
}
