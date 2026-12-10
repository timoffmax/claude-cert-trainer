<?php

declare(strict_types=1);

namespace App\Check;

use App\Enum\CheckVerdict;

/**
 * Holds one checked entry of an answer check file: what was checked (the question's content hash) and the outcome.
 */
final readonly class CheckEntry
{
    /**
     * Takes the checked entry values.
     *
     * @param string $stableKey
     * @param string $contentHash the question content hash the check was made for
     * @param int $trust 0-100: how sure the check is that the bank's marked answer set is exactly right
     * @param CheckVerdict $verdict
     * @param list<string> $suggestedKeys the right answer keys, only for a wrong verdict with a clear right set
     * @param string $explanation
     * @param list<Evidence> $evidence
     * @param string $checked the "YYYY-MM-DD" date of the check
     */
    public function __construct(
        public string $stableKey,
        public string $contentHash,
        public int $trust,
        public CheckVerdict $verdict,
        public array $suggestedKeys,
        public string $explanation,
        public array $evidence,
        public string $checked,
    ) {
    }
}
