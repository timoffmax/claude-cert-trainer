<?php

declare(strict_types=1);

namespace App\Quiz;

/**
 * Names how a shown answer ended: picked and right, picked and wrong, a missed correct one, picked with no grade, or none.
 */
enum AnswerMark: string
{
    case PickedCorrect = 'picked-correct';
    case PickedWrong = 'picked-wrong';
    case Missed = 'missed';
    case Picked = 'picked';
    case NotPicked = 'not-picked';

    /**
     * Returns the text the pages show next to the answer; an answer that is neither picked nor correct has none.
     *
     * @return string
     */
    public function label(): string
    {
        return match ($this) {
            self::PickedCorrect => 'Your answer, correct',
            self::PickedWrong => 'Your answer, wrong',
            self::Missed => 'Correct answer, you missed it',
            self::Picked => 'Your answer',
            self::NotPicked => '',
        };
    }

    /**
     * Returns the symbol the pages show before the answer; the label carries its meaning for screen readers.
     *
     * @return string
     */
    public function symbol(): string
    {
        return match ($this) {
            self::PickedCorrect, self::Missed => '✓',
            self::PickedWrong => '✗',
            self::Picked, self::NotPicked => '',
        };
    }
}
