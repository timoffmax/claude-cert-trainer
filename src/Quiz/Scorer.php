<?php

declare(strict_types=1);

namespace App\Quiz;

use App\Entity\Question;
use App\Entity\QuestionFix;
use App\Enum\FixStatus;

/**
 * Grades an answer all or nothing on the exact key set; the owner's fix can override the keys or stop the scoring.
 * A stale fix (the question changed upstream) is not applied: the bank keys grade, and the item is not scored.
 * An item whose answer keys an import changed grades on the answers it was asked with (AttemptItem::hasChangedAnswers).
 */
final readonly class Scorer
{
    /**
     * Grades the selected keys; null means unanswered, which is wrong only when the run counts unanswered items.
     *
     * @param Question $question
     * @param QuestionFix|null $fix
     * @param list<string>|null $selectedKeys
     * @param bool $countsUnanswered
     *
     * @return Grade
     */
    public function grade(Question $question, ?QuestionFix $fix, ?array $selectedKeys, bool $countsUnanswered): Grade
    {
        $usableFix = $this->usableFix($fix);
        $correctKeys = $this->correctKeys($question, $usableFix);
        $isScoredQuestion = $this->isScoredQuestion($fix);

        return $this->gradeKeys($correctKeys, $isScoredQuestion, $selectedKeys, $countsUnanswered);
    }

    /**
     * Grades on the correct keys of the asked answers; a fix of the changed question does not apply, so any fix stops
     * the scoring until the owner removes it.
     *
     * @param list<string> $askedCorrectKeys
     * @param QuestionFix|null $fix
     * @param list<string>|null $selectedKeys
     * @param bool $countsUnanswered
     *
     * @return Grade
     */
    public function gradeAskedAnswers(array $askedCorrectKeys, ?QuestionFix $fix, ?array $selectedKeys, bool $countsUnanswered): Grade
    {
        $isScoredQuestion = (null === $fix);

        return $this->gradeKeys($askedCorrectKeys, $isScoredQuestion, $selectedKeys, $countsUnanswered);
    }

    /**
     * Returns the fix when it still matches the question's content, else null.
     *
     * @param QuestionFix|null $fix
     *
     * @return QuestionFix|null
     */
    private function usableFix(?QuestionFix $fix): ?QuestionFix
    {
        $result = $fix;

        if ((null !== $fix) && $fix->isStale()) {
            $result = null;
        }

        return $result;
    }

    /**
     * Tells whether the item counts: no fix, or a current override; a stale fix waits for the owner's review.
     *
     * @param QuestionFix|null $fix
     *
     * @return bool
     */
    private function isScoredQuestion(?QuestionFix $fix): bool
    {
        $result = (null === $fix);

        if (null !== $fix) {
            $result = $fix->replacesBankAnswers();
        }

        return $result;
    }

    /**
     * Returns the owner's keys for an overridden question, else the keys the bank marks correct.
     *
     * @param Question $question
     * @param QuestionFix|null $fix
     *
     * @return list<string>
     */
    private function correctKeys(Question $question, ?QuestionFix $fix): array
    {
        $isOverridden = ((null !== $fix) && (FixStatus::Overridden === $fix->getStatus()));

        return match ($isOverridden) {
            true => $fix->getCorrectKeys(),
            false => $question->getCorrectKeys(),
        };
    }

    /**
     * Grades the selected keys against the correct keys; null means unanswered.
     *
     * @param list<string> $correctKeys
     * @param bool $isScoredQuestion
     * @param list<string>|null $selectedKeys
     * @param bool $countsUnanswered
     *
     * @return Grade
     */
    private function gradeKeys(array $correctKeys, bool $isScoredQuestion, ?array $selectedKeys, bool $countsUnanswered): Grade
    {
        $result = new Grade(isCorrect: null, wasScored: false, correctKeys: $correctKeys);

        if (null !== $selectedKeys) {
            $isCorrect = $this->isExactMatch($selectedKeys, $correctKeys);
            $result = new Grade($isCorrect, $isScoredQuestion, $correctKeys);
        }

        if ((null === $selectedKeys) && $countsUnanswered) {
            $result = new Grade(isCorrect: false, wasScored: $isScoredQuestion, correctKeys: $correctKeys);
        }

        return $result;
    }

    /**
     * Tells whether both key sets hold the same keys, in any order; keys sort as strings, since a hex key may look numeric.
     *
     * @param list<string> $selectedKeys
     * @param list<string> $correctKeys
     *
     * @return bool
     */
    private function isExactMatch(array $selectedKeys, array $correctKeys): bool
    {
        $selected = array_values(array_unique($selectedKeys));
        $correct = array_values(array_unique($correctKeys));
        sort($selected, SORT_STRING);
        sort($correct, SORT_STRING);

        return ($selected === $correct);
    }
}
