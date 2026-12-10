<?php

declare(strict_types=1);

namespace App\Bank;

/**
 * Holds one question as a bank reader gives it, before keys, topics and links are added.
 */
final readonly class SourceQuestion
{
    /**
     * Takes the question values in source form; the bank id makes the key.
     *
     * @param string $category
     * @param string $text
     * @param list<SourceAnswer> $answers
     * @param bool $shuffleAnswers
     * @param string|null $docPath
     * @param string|null $help
     * @param string $sourceId
     * @param TopicAssignment $assignment
     * @param string|null $explanation
     */
    public function __construct(
        public string $category,
        public string $text,
        public array $answers,
        public bool $shuffleAnswers,
        public ?string $docPath,
        public ?string $help,
        public string $sourceId,
        public TopicAssignment $assignment,
        public ?string $explanation = null,
    ) {
    }
}
