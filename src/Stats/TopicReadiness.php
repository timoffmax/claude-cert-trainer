<?php

declare(strict_types=1);

namespace App\Stats;

use App\Enum\ExamTopic;
use App\Enum\ReadinessState;

/**
 * Holds one exam topic's readiness estimate: the accuracy over the latest answer of each question, its coverage and
 * its state.
 */
final readonly class TopicReadiness
{
    /**
     * Takes the topic's numbers; the total of the latest accuracy is the number of questions behind it.
     *
     * @param ExamTopic $topic
     * @param Accuracy $latest
     * @param int $poolCount
     * @param int $seenCount
     * @param ReadinessState $state
     */
    public function __construct(
        public ExamTopic $topic,
        public Accuracy $latest,
        public int $poolCount,
        public int $seenCount,
        public ReadinessState $state,
    ) {
    }

    /**
     * Tells whether enough questions stand behind the accuracy for a state.
     *
     * @return bool
     */
    public function hasEnoughData(): bool
    {
        return (ReadinessState::NotEnoughData !== $this->state);
    }
}
