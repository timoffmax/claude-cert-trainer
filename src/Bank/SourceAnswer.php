<?php

declare(strict_types=1);

namespace App\Bank;

/**
 * Holds one answer as a bank file gives it: the shown label, the text and the bank's verdict.
 */
final readonly class SourceAnswer
{
    /**
     * Takes the answer values in source form.
     *
     * @param string $label
     * @param string $text
     * @param bool $correct
     */
    public function __construct(
        public string $label,
        public string $text,
        public bool $correct,
    ) {
    }
}
