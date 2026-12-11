<?php

declare(strict_types=1);

namespace App\Quiz;

use App\Entity\AttemptItem;
use App\Entity\QuestionFix;

/**
 * Grades one item against its question and the owner's fix, or against its asked answers after an import changed
 * the answer keys, and stores the grade on the item.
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
        $hasChangedAnswers = $item->hasChangedAnswers();
        $grade = match ($hasChangedAnswers) {
            true => $this->gradeOnAskedAnswers($item, $fix, $countsUnanswered),
            false => $this->gradeOnQuestion($item, $fix, $countsUnanswered),
        };
        $item->grade($grade->isCorrect, $grade->wasScored, $grade->correctKeys);
    }

    /**
     * Grades on the answers the item was asked with, after an import changed them.
     *
     * @param AttemptItem $item
     * @param QuestionFix|null $fix
     * @param bool $countsUnanswered
     *
     * @return Grade
     */
    private function gradeOnAskedAnswers(AttemptItem $item, ?QuestionFix $fix, bool $countsUnanswered): Grade
    {
        $askedCorrectKeys = $item->getAskedCorrectKeys();
        $selectedKeys = $item->getSelectedKeys();

        return $this->scorer->gradeAskedAnswers($askedCorrectKeys, $fix, $selectedKeys, countsUnanswered: $countsUnanswered);
    }

    /**
     * Grades on the question's current answers and the fix.
     *
     * @param AttemptItem $item
     * @param QuestionFix|null $fix
     * @param bool $countsUnanswered
     *
     * @return Grade
     */
    private function gradeOnQuestion(AttemptItem $item, ?QuestionFix $fix, bool $countsUnanswered): Grade
    {
        $question = $item->getQuestion();
        $selectedKeys = $item->getSelectedKeys();

        return $this->scorer->grade($question, $fix, $selectedKeys, countsUnanswered: $countsUnanswered);
    }
}
