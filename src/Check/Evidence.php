<?php

declare(strict_types=1);

namespace App\Check;

use App\Enum\EvidenceKind;

/**
 * Holds one source an answer check cites: its kind, its https URL and the text of its link.
 */
final readonly class Evidence
{
    public const string KEY_KIND = 'kind';

    public const string KEY_URL = 'url';

    public const string KEY_LABEL = 'label';

    /**
     * Takes the checked evidence values.
     *
     * @param EvidenceKind $kind
     * @param string $url
     * @param string $label
     */
    public function __construct(
        public EvidenceKind $kind,
        public string $url,
        public string $label,
    ) {
    }

    /**
     * Returns the evidence as the question_check row stores it.
     *
     * @return array{kind: string, url: string, label: string}
     */
    public function toArray(): array
    {
        return [self::KEY_KIND => $this->kind->value, self::KEY_URL => $this->url, self::KEY_LABEL => $this->label];
    }
}
