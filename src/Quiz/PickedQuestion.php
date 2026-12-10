<?php

declare(strict_types=1);

namespace App\Quiz;

/**
 * Holds one picked question and the order its answers are shown in.
 */
final readonly class PickedQuestion
{
    /**
     * Takes the question id and the shown answer keys.
     *
     * @param int $questionId
     * @param list<string> $answerOrder
     */
    public function __construct(
        public int $questionId,
        public array $answerOrder,
    ) {
    }
}
