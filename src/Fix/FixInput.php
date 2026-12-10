<?php

declare(strict_types=1);

namespace App\Fix;

use App\Enum\FixStatus;

/**
 * Holds a checked fix from the form: a status (null removes the fix), the owner's correct keys, a note and a doc link.
 */
final readonly class FixInput
{
    /**
     * Takes the checked values; the correct keys are empty unless the status is overridden.
     *
     * @param FixStatus|null $status
     * @param list<string> $correctKeys
     * @param string|null $note
     * @param string|null $docUrl
     */
    public function __construct(
        public ?FixStatus $status,
        public array $correctKeys,
        public ?string $note,
        public ?string $docUrl,
    ) {
    }
}
