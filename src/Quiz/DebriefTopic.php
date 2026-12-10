<?php

declare(strict_types=1);

namespace App\Quiz;

use App\Enum\ExamTopic;
use App\Stats\Accuracy;

/**
 * Holds the score of one exam topic in one attempt: the correct answers among its scored items.
 */
final readonly class DebriefTopic
{
    /**
     * Takes the topic and its accuracy in the attempt.
     *
     * @param ExamTopic $topic
     * @param Accuracy $accuracy
     */
    public function __construct(
        public ExamTopic $topic,
        public Accuracy $accuracy,
    ) {
    }

    /**
     * Returns the count of scored items of the topic that were not correct.
     *
     * @return int
     */
    public function mistakeCount(): int
    {
        return $this->accuracy->total - $this->accuracy->correct;
    }
}
