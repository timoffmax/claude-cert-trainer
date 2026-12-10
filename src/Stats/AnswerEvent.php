<?php

declare(strict_types=1);

namespace App\Stats;

use App\Enum\ExamTopic;

/**
 * Holds one scored, answered item of a closed attempt: its question, its verdict, when it was answered (UTC), the
 * question's exam topic and whether the question is retired now.
 */
final readonly class AnswerEvent
{
    /**
     * Takes the item's values.
     *
     * @param int $questionId
     * @param bool $isCorrect
     * @param string $answeredAt
     * @param ExamTopic|null $topic null where the rule that reads the event needs no topic
     * @param bool $isRetired
     */
    public function __construct(
        public int $questionId,
        public bool $isCorrect,
        public string $answeredAt,
        public ?ExamTopic $topic = null,
        public bool $isRetired = false,
    ) {
    }
}
