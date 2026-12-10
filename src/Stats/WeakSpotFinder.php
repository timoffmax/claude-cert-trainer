<?php

declare(strict_types=1);

namespace App\Stats;

/**
 * Finds the weak questions in an answer history: a question with a wrong answer stays weak until the exit streak of
 * right answers in a row follows its last wrong one. Pure: the history comes in, the weak spots go out.
 */
final readonly class WeakSpotFinder
{
    /**
     * Returns the weak spots, the most recent last wrong answer first; events of one time keep their given order.
     *
     * @param list<AnswerEvent> $events
     * @param int $exitStreak
     *
     * @return list<WeakSpot>
     */
    public function find(array $events, int $exitStreak): array
    {
        $result = [];
        $histories = $this->historiesByQuestion($events);

        foreach ($histories as $questionId => $history) {
            $spot = $this->spotOf($questionId, $history, $exitStreak);

            if (null !== $spot) {
                $result[] = $spot;
            }
        }

        usort($result, static fn (WeakSpot $left, WeakSpot $right): int => strcmp($right->lastWrongAt, $left->lastWrongAt));

        return $result;
    }

    /**
     * Groups the events by question, each group in answer order.
     *
     * @param list<AnswerEvent> $events
     *
     * @return array<int, list<AnswerEvent>>
     */
    private function historiesByQuestion(array $events): array
    {
        $result = [];
        $ordered = $events;
        usort($ordered, static fn (AnswerEvent $left, AnswerEvent $right): int => strcmp($left->answeredAt, $right->answeredAt));

        foreach ($ordered as $event) {
            $result[$event->questionId][] = $event;
        }

        return $result;
    }

    /**
     * Returns the question's weak spot, or null when it has no wrong answer or the streak since the last one is long
     * enough.
     *
     * @param int $questionId
     * @param list<AnswerEvent> $history
     * @param int $exitStreak
     *
     * @return WeakSpot|null
     */
    private function spotOf(int $questionId, array $history, int $exitStreak): ?WeakSpot
    {
        $result = null;
        $wrongCount = 0;
        $rightStreak = 0;
        $lastWrongAt = null;

        foreach ($history as $event) {
            ++$rightStreak;

            if (false === $event->isCorrect) {
                ++$wrongCount;
                $rightStreak = 0;
                $lastWrongAt = $event->answeredAt;
            }
        }

        if ((null !== $lastWrongAt) && ($rightStreak < $exitStreak)) {
            $result = new WeakSpot($questionId, $wrongCount, $rightStreak, $lastWrongAt);
        }

        return $result;
    }
}
