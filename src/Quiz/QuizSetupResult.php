<?php

declare(strict_types=1);

namespace App\Quiz;

/**
 * Holds the outcome of a setup form: the checked setup, or the errors and the values to show the form again with.
 */
final readonly class QuizSetupResult
{
    /**
     * Takes the setup (null on any error), the error messages by field (QuizSetupParser::FIELD_*) and the values.
     *
     * @param QuizSetup|null $setup
     * @param array<string, list<string>> $errors
     * @param array{mode: string, length: string, skip_doubted: string, topics: list<string>} $values
     */
    public function __construct(
        public ?QuizSetup $setup,
        public array $errors,
        public array $values,
    ) {
    }

    /**
     * Returns every error message in the order the parser found them.
     *
     * @return list<string>
     */
    public function messages(): array
    {
        $lists = array_values($this->errors);
        $result = array_merge([], ...$lists);

        return $result;
    }
}
