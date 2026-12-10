<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Names how one exam topic stands against the unofficial pass line, by the latest answer of each of its questions.
 */
enum ReadinessState: string
{
    case NotEnoughData = 'no-data';
    case AtRisk = 'at-risk';
    case Borderline = 'borderline';
    case Ready = 'ready';

    /**
     * Returns the text the pages show next to the state's colour.
     *
     * @return string
     */
    public function label(): string
    {
        return match ($this) {
            self::NotEnoughData => 'Not enough data',
            self::AtRisk => 'At risk',
            self::Borderline => 'Borderline',
            self::Ready => 'Ready',
        };
    }
}
