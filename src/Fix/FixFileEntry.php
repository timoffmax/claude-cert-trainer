<?php

declare(strict_types=1);

namespace App\Fix;

use App\Entity\Question;
use App\Entity\QuestionFix;
use App\Enum\FixStatus;
use App\Kernel;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use UnexpectedValueException;

/**
 * Holds one checked fix of the JSON file, its time in UTC; fromArray refuses an entry with a missing or malformed field.
 */
final readonly class FixFileEntry
{
    /**
     * Takes the checked values.
     *
     * @param string $stableKey
     * @param FixStatus $status
     * @param list<string> $correctAnswers
     * @param list<string> $correctKeys
     * @param string|null $note
     * @param string|null $docUrl
     * @param string $basedOnHash
     * @param DateTimeImmutable $updatedAt
     */
    public function __construct(
        public string $stableKey,
        public FixStatus $status,
        public array $correctAnswers,
        public array $correctKeys,
        public ?string $note,
        public ?string $docUrl,
        public string $basedOnHash,
        public DateTimeImmutable $updatedAt,
    ) {
    }

    /**
     * Checks one decoded entry and returns it.
     *
     * @param mixed $raw
     *
     * @return self
     *
     * @throws UnexpectedValueException naming the first bad field
     */
    public static function fromArray(mixed $raw): self
    {
        if (false === is_array($raw)) {
            throw new UnexpectedValueException('the entry is not an object');
        }

        $stableKey = self::requiredString($raw, FixFile::KEY_STABLE_KEY, Question::STABLE_KEY_LENGTH);
        $statusValue = self::requiredString($raw, FixFile::KEY_STATUS, Question::ENUM_LENGTH);
        $status = FixStatus::tryFrom($statusValue);
        $correctAnswers = self::stringList($raw, FixFile::KEY_CORRECT_ANSWERS);
        $correctKeys = self::stringList($raw, FixFile::KEY_CORRECT_KEYS);
        $noteValue = self::optionalString($raw, FixFile::KEY_NOTE, FixFormParser::NOTE_MAX_LENGTH);
        $docUrlValue = self::optionalString($raw, FixFile::KEY_DOC_URL, Question::URL_LENGTH);
        $note = ('' === $noteValue) ? null : $noteValue;
        $docUrl = ('' === $docUrlValue) ? null : $docUrlValue;
        $basedOnHash = self::requiredString($raw, FixFile::KEY_BASED_ON_HASH, Question::HASH_LENGTH);
        $updatedAtValue = self::requiredString($raw, FixFile::KEY_UPDATED_AT, FixFile::TIME_MAX_LENGTH);
        $updatedAt = DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $updatedAtValue);
        $isBadDocUrl = ((null !== $docUrl) && (1 !== preg_match(QuestionFix::DOC_URL_PATTERN, $docUrl)));

        if (null === $status) {
            throw new UnexpectedValueException('unknown status');
        }

        if ($isBadDocUrl) {
            throw new UnexpectedValueException('the doc link is not an http(s) URL');
        }

        if (false === $updatedAt) {
            throw new UnexpectedValueException('updated_at is not an ISO 8601 time');
        }

        $timeZone = new DateTimeZone(Kernel::TIME_ZONE);
        $utcUpdatedAt = $updatedAt->setTimezone($timeZone);

        return new self($stableKey, $status, $correctAnswers, $correctKeys, $note, $docUrl, $basedOnHash, $utcUpdatedAt);
    }

    /**
     * Returns a non-empty string field of at most the given length.
     *
     * @param array<mixed> $raw
     * @param string $field
     * @param int $maxLength
     *
     * @return string
     */
    private static function requiredString(array $raw, string $field, int $maxLength): string
    {
        $result = self::optionalString($raw, $field, $maxLength);

        if ((null === $result) || ('' === $result)) {
            throw new UnexpectedValueException("{$field} is missing");
        }

        return $result;
    }

    /**
     * Returns a string field of at most the given length, or null when it is missing or null.
     *
     * @param array<mixed> $raw
     * @param string $field
     * @param int $maxLength
     *
     * @return string|null
     */
    private static function optionalString(array $raw, string $field, int $maxLength): ?string
    {
        $result = $raw[$field] ?? null;
        $isBadType = ((null !== $result) && (false === is_string($result)));

        if ($isBadType) {
            throw new UnexpectedValueException("{$field} is not a string");
        }

        $length = mb_strlen((string)$result);

        if ($maxLength < $length) {
            throw new UnexpectedValueException("{$field} is longer than {$maxLength} characters");
        }

        return $result;
    }

    /**
     * Returns a list-of-strings field; a missing field reads as empty.
     *
     * @param array<mixed> $raw
     * @param string $field
     *
     * @return list<string>
     */
    private static function stringList(array $raw, string $field): array
    {
        $result = [];
        $values = $raw[$field] ?? [];
        $isStringList = false;

        if (is_array($values) && array_is_list($values)) {
            $result = array_values(array_filter($values, 'is_string'));
            $isStringList = (count($result) === count($values));
        }

        if (false === $isStringList) {
            throw new UnexpectedValueException("{$field} is not a list of strings");
        }

        return $result;
    }
}
