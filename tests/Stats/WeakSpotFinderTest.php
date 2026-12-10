<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Stats\AnswerEvent;
use App\Stats\DrillRules;
use App\Stats\WeakSpot;
use App\Stats\WeakSpotFinder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WeakSpotFinderTest extends TestCase
{
    private const int QUESTION = 7;

    /**
     * @return iterable<string, array{list<bool>, array{int, int}|null}>
     */
    public static function histories(): iterable
    {
        yield 'never wrong' => [[true, true, true], null];
        yield 'one wrong' => [[false], [1, 0]];
        yield 'wrong then one right' => [[false, true], [1, 1]];
        yield 'wrong then two right leaves' => [[false, true, true], null];
        yield 'right before the wrong does not count' => [[true, true, false, true], [1, 1]];
        yield 'a new wrong resets the streak' => [[false, true, true, false], [2, 0]];
        yield 'leaves again after a second wrong' => [[false, true, false, true, true], null];
    }

    /**
     * @param list<bool> $verdicts
     * @param array{int, int}|null $expected wrong count and right streak, null when the question is not weak
     */
    #[DataProvider('histories')]
    public function testQuestionIsWeakUntilTwoRightAnswersInARowFollowItsLastWrongOne(array $verdicts, ?array $expected): void
    {
        $events = [];

        foreach ($verdicts as $index => $isCorrect) {
            $events[] = new AnswerEvent(self::QUESTION, $isCorrect, sprintf('2026-12-0%d 10:00:00', $index + 1));
        }

        $spots = new WeakSpotFinder()->find($events, DrillRules::DRILL_EXIT_STREAK);

        $actual = array_map(static fn (WeakSpot $spot): array => [$spot->wrongCount, $spot->rightStreak], $spots);
        self::assertSame((null === $expected) ? [] : [$expected], $actual);
    }

    public function testHistoryIsReadInAnswerTimeOrderWhateverTheInputOrder(): void
    {
        $events = [
            new AnswerEvent(self::QUESTION, isCorrect: true, answeredAt: '2026-12-03 10:00:00'),
            new AnswerEvent(self::QUESTION, isCorrect: false, answeredAt: '2026-12-01 10:00:00'),
            new AnswerEvent(self::QUESTION, isCorrect: true, answeredAt: '2026-12-02 10:00:00'),
        ];

        self::assertSame([], new WeakSpotFinder()->find($events, DrillRules::DRILL_EXIT_STREAK));
    }

    public function testAnswersOfOneTimeKeepTheirGivenOrder(): void
    {
        $events = [
            new AnswerEvent(self::QUESTION, isCorrect: true, answeredAt: '2026-12-01 10:00:00'),
            new AnswerEvent(self::QUESTION, isCorrect: true, answeredAt: '2026-12-01 10:00:00'),
            new AnswerEvent(self::QUESTION, isCorrect: false, answeredAt: '2026-12-01 10:00:00'),
        ];

        $spots = new WeakSpotFinder()->find($events, DrillRules::DRILL_EXIT_STREAK);

        self::assertCount(1, $spots);
        self::assertSame(0, $spots[0]->rightStreak);
    }

    public function testExitStreakIsAParameter(): void
    {
        $events = [
            new AnswerEvent(self::QUESTION, isCorrect: false, answeredAt: '2026-12-01 10:00:00'),
            new AnswerEvent(self::QUESTION, isCorrect: true, answeredAt: '2026-12-02 10:00:00'),
            new AnswerEvent(self::QUESTION, isCorrect: true, answeredAt: '2026-12-03 10:00:00'),
        ];

        $spots = new WeakSpotFinder()->find($events, 3);

        self::assertSame([2], array_map(static fn (WeakSpot $spot): int => $spot->rightStreak, $spots));
    }

    public function testSpotsComeMostRecentLastWrongFirstWithTheirLastWrongTime(): void
    {
        $events = [
            new AnswerEvent(1, isCorrect: false, answeredAt: '2026-12-01 10:00:00'),
            new AnswerEvent(2, isCorrect: false, answeredAt: '2026-12-03 10:00:00'),
            new AnswerEvent(3, isCorrect: false, answeredAt: '2026-12-02 10:00:00'),
            new AnswerEvent(3, isCorrect: true, answeredAt: '2026-12-04 10:00:00'),
        ];

        $spots = new WeakSpotFinder()->find($events, DrillRules::DRILL_EXIT_STREAK);

        self::assertSame([2, 3, 1], array_map(static fn (WeakSpot $spot): int => $spot->questionId, $spots));
        self::assertSame('2026-12-02 10:00:00', $spots[1]->lastWrongAt);
    }
}
