<?php

declare(strict_types=1);

namespace App\Check;

use App\Entity\Question;
use App\Enum\CheckVerdict;
use App\Enum\EvidenceKind;
use App\Support\IsoDate;
use App\Support\RawData;
use UnexpectedValueException;

/**
 * Turns one raw entry of an answer check file into a CheckEntry, or refuses it with the reason; the import and
 * app:checks:validate share it.
 */
final readonly class CheckEntryParser
{
    public const string KEY_CONTENT_HASH = 'content_hash';

    public const string KEY_TRUST = 'trust';

    public const string KEY_VERDICT = 'verdict';

    public const string KEY_SUGGESTED_KEYS = 'suggested_keys';

    public const string KEY_EXPLANATION = 'explanation';

    public const string KEY_EVIDENCE = 'evidence';

    public const string KEY_CHECKED = 'checked';

    public const int TRUST_MIN = 0;

    public const int TRUST_MAX = 100;

    public const int EXPLANATION_MAX_LENGTH = 1000;

    public const int LABEL_MAX_LENGTH = 160;

    public const int EVIDENCE_MAX_COUNT = 10;

    private const array FIELDS = [
        self::KEY_CONTENT_HASH,
        self::KEY_TRUST,
        self::KEY_VERDICT,
        self::KEY_SUGGESTED_KEYS,
        self::KEY_EXPLANATION,
        self::KEY_EVIDENCE,
        self::KEY_CHECKED,
    ];

    private const array EVIDENCE_FIELDS = [Evidence::KEY_KIND, Evidence::KEY_URL, Evidence::KEY_LABEL];

    private const string CONTENT_HASH_PATTERN = '/^[0-9a-f]{64}$/D';

    /** An answer key as the import builds it: 12 hex characters, "#2"... for a repeated answer text. */
    private const string ANSWER_KEY_PATTERN = '/^[0-9a-f]{12}(?:#[1-9][0-9]*)?$/D';

    /**
     * Takes the rules of the evidence URLs.
     *
     * @param EvidenceUrlRules $urlRules
     */
    public function __construct(
        private EvidenceUrlRules $urlRules,
    ) {
    }

    /**
     * Returns the entry; fails with the reason when its key is not of the file's pack or a field is malformed.
     *
     * @param string $stableKey
     * @param mixed $raw
     * @param string $keyPrefix the start that every stable key of the file's pack has
     *
     * @return CheckEntry
     */
    public function parse(string $stableKey, mixed $raw, string $keyPrefix): CheckEntry
    {
        $this->checkKey($stableKey, $keyPrefix);
        $fields = $this->fields($raw);
        $contentHash = $this->contentHash($fields[self::KEY_CONTENT_HASH] ?? null);
        $trust = $this->trust($fields[self::KEY_TRUST] ?? null);
        $verdict = $this->verdict($fields[self::KEY_VERDICT] ?? null);
        $suggestedKeys = $this->suggestedKeys($fields[self::KEY_SUGGESTED_KEYS] ?? [], $verdict);
        $explanation = $this->text($fields[self::KEY_EXPLANATION] ?? null, self::KEY_EXPLANATION, self::EXPLANATION_MAX_LENGTH);
        $evidence = $this->evidenceList($fields[self::KEY_EVIDENCE] ?? null);
        $checked = $this->checked($fields[self::KEY_CHECKED] ?? null);

        return new CheckEntry($stableKey, $contentHash, $trust, $verdict, $suggestedKeys, $explanation, $evidence, $checked);
    }

    /**
     * Fails when the key does not start with the pack's prefix or is longer than a stable key may be.
     *
     * @param string $stableKey
     * @param string $keyPrefix
     *
     * @return void
     */
    private function checkKey(string $stableKey, string $keyPrefix): void
    {
        $isPackKey = str_starts_with($stableKey, $keyPrefix) && (strlen($keyPrefix) < strlen($stableKey));
        $isShortEnough = (Question::STABLE_KEY_LENGTH >= strlen($stableKey));

        if ((false === $isPackKey) || (false === $isShortEnough)) {
            throw new UnexpectedValueException("the key must be a stable key of this pack (\"{$keyPrefix}...\")");
        }
    }

    /**
     * Returns the entry's fields; fails on anything but an object of the known fields.
     *
     * @param mixed $raw
     *
     * @return array<mixed>
     */
    private function fields(mixed $raw): array
    {
        $result = RawData::fields($raw);
        $isObject = is_array($raw) && ((false === array_is_list($raw)) || ([] === $raw));
        $unknownFields = array_diff(array_keys($result), self::FIELDS);

        if ((false === $isObject) || ([] !== $unknownFields)) {
            $known = implode(', ', self::FIELDS);

            throw new UnexpectedValueException("an entry must be an object with only these fields: {$known}");
        }

        return $result;
    }

    /**
     * Returns the content hash, or fails when it is no sha256 hex.
     *
     * @param mixed $value
     *
     * @return string
     */
    private function contentHash(mixed $value): string
    {
        $isHash = is_string($value) && (1 === preg_match(self::CONTENT_HASH_PATTERN, $value));

        if (false === $isHash) {
            throw new UnexpectedValueException('content_hash must be the 64 hex characters of the question content hash');
        }

        return $value;
    }

    /**
     * Returns the trust, or fails when it is no whole number from 0 to 100.
     *
     * @param mixed $value
     *
     * @return int
     */
    private function trust(mixed $value): int
    {
        $isInRange = is_int($value) && (self::TRUST_MIN <= $value) && (self::TRUST_MAX >= $value);

        if (false === $isInRange) {
            throw new UnexpectedValueException('trust must be a whole number from 0 to 100');
        }

        return $value;
    }

    /**
     * Returns the verdict, or fails on an unknown one.
     *
     * @param mixed $value
     *
     * @return CheckVerdict
     */
    private function verdict(mixed $value): CheckVerdict
    {
        $result = is_string($value) ? CheckVerdict::tryFrom($value) : null;

        if (null === $result) {
            throw new UnexpectedValueException('verdict must be "correct", "wrong" or "unsure"');
        }

        return $result;
    }

    /**
     * Returns the suggested answer keys; fails on a malformed or repeated key, or on any key without a wrong verdict.
     *
     * @param mixed $value
     * @param CheckVerdict $verdict
     *
     * @return list<string>
     */
    private function suggestedKeys(mixed $value, CheckVerdict $verdict): array
    {
        $result = [];
        $isList = (is_array($value) && array_is_list($value));
        $keys = RawData::fields($value);

        foreach ($keys as $key) {
            $isAnswerKey = is_string($key) && (1 === preg_match(self::ANSWER_KEY_PATTERN, $key));
            $isNew = (false === in_array($key, $result, strict: true));

            if ($isAnswerKey && $isNew) {
                $result[] = $key;
            }
        }

        $isValid = $isList && (count($keys) === count($result));

        if (false === $isValid) {
            throw new UnexpectedValueException('suggested_keys must be a list of different answer keys');
        }

        if (([] !== $result) && (CheckVerdict::Wrong !== $verdict)) {
            throw new UnexpectedValueException('suggested_keys is only for a "wrong" verdict');
        }

        return $result;
    }

    /**
     * Returns a trimmed text field, or fails when it is empty, too long or no string.
     *
     * @param mixed $value
     * @param string $field
     * @param int $maxLength
     *
     * @return string
     */
    private function text(mixed $value, string $field, int $maxLength): string
    {
        $result = is_string($value) ? trim($value) : '';
        $length = mb_strlen($result);

        if ((0 === $length) || ($maxLength < $length)) {
            throw new UnexpectedValueException("{$field} must be a text of 1 to {$maxLength} characters");
        }

        return $result;
    }

    /**
     * Returns the evidence list; fails on a malformed entry or URL, or on more entries than allowed.
     *
     * @param mixed $value
     *
     * @return list<Evidence>
     */
    private function evidenceList(mixed $value): array
    {
        $result = [];
        $isList = (is_array($value) && array_is_list($value));
        $entries = RawData::fields($value);
        $maxCount = self::EVIDENCE_MAX_COUNT;

        if ((false === $isList) || ($maxCount < count($entries))) {
            throw new UnexpectedValueException("evidence must be a list of at most {$maxCount} entries");
        }

        foreach ($entries as $entry) {
            $result[] = $this->evidence($entry);
        }

        return $result;
    }

    /**
     * Returns one evidence entry; fails when a field is missing, unknown or malformed.
     *
     * @param mixed $raw
     *
     * @return Evidence
     */
    private function evidence(mixed $raw): Evidence
    {
        $fields = RawData::fields($raw);
        $keys = array_keys($fields);
        sort($keys);
        $expectedKeys = self::EVIDENCE_FIELDS;
        sort($expectedKeys);
        $kindValue = $fields[Evidence::KEY_KIND] ?? null;
        $kind = is_string($kindValue) ? EvidenceKind::tryFrom($kindValue) : null;
        $url = $fields[Evidence::KEY_URL] ?? null;

        if (($expectedKeys !== $keys) || (null === $kind) || (false === is_string($url))) {
            throw new UnexpectedValueException('an evidence entry needs a known kind, a url and a label, and nothing else');
        }

        $problem = $this->urlRules->problem($url);

        if (null !== $problem) {
            throw new UnexpectedValueException($problem);
        }

        $label = $this->text($fields[Evidence::KEY_LABEL], Evidence::KEY_LABEL, self::LABEL_MAX_LENGTH);

        return new Evidence($kind, $url, $label);
    }

    /**
     * Returns the check date, or fails when it is no "YYYY-MM-DD" date.
     *
     * @param mixed $value
     *
     * @return string
     */
    private function checked(mixed $value): string
    {
        if ((false === IsoDate::isValid($value)) || (false === is_string($value))) {
            throw new UnexpectedValueException('checked must be a YYYY-MM-DD date');
        }

        return $value;
    }
}
