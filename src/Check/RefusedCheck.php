<?php

declare(strict_types=1);

namespace App\Check;

/**
 * Names one answer check entry that the import or the validator refused, with the reason.
 */
final readonly class RefusedCheck
{
    /**
     * Takes the entry's key and the reason.
     *
     * @param string $stableKey
     * @param string $reason
     */
    public function __construct(
        public string $stableKey,
        public string $reason,
    ) {
    }
}
