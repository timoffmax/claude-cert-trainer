<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Filters the questions browser by the current answer check: a wrong or unsure verdict, a low trust, or any of
 * those on a question that has no fix yet.
 */
enum CheckFilter: string
{
    case Wrong = 'wrong';
    case Unsure = 'unsure';
    case LowTrust = 'low-trust';
    case Open = 'open';

    /**
     * Returns the name the filter shows.
     *
     * @return string
     */
    public function label(): string
    {
        $mediumFrom = TrustBand::MEDIUM_FROM;

        return match ($this) {
            self::Wrong => 'Marked answer looks wrong',
            self::Unsure => 'Could not decide',
            self::LowTrust => "Low trust (below {$mediumFrom}%)",
            self::Open => 'Wrong, unsure or low trust, no fix yet',
        };
    }

    /**
     * Returns the verdict this filter asks for, or null when it asks for no single verdict.
     *
     * @return CheckVerdict|null
     */
    public function verdict(): ?CheckVerdict
    {
        return match ($this) {
            self::Wrong => CheckVerdict::Wrong,
            self::Unsure => CheckVerdict::Unsure,
            self::LowTrust, self::Open => null,
        };
    }
}
