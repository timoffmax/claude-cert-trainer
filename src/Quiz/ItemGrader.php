<?php

declare(strict_types=1);

namespace App\Quiz;

use App\Entity\AttemptItem;
use App\Entity\QuestionFix;

/**
 * Grades one item against its question and the owner's fix, and stores the grade on the item.
 */
final readonly class ItemGrader
{
    /**
     * Takes the scorer.
     *
     * @param Scorer $scorer
     */
    public function __construct(private Scorer $scorer)
    {
    }

    /**
     * Grades the item; countsUnanswered makes an unanswered item wrong (exam runs at their end).
     *
     * @param AttemptItem $item
     * @param QuestionFix|null $fix
     * @param bool $countsUnanswered
     *
     * @return void
     */
    public function grade(AttemptItem $item, ?QuestionFix $fix, bool $countsUnanswered): void
    {
        $question = $item->getQuestion();
        $selectedKeys = $item->getSelectedKeys();
        $grade = $this->scorer->grade($question, $fix, $selectedKeys, countsUnanswered: $countsUnanswered);
        $item->grade($grade->isCorrect, $grade->wasScored, $grade->correctKeys);
    }
}
