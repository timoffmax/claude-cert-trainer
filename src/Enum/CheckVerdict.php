<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Says what an answer check concluded about the bank's marked answer set: right, wrong, or not sure.
 */
enum CheckVerdict: string
{
    case Correct = 'correct';
    case Wrong = 'wrong';
    case Unsure = 'unsure';

    /**
     * Returns the short name the questions list shows.
     *
     * @return string
     */
    public function label(): string
    {
        return match ($this) {
            self::Correct => 'looks right',
            self::Wrong => 'looks wrong',
            self::Unsure => 'undecided',
        };
    }

    /**
     * Tells whether the check flags the bank's marked answer at this trust: no "correct" verdict, or a low trust.
     *
     * @param int $trust
     *
     * @return bool
     */
    public function flagsAnswerAt(int $trust): bool
    {
        $isLowTrust = (TrustBand::Low === TrustBand::fromTrust($trust));

        return $isLowTrust || (self::Correct !== $this);
    }
}
