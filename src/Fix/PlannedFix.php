<?php

declare(strict_types=1);

namespace App\Fix;

use App\Entity\Question;
use App\Entity\QuestionFix;
use App\Enum\FixStatus;

/**
 * Holds one fix the import writes: its question, the stored fix it replaces (null: a new one), the file entry, the
 * correct keys its answer texts resolved to, the status and note it stores and the remarks for the report.
 */
final readonly class PlannedFix
{
    /**
     * Takes the planned write.
     *
     * @param Question $question
     * @param QuestionFix|null $existing
     * @param FixFileEntry $entry
     * @param list<string> $correctKeys
     * @param FixStatus $status
     * @param string|null $note
     * @param list<string> $remarks
     */
    public function __construct(
        public Question $question,
        public ?QuestionFix $existing,
        public FixFileEntry $entry,
        public array $correctKeys,
        public FixStatus $status,
        public ?string $note,
        public array $remarks,
    ) {
    }
}
