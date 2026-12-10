<?php

declare(strict_types=1);

namespace App\Quiz;

/**
 * Names how an item ended: correct, wrong, not known ("I don't know"), unanswered, or not graded yet.
 */
enum Verdict: string
{
    case Correct = 'correct';
    case Wrong = 'wrong';
    case NotKnown = 'not_known';
    case Unanswered = 'unanswered';
    case NotGraded = 'not_graded';

    /**
     * Tells whether the verdict is a mistake to work on again: wrong, not known or unanswered.
     *
     * @return bool
     */
    public function isMistake(): bool
    {
        return match ($this) {
            self::Wrong, self::NotKnown, self::Unanswered => true,
            self::Correct, self::NotGraded => false,
        };
    }

    /**
     * Returns the name the pages show.
     *
     * @return string
     */
    public function label(): string
    {
        return match ($this) {
            self::Correct => 'Correct',
            self::Wrong => 'Wrong',
            self::NotKnown => 'Not known',
            self::Unanswered => 'Not answered',
            self::NotGraded => 'Not graded',
        };
    }

    /**
     * Returns the symbol the verdict banner shows before the name; the name carries its meaning for screen readers.
     *
     * @return string
     */
    public function symbol(): string
    {
        return match ($this) {
            self::Correct => '✓',
            self::Wrong => '✗',
            self::NotKnown => '?',
            self::Unanswered => '–',
            self::NotGraded => '',
        };
    }
}
