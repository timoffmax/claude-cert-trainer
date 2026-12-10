<?php

declare(strict_types=1);

namespace App\Check;

use App\Entity\QuestionCheck;
use App\Enum\TrustBand;
use App\Quiz\ExplanationFormatter;

/**
 * Builds the view of a question's answer check: the trust band, the explanation paragraphs, the evidence links and
 * the suggested answers as letters of the page (none when a suggested key is no answer of the page).
 */
final readonly class CheckPresenter
{
    private const int SINGLE_ANSWER = 1;

    /**
     * Takes the formatter that splits the explanation into plain and code segments, and the evidence URL rules.
     *
     * @param ExplanationFormatter $explanationFormatter
     * @param EvidenceUrlRules $evidenceUrlRules
     */
    public function __construct(
        private ExplanationFormatter $explanationFormatter = new ExplanationFormatter(),
        private EvidenceUrlRules $evidenceUrlRules = new EvidenceUrlRules(),
    ) {
    }

    /**
     * Returns the view of the check, or null without one.
     *
     * @param QuestionCheck|null $check
     * @param array<string, string> $lettersByKey the letter each answer key has on this page
     * @param bool $isAboutBankAnswers true when the owner's fix replaced the bank's answers
     *
     * @return CheckView|null
     */
    public function present(?QuestionCheck $check, array $lettersByKey, bool $isAboutBankAnswers): ?CheckView
    {
        $result = null;

        if (null !== $check) {
            $trust = $check->getTrust();
            $band = TrustBand::fromTrust($trust);
            $explanationText = $check->getExplanation();
            $explanation = $this->explanationFormatter->format($explanationText);
            $evidence = $this->evidenceLinks($check);
            $suggestedKeys = $check->getSuggestedKeys();
            $shownKeys = array_keys($lettersByKey);
            $unshownKeys = array_diff($suggestedKeys, $shownKeys);
            $hasUnshownSuggestions = ([] !== $unshownKeys);
            $suggestedLetters = $hasUnshownSuggestions ? [] : $this->suggestedLetters($suggestedKeys, $lettersByKey);
            $question = $check->getQuestion();
            $correctKeys = $question->getCorrectKeys();
            $hasSeveralMarked = (self::SINGLE_ANSWER < count($correctKeys));
            $isStale = $check->isStale();
            $checked = $check->getChecked();
            $verdict = $check->getVerdict();
            $result = new CheckView(
                $isStale,
                $checked,
                $trust,
                $band,
                $verdict,
                $hasSeveralMarked,
                $explanation,
                $evidence,
                $suggestedLetters,
                $hasUnshownSuggestions,
                $isAboutBankAnswers,
            );
        }

        return $result;
    }

    /**
     * Returns the evidence links whose URL is still an allowed https link.
     *
     * @param QuestionCheck $check
     *
     * @return list<EvidenceLink>
     */
    private function evidenceLinks(QuestionCheck $check): array
    {
        $result = [];
        $evidenceList = $check->getEvidence();

        foreach ($evidenceList as $evidence) {
            $isAllowed = $this->evidenceUrlRules->isAllowed($evidence->url);

            if (true === $isAllowed) {
                $kindLabel = $evidence->kind->label();
                $result[] = new EvidenceLink($kindLabel, $evidence->url, $evidence->label);
            }
        }

        return $result;
    }

    /**
     * Returns the page letters of the suggested answers in letter order; a key the page does not show is left out.
     *
     * @param list<string> $suggestedKeys
     * @param array<string, string> $lettersByKey
     *
     * @return list<string>
     */
    private function suggestedLetters(array $suggestedKeys, array $lettersByKey): array
    {
        $result = [];

        foreach ($suggestedKeys as $key) {
            $letter = $lettersByKey[$key] ?? null;

            if (null !== $letter) {
                $result[] = $letter;
            }
        }

        sort($result, SORT_STRING);

        return $result;
    }
}
