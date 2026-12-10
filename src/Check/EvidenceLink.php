<?php

declare(strict_types=1);

namespace App\Check;

/**
 * Holds one evidence link as a page shows it: the kind's name, the URL and the link text.
 */
final readonly class EvidenceLink
{
    /**
     * Takes the shown values.
     *
     * @param string $kind
     * @param string $url
     * @param string $label
     */
    public function __construct(
        public string $kind,
        public string $url,
        public string $label,
    ) {
    }
}
