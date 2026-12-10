<?php

declare(strict_types=1);

namespace App\Fix;

use App\Check\EvidenceUrlRules;
use App\Entity\Question;
use App\Entity\QuestionCheck;
use App\Entity\QuestionFix;
use App\Enum\FixStatus;
use App\Support\InputText;
use Symfony\Component\HttpFoundation\InputBag;

/**
 * Checks the posted fix form: a known status, at least one of the question's answers for an override, a note and an
 * http(s) doc link within their length limits.
 */
final readonly class FixFormParser
{
    public const string FIELD_STATUS = 'status';

    public const string FIELD_CORRECT_KEYS = 'correct_keys';

    public const string FIELD_NOTE = 'note';

    public const string FIELD_DOC_URL = 'doc_url';

    /** The status choice that removes the fix. */
    public const string STATUS_NONE = 'none';

    public const int NOTE_MAX_LENGTH = 2000;

    private const string ERROR_STATUS = 'Choose what the fix does.';

    private const string ERROR_NO_KEYS = 'Tick at least one correct answer for an override.';

    private const string ERROR_UNKNOWN_KEY = 'A ticked answer does not belong to this question.';

    /**
     * Takes the rules that tell an allowed evidence URL.
     *
     * @param EvidenceUrlRules $evidenceUrlRules
     */
    public function __construct(
        private EvidenceUrlRules $evidenceUrlRules = new EvidenceUrlRules(),
    ) {
    }

    /**
     * Returns the form values of the question's current fix, or of no fix with the bank's correct answers ticked.
     *
     * @param Question $question
     * @param QuestionFix|null $fix
     *
     * @return array{status: string, correct_keys: list<string>, note: string, doc_url: string}
     */
    public function defaults(Question $question, ?QuestionFix $fix): array
    {
        $isOverridden = (FixStatus::Overridden === $fix?->getStatus());
        $correctKeys = match ($isOverridden) {
            true => $fix->getCorrectKeys(),
            false => $question->getCorrectKeys(),
        };

        return [
            self::FIELD_STATUS => $fix?->getStatus()->value ?? self::STATUS_NONE,
            self::FIELD_CORRECT_KEYS => $correctKeys,
            self::FIELD_NOTE => $fix?->getNote() ?? '',
            self::FIELD_DOC_URL => $fix?->getDocUrl() ?? '',
        ];
    }

    /**
     * Returns the form values the answer check proposes: an override with the check's suggested answers, or without
     * usable ones the fix's status (Disputed without a fix); a fix without a doc link gets the check's first docs link.
     *
     * @param Question $question
     * @param QuestionFix|null $fix
     * @param QuestionCheck $check
     *
     * @return array{status: string, correct_keys: list<string>, note: string, doc_url: string}
     */
    public function fromCheck(Question $question, ?QuestionFix $fix, QuestionCheck $check): array
    {
        $result = $this->defaults($question, $fix);
        $suggestedKeys = $check->getSuggestedKeys();
        $isUsable = ([] !== $suggestedKeys) && (false === $this->hasUnknownKey($suggestedKeys, $question));
        $statusWithoutKeys = $fix?->getStatus() ?? FixStatus::Disputed;
        $result[self::FIELD_STATUS] = $statusWithoutKeys->value;

        if ($isUsable) {
            $result[self::FIELD_STATUS] = FixStatus::Overridden->value;
            $result[self::FIELD_CORRECT_KEYS] = $suggestedKeys;
        }

        if ('' === $result[self::FIELD_DOC_URL]) {
            $result[self::FIELD_DOC_URL] = $this->firstDocsUrl($check);
        }

        return $result;
    }

    /**
     * Tells whether the check's proposal differs from the form values of the saved fix (the order of the answers aside).
     *
     * @param Question $question
     * @param QuestionFix|null $fix
     * @param QuestionCheck $check
     *
     * @return bool
     */
    public function proposesChange(Question $question, ?QuestionFix $fix, QuestionCheck $check): bool
    {
        $saved = $this->defaults($question, $fix);
        $proposed = $this->fromCheck($question, $fix, $check);
        sort($saved[self::FIELD_CORRECT_KEYS], SORT_STRING);
        sort($proposed[self::FIELD_CORRECT_KEYS], SORT_STRING);

        return ($saved !== $proposed);
    }

    /**
     * Returns the checked input, or every error with the submitted values.
     *
     * @param InputBag<string> $input
     * @param Question $question
     *
     * @return FixFormResult
     */
    public function parse(InputBag $input, Question $question): FixFormResult
    {
        $values = $this->values($input);
        $statusValue = $values[self::FIELD_STATUS];
        $status = FixStatus::tryFrom($statusValue);
        $isRemoval = (self::STATUS_NONE === $statusValue);

        return match (true) {
            $isRemoval => $this->removal($values),
            (null === $status) => new FixFormResult(input: null, errors: [self::ERROR_STATUS], values: $values),
            default => $this->checked($values, $status, $question),
        };
    }

    /**
     * Tells whether any ticked key is not an answer of the question.
     *
     * @param list<string> $correctKeys
     * @param Question $question
     *
     * @return bool
     */
    private function hasUnknownKey(array $correctKeys, Question $question): bool
    {
        $answers = $question->getAnswers();
        $knownKeys = array_column($answers, 'key');
        $unknownKeys = array_diff($correctKeys, $knownKeys);

        return ([] !== $unknownKeys);
    }

    /**
     * Returns the first documentation link of the check that the form accepts, or an empty text.
     *
     * @param QuestionCheck $check
     *
     * @return string
     */
    private function firstDocsUrl(QuestionCheck $check): string
    {
        $result = '';
        $evidenceList = $check->getEvidence();

        foreach ($evidenceList as $evidence) {
            $isAllowed = $this->evidenceUrlRules->isAllowed($evidence->url);
            $isUsable = $evidence->kind->isDocs() && $isAllowed && $this->isUsableDocUrl($evidence->url);

            if (('' === $result) && $isUsable) {
                $result = $evidence->url;
            }
        }

        return $result;
    }

    /**
     * Tells whether the link is a plain http(s) URL that fits its column, counted in characters like the fixes file.
     *
     * @param string $docUrl
     *
     * @return bool
     */
    private function isUsableDocUrl(string $docUrl): bool
    {
        $length = mb_strlen($docUrl);
        $isShortEnough = (Question::URL_LENGTH >= $length);

        return $isShortEnough && (1 === preg_match(QuestionFix::DOC_URL_PATTERN, $docUrl));
    }

    /**
     * Reads the submitted values as trimmed strings; a field sent as a list or missing reads as empty.
     *
     * @param InputBag<string> $input
     *
     * @return array{status: string, correct_keys: list<string>, note: string, doc_url: string}
     */
    private function values(InputBag $input): array
    {
        $keys = $input->all(self::FIELD_CORRECT_KEYS);
        $stringKeys = array_values(array_filter($keys, 'is_string'));
        $status = InputText::of($input, self::FIELD_STATUS);
        $note = InputText::of($input, self::FIELD_NOTE);
        $docUrl = InputText::of($input, self::FIELD_DOC_URL);

        return [
            self::FIELD_STATUS => trim($status),
            self::FIELD_CORRECT_KEYS => array_values(array_unique($stringKeys)),
            self::FIELD_NOTE => trim($note),
            self::FIELD_DOC_URL => trim($docUrl),
        ];
    }

    /**
     * Returns the result of the "no fix" choice; the other fields do not matter then.
     *
     * @param array{status: string, correct_keys: list<string>, note: string, doc_url: string} $values
     *
     * @return FixFormResult
     */
    private function removal(array $values): FixFormResult
    {
        $removal = new FixInput(status: null, correctKeys: [], note: null, docUrl: null);

        return new FixFormResult($removal, [], $values);
    }

    /**
     * Checks a form with a known status and returns its input, or its errors.
     *
     * @param array{status: string, correct_keys: list<string>, note: string, doc_url: string} $values
     * @param FixStatus $status
     * @param Question $question
     *
     * @return FixFormResult
     */
    private function checked(array $values, FixStatus $status, Question $question): FixFormResult
    {
        $errors = $this->errors($values, $status, $question);
        $result = new FixFormResult(input: null, errors: $errors, values: $values);

        if ([] === $errors) {
            $fixInput = $this->input($values, $status);
            $result = new FixFormResult($fixInput, [], $values);
        }

        return $result;
    }

    /**
     * Returns the errors of a form with a known status.
     *
     * @param array{status: string, correct_keys: list<string>, note: string, doc_url: string} $values
     * @param FixStatus $status
     * @param Question $question
     *
     * @return list<string>
     */
    private function errors(array $values, FixStatus $status, Question $question): array
    {
        $result = [];
        $correctKeys = $values[self::FIELD_CORRECT_KEYS];
        $isOverridden = (FixStatus::Overridden === $status);
        $hasNoKeys = $isOverridden && ([] === $correctKeys);
        $hasUnknownKey = $isOverridden && $this->hasUnknownKey($correctKeys, $question);
        $noteLength = mb_strlen($values[self::FIELD_NOTE]);
        $isNoteTooLong = (self::NOTE_MAX_LENGTH < $noteLength);
        $docUrl = $values[self::FIELD_DOC_URL];
        $isBadDocUrl = (('' !== $docUrl) && (false === $this->isUsableDocUrl($docUrl)));

        if ($hasNoKeys) {
            $result[] = self::ERROR_NO_KEYS;
        }

        if ($hasUnknownKey) {
            $result[] = self::ERROR_UNKNOWN_KEY;
        }

        if ($isNoteTooLong) {
            $noteMaxLength = self::NOTE_MAX_LENGTH;
            $result[] = "The note can hold at most {$noteMaxLength} characters.";
        }

        if ($isBadDocUrl) {
            $urlMaxLength = Question::URL_LENGTH;
            $result[] = "The doc link must be an http(s) URL of at most {$urlMaxLength} characters, without spaces, double quotes or angle brackets (< and >).";
        }

        return $result;
    }

    /**
     * Builds the input of a valid form; only an override keeps the ticked keys, and an empty text reads as null.
     *
     * @param array{status: string, correct_keys: list<string>, note: string, doc_url: string} $values
     * @param FixStatus $status
     *
     * @return FixInput
     */
    private function input(array $values, FixStatus $status): FixInput
    {
        $correctKeys = match ($status) {
            FixStatus::Overridden => $values[self::FIELD_CORRECT_KEYS],
            FixStatus::Disputed, FixStatus::Excluded => [],
        };
        $note = $values[self::FIELD_NOTE];
        $docUrl = $values[self::FIELD_DOC_URL];

        return new FixInput(
            $status,
            $correctKeys,
            ('' === $note) ? null : $note,
            ('' === $docUrl) ? null : $docUrl,
        );
    }
}
