<?php

declare(strict_types=1);

namespace App\Fix;

/**
 * Holds the outcome of a fix form: the checked input, or the errors and the values to show the form again with.
 */
final readonly class FixFormResult
{
    /**
     * Takes the input (null on any error), the error messages and the submitted values.
     *
     * @param FixInput|null $input
     * @param list<string> $errors
     * @param array{status: string, correct_keys: list<string>, note: string, doc_url: string} $values
     */
    public function __construct(
        public ?FixInput $input,
        public array $errors,
        public array $values,
    ) {
    }
}
