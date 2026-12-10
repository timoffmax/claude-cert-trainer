<?php

declare(strict_types=1);

namespace App\Stats;

use App\Enum\Certification;
use App\Enum\ReadinessState;

/**
 * Holds the progress numbers of one user in one certification that the dashboard shows and that decide its next step.
 */
final readonly class DashboardSummary
{
    private const int FIRST_OFFSET = 0;

    /**
     * Takes the numbers; the topics are every exam topic of the certification in exam order.
     *
     * @param Certification $certification
     * @param Accuracy $overall every scored answer
     * @param Accuracy $recent the scored answers of the last 30 days
     * @param ExamScore|null $lastExam the newest closed timed exam
     * @param int $seenCount
     * @param int $poolCount
     * @param int $weakCount
     * @param int $dueCount
     * @param list<TopicReadiness> $topics
     */
    public function __construct(
        public Certification $certification,
        public Accuracy $overall,
        public Accuracy $recent,
        public ?ExamScore $lastExam,
        public int $seenCount,
        public int $poolCount,
        public int $weakCount,
        public int $dueCount,
        public array $topics,
    ) {
    }

    /**
     * Tells whether the user has any scored answer of a closed attempt.
     *
     * @return bool
     */
    public function hasScoredAnswer(): bool
    {
        return (0 < $this->overall->total);
    }

    /**
     * Returns the topics that have enough data for a state, the lowest latest-answer accuracy first (then exam order),
     * cut to the limit.
     *
     * @param int $limit
     *
     * @return list<TopicReadiness>
     */
    public function weakestTopics(int $limit): array
    {
        $rated = $this->ratedTopics();
        $comparator = $this->compareByLatest(...);
        usort($rated, $comparator);

        return array_slice($rated, self::FIRST_OFFSET, $limit);
    }

    /**
     * Tells whether at least one topic has enough data and every such topic is ready.
     *
     * @return bool
     */
    public function isEveryRatedTopicReady(): bool
    {
        $rated = $this->ratedTopics();
        $result = ([] !== $rated);

        foreach ($rated as $topic) {
            $result = $result && (ReadinessState::Ready === $topic->state);
        }

        return $result;
    }

    /**
     * Returns the topics that have enough data for a state, in exam order.
     *
     * @return list<TopicReadiness>
     */
    private function ratedTopics(): array
    {
        $result = [];

        foreach ($this->topics as $topic) {
            if ($topic->hasEnoughData()) {
                $result[] = $topic;
            }
        }

        return $result;
    }

    /**
     * Orders two topics by their latest-answer accuracy, the lower first.
     *
     * @param TopicReadiness $left
     * @param TopicReadiness $right
     *
     * @return int
     */
    private function compareByLatest(TopicReadiness $left, TopicReadiness $right): int
    {
        $leftPercent = $left->latest->percent();
        $rightPercent = $right->latest->percent();

        return $leftPercent <=> $rightPercent;
    }
}
