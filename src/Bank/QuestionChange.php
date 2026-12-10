<?php

declare(strict_types=1);

namespace App\Bank;

use App\Entity\Question;

/**
 * Holds one planned row change: its kind, the imported values (none for a retirement) and the stored row (none for
 * an insert).
 */
final readonly class QuestionChange
{
    /**
     * Takes the planned change.
     *
     * @param ChangeKind $kind
     * @param ImportedQuestion|null $imported
     * @param Question|null $existing
     */
    public function __construct(
        public ChangeKind $kind,
        public ?ImportedQuestion $imported,
        public ?Question $existing,
    ) {
    }
}
