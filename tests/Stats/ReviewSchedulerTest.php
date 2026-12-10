<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Stats\AnswerEvent;
use App\Stats\ReviewItem;
use App\Stats\ReviewRules;
use App\Stats\ReviewSchedule;
use App\Stats\ReviewScheduler;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReviewSchedulerTest extends TestCase
{
    private const int QUESTION = 7;

    private const string NOW = '2026-12-20 12:00:00';

    /**
     * @return iterable<string, array{list<bool>, array{int, string, int}}>
     */
    public static function histories(): iterable
    {
        yield 'a first wrong answer enters the first box' => [[false], [1, '2026-12-02', 1]];
        yield 'a first right answer moves to the second box' => [[true], [2, '2026-12-04', 0]];
        yield 'each right answer moves one box up' => [[true, true, true], [4, '2026-12-19', 0]];
        yield 'the top box is reached' => [[true, true, true, true], [5, '2027-01-08', 0]];
        yield 'the top box keeps a right answer with the longest interval' => [[true, true, true, true, true, true], [5, '2027-01-10', 0]];
        yield 'a wrong answer returns to the first box' => [[true, true, true, false], [1, '2026-12-05', 1]];
        yield 'the climb starts again after a lapse' => [[false, true, false, true, true], [3, '2026-12-12', 2]];
    }

    /**
     * @param list<bool> $verdicts one answer per day from 1 December
     * @param array{int, string, int} $expected the box, the due day and the lapses
     */
    #[DataProvider('histories')]
    public function testQuestionClimbsTheLadderAndFallsBackOnAWrongAnswer(array $verdicts, array $expected): void
    {
        $events = [];

        foreach ($verdicts as $index => $isCorrect) {
            $events[] = new AnswerEvent(self::QUESTION, $isCorrect, sprintf('2026-12-0%d 10:00:00', $index + 1));
        }

        $items = $this->scheduleOf($events)->items;

        self::assertCount(1, $items);
        self::assertSame($expected, [$items[0]->box, $items[0]->dueAt->format('Y-m-d'), $items[0]->lapses]);
        self::assertSame(self::QUESTION, $items[0]->questionId);
    }

    public function testOnlyTheFirstAnswerOfADayMovesTheQuestion(): void
    {
        $events = [
            new AnswerEvent(self::QUESTION, isCorrect: true, answeredAt: '2026-12-01 09:00:00'),
            new AnswerEvent(self::QUESTION, isCorrect: true, answeredAt: '2026-12-01 09:05:00'),
            new AnswerEvent(self::QUESTION, isCorrect: false, answeredAt: '2026-12-01 18:00:00'),
            new AnswerEvent(self::QUESTION, isCorrect: true, answeredAt: '2026-12-02 09:00:00'),
        ];

        $item = $this->scheduleOf($events)->items[0];

        self::assertSame([3, '2026-12-09', 0], [$item->box, $item->dueAt->format('Y-m-d'), $item->lapses]);
    }

    public function testDayIsTheLocalDayAndTheDueTimeIsItsLocalMidnightInUtc(): void
    {
        $events = [
            new AnswerEvent(self::QUESTION, isCorrect: true, answeredAt: '2026-12-01 21:30:00'),
            new AnswerEvent(self::QUESTION, isCorrect: true, answeredAt: '2026-12-01 22:30:00'),
        ];

        $helsinki = $this->scheduleOf($events, 'Europe/Helsinki')->items[0];
        $utc = $this->scheduleOf($events)->items[0];

        self::assertSame([3, '2026-12-08 22:00:00'], [$helsinki->box, $helsinki->dueAt->format('Y-m-d H:i:s')]);
        self::assertSame([2, '2026-12-04 00:00:00'], [$utc->box, $utc->dueAt->format('Y-m-d H:i:s')]);
        self::assertSame('UTC', $helsinki->dueAt->getTimezone()->getName());
    }

    public function testEventsCountInAnswerOrderWhateverTheGivenOrder(): void
    {
        $events = [
            new AnswerEvent(self::QUESTION, isCorrect: false, answeredAt: '2026-12-02 10:00:00'),
            new AnswerEvent(self::QUESTION, isCorrect: true, answeredAt: '2026-12-01 10:00:00'),
        ];

        self::assertSame(1, $this->scheduleOf($events)->items[0]->box);
    }

    public function testItemsComeEarliestDueFirstThenByLapsesThenById(): void
    {
        $events = [
            new AnswerEvent(1, isCorrect: true, answeredAt: '2026-12-01 10:00:00'),
            new AnswerEvent(2, isCorrect: false, answeredAt: '2026-12-01 10:00:00'),
            new AnswerEvent(3, isCorrect: false, answeredAt: '2026-11-30 10:00:00'),
            new AnswerEvent(3, isCorrect: false, answeredAt: '2026-12-01 10:00:00'),
            new AnswerEvent(4, isCorrect: false, answeredAt: '2026-12-01 10:00:00'),
            new AnswerEvent(5, isCorrect: false, answeredAt: '2026-11-20 10:00:00'),
        ];

        $ids = $this->scheduleOf($events)->questionIds();

        self::assertSame([5, 3, 2, 4, 1], $ids);
    }

    public function testScheduleCountsTheDueTheUpcomingAndTheBoxes(): void
    {
        $events = [
            new AnswerEvent(1, isCorrect: false, answeredAt: '2026-12-19 10:00:00'),
            new AnswerEvent(2, isCorrect: false, answeredAt: '2026-12-20 10:00:00'),
            new AnswerEvent(3, isCorrect: true, answeredAt: '2026-12-20 10:00:00'),
            new AnswerEvent(4, isCorrect: true, answeredAt: '2026-12-01 10:00:00'),
            new AnswerEvent(5, isCorrect: true, answeredAt: '2026-12-19 10:00:00'),
            new AnswerEvent(5, isCorrect: true, answeredAt: '2026-12-20 10:00:00'),
            new AnswerEvent(6, isCorrect: true, answeredAt: '2026-12-18 10:00:00'),
            new AnswerEvent(6, isCorrect: true, answeredAt: '2026-12-19 10:00:00'),
            new AnswerEvent(6, isCorrect: true, answeredAt: '2026-12-20 10:00:00'),
        ];

        $schedule = $this->scheduleOf($events);

        self::assertSame([4, 1], array_map(static fn (ReviewItem $item): int => $item->questionId, $schedule->dueItems()));
        self::assertSame(3, $schedule->upcomingCount(ReviewRules::UPCOMING_DAYS));
        self::assertSame(1, $schedule->upcomingCount(1));
        self::assertSame([1 => 2, 2 => 2, 3 => 1, 4 => 1, 5 => 0], $schedule->boxCounts());
    }

    public function testQuestionIsDueFromTheStartOfItsDueDay(): void
    {
        $events = [new AnswerEvent(self::QUESTION, isCorrect: false, answeredAt: '2026-12-19 23:59:00')];

        $before = $this->scheduleOf($events, now: '2026-12-19 23:59:59');
        $after = $this->scheduleOf($events, now: '2026-12-20 00:00:00');

        self::assertSame([0, 1], [count($before->dueItems()), count($after->dueItems())]);
    }

    public function testKeepingDropsTheOtherQuestionsAndKeepsTheOrder(): void
    {
        $events = [
            new AnswerEvent(1, isCorrect: false, answeredAt: '2026-12-03 10:00:00'),
            new AnswerEvent(2, isCorrect: false, answeredAt: '2026-12-02 10:00:00'),
            new AnswerEvent(3, isCorrect: false, answeredAt: '2026-12-01 10:00:00'),
        ];

        $kept = $this->scheduleOf($events)->keeping([1, 3, 9]);

        self::assertSame([3, 1], $kept->questionIds());
        self::assertSame([], $this->scheduleOf([])->keeping([1])->questionIds());
    }

    /**
     * @param list<AnswerEvent> $events
     */
    private function scheduleOf(array $events, string $timezone = 'UTC', string $now = self::NOW): ReviewSchedule
    {
        return new ReviewScheduler($timezone)->schedule($events, new DateTimeImmutable($now, new DateTimeZone('UTC')));
    }
}
