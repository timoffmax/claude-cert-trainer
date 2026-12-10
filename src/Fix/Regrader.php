<?php

declare(strict_types=1);

namespace App\Fix;

use App\Entity\Attempt;
use App\Entity\Question;
use App\Entity\QuestionFix;
use App\Quiz\ItemGrader;
use App\Repository\AttemptItemRepository;

/**
 * Grades every graded item of one question again with its current fix and recounts the totals of their attempts.
 * It runs inside the caller's transaction, and the caller flushes.
 */
final readonly class Regrader
{
    /**
     * Takes the item grader and the item repository.
     *
     * @param ItemGrader $itemGrader
     * @param AttemptItemRepository $attemptItemRepository
     */
    public function __construct(
        private ItemGrader $itemGrader,
        private AttemptItemRepository $attemptItemRepository,
    ) {
    }

    /**
     * Regrades the question's items with the fix (null: the bank keys) and returns how many it regraded.
     *
     * @param Question $question
     * @param QuestionFix|null $fix
     *
     * @return int
     */
    public function regrade(Question $question, ?QuestionFix $fix): int
    {
        $result = 0;
        $attempts = [];
        $items = $this->attemptItemRepository->findByQuestion($question);

        foreach ($items as $item) {
            if ($item->isGraded()) {
                $attempt = $item->getAttempt();
                $countsUnanswered = $attempt->countsUnansweredItems();
                $this->itemGrader->grade($item, $fix, countsUnanswered: $countsUnanswered);
                $attemptId = (int)$attempt->getId();
                $attempts[$attemptId] = $attempt;
                ++$result;
            }
        }

        $this->recount($attempts);

        return $result;
    }

    /**
     * Recounts the scored and correct totals of each attempt.
     *
     * @param array<int, Attempt> $attempts
     *
     * @return void
     */
    private function recount(array $attempts): void
    {
        foreach ($attempts as $attempt) {
            $attempt->recountTotals();
        }
    }
}
