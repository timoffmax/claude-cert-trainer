<?php

declare(strict_types=1);

namespace App\Check;

use App\Enum\CheckVerdict;
use App\Enum\TrustBand;
use App\Quiz\TextSegment;

/**
 * Holds what a page shows of a question's answer check; an outdated check shows only its note.
 */
final readonly class CheckView
{
    /**
     * Takes the shown values.
     *
     * @param bool $isStale true when the question changed since the check
     * @param string $checked the "YYYY-MM-DD" date of the check
     * @param int $trust
     * @param TrustBand $band
     * @param CheckVerdict $verdict
     * @param bool $hasSeveralMarked true when the bank marks more than one answer correct
     * @param list<list<TextSegment>> $explanation
     * @param list<EvidenceLink> $evidence
     * @param list<string> $suggestedLetters the letters of the suggested answers, as this page shows them
     * @param bool $hasUnshownSuggestions true when a suggested key is no answer this page shows (no letters then)
     * @param bool $isAboutBankAnswers true when the owner's fix replaced the bank's answers the check is about
     */
    public function __construct(
        public bool $isStale,
        public string $checked,
        public int $trust,
        public TrustBand $band,
        public CheckVerdict $verdict,
        public bool $hasSeveralMarked,
        public array $explanation,
        public array $evidence,
        public array $suggestedLetters,
        public bool $hasUnshownSuggestions,
        public bool $isAboutBankAnswers,
    ) {
    }

    /**
     * Tells whether the page warns that the bank's marked answer looks wrong.
     *
     * @return bool
     */
    public function isWrong(): bool
    {
        return (CheckVerdict::Wrong === $this->verdict);
    }

    /**
     * Tells whether the check could not decide.
     *
     * @return bool
     */
    public function isUnsure(): bool
    {
        return (CheckVerdict::Unsure === $this->verdict);
    }
}
