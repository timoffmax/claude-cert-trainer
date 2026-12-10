<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Groups an answer check's trust (0-100) into the high, medium and low bands that colour its meter.
 */
enum TrustBand: string
{
    case High = 'high';
    case Medium = 'medium';
    case Low = 'low';

    public const int HIGH_FROM = 80;

    public const int MEDIUM_FROM = 50;

    /**
     * Returns the band of a trust value.
     *
     * @param int $trust
     *
     * @return self
     */
    public static function fromTrust(int $trust): self
    {
        return match (true) {
            (self::HIGH_FROM <= $trust) => self::High,
            (self::MEDIUM_FROM <= $trust) => self::Medium,
            default => self::Low,
        };
    }

    /**
     * Returns the text that names the band next to its colour.
     *
     * @return string
     */
    public function label(): string
    {
        return match ($this) {
            self::High => 'High confidence',
            self::Medium => 'Medium confidence',
            self::Low => 'Low confidence',
        };
    }
}
