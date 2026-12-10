<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Names the source an answer check cites; the one kind is a documentation page on an allowed host.
 */
enum EvidenceKind: string
{
    case Docs = 'docs';

    /**
     * Tells whether the source is a documentation page, which fits the doc link of a fix.
     *
     * @return bool
     */
    public function isDocs(): bool
    {
        return match ($this) {
            self::Docs => true,
        };
    }

    /**
     * Returns the name the pages show before the evidence link.
     *
     * @return string
     */
    public function label(): string
    {
        return match ($this) {
            self::Docs => 'Docs',
        };
    }
}
