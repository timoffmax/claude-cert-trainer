<?php

declare(strict_types=1);

namespace App\Bank;

use App\Enum\Bank;
use App\Enum\ExamTopic;
use App\Enum\Relevance;

/**
 * Holds one question row as the import builds it from a bank file, keys and hashes included.
 */
final readonly class ImportedQuestion
{
    /**
     * Takes the finished row values; answers are in source order.
     *
     * @param string $stableKey
     * @param Bank $bank
     * @param string $category
     * @param ExamTopic $examTopic
     * @param Relevance $relevance
     * @param string $text
     * @param list<array{key: string, label: string, text: string, correct: bool}> $answers
     * @param bool $shuffleAnswers
     * @param string|null $docPath
     * @param string|null $docUrl
     * @param string|null $help
     * @param string $contentHash
     * @param string|null $explanation
     */
    public function __construct(
        public string $stableKey,
        public Bank $bank,
        public string $category,
        public ExamTopic $examTopic,
        public Relevance $relevance,
        public string $text,
        public array $answers,
        public bool $shuffleAnswers,
        public ?string $docPath,
        public ?string $docUrl,
        public ?string $help,
        public string $contentHash,
        public ?string $explanation = null,
    ) {
    }
}
