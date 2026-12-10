<?php

declare(strict_types=1);

namespace App\Bank\Reader;

use App\Bank\SourceAnswer;
use App\Support\RawData;
use UnexpectedValueException;

/**
 * Holds what the newer bank readers share: file lists, "{value, correct}" answer lists, texts and labels.
 */
final readonly class ReaderSupport
{
    public const string KEY_VALUE = 'value';

    public const string KEY_CORRECT = 'correct';

    public const string FIRST_LABEL = 'A';

    public const string TRUE_TEXT = 'true';

    public const string FALSE_TEXT = 'false';

    /** Stands between the question text and its code snippet; the pages show the part after it as a code block. */
    public const string CODE_SEPARATOR = "\n\n";

    /**
     * Returns the files below the folder that match any of the glob patterns, sorted by path.
     *
     * @param string $directory
     * @param list<string> $patterns
     *
     * @return list<string>
     */
    public function files(string $directory, array $patterns): array
    {
        $result = [];

        foreach ($patterns as $pattern) {
            $paths = glob("{$directory}/{$pattern}");
            $found = (false === $paths) ? [] : $paths;
            array_push($result, ...$found);
        }

        sort($result);

        return $result;
    }

    /**
     * Returns the answers of a "{value, correct}" list, labelled A, B, C...; a missing list reads as no answer.
     *
     * @param mixed $answers
     * @param string $place
     *
     * @return list<SourceAnswer>
     */
    public function answers(mixed $answers, string $place): array
    {
        $result = [];
        $label = self::FIRST_LABEL;
        $isList = (is_array($answers) && array_is_list($answers));

        if ((null !== $answers) && (false === $isList)) {
            throw new UnexpectedValueException("{$place}: the answers must be a list.");
        }

        $entries = RawData::fields($answers);

        foreach ($entries as $answer) {
            $fields = RawData::fields($answer);
            $value = $fields[self::KEY_VALUE] ?? null;
            $isCorrect = $fields[self::KEY_CORRECT] ?? null;

            if (false === is_bool($isCorrect)) {
                throw new UnexpectedValueException("{$place}: every answer needs a true or false \"correct\".");
            }

            $text = $this->scalarText($value, $place);
            $result[] = new SourceAnswer($label, $text, $isCorrect);
            $label = str_increment($label);
        }

        return $result;
    }

    /**
     * Tells whether the question can be asked: it has answers and at least one of them is correct.
     *
     * @param list<SourceAnswer> $answers
     *
     * @return bool
     */
    public function isUsable(array $answers): bool
    {
        $result = false;

        foreach ($answers as $answer) {
            $result = $result || $answer->correct;
        }

        return $result;
    }

    /**
     * Returns a value as text; YAML reads some unquoted values as numbers or booleans.
     *
     * @param mixed $value
     * @param string $place
     *
     * @return string
     */
    public function scalarText(mixed $value, string $place): string
    {
        $isNumber = (is_int($value) || is_float($value));

        return match (true) {
            is_string($value) => $value,
            $isNumber => (string)$value,
            (true === $value) => self::TRUE_TEXT,
            (false === $value) => self::FALSE_TEXT,
            default => throw new UnexpectedValueException("{$place}: a value must be a scalar."),
        };
    }

    /**
     * Returns an optional text field, or fails when it is there but no string.
     *
     * @param mixed $value
     * @param string $place
     *
     * @return string|null
     */
    public function optionalText(mixed $value, string $place): ?string
    {
        if ((null !== $value) && (false === is_string($value))) {
            throw new UnexpectedValueException("{$place}: a text field must be a string.");
        }

        return $value;
    }

    /**
     * Returns the question text with the code block below it after a blank line, when there is one; the pages keep
     * the line breaks.
     *
     * @param string $text
     * @param string|null $code
     *
     * @return string
     */
    public function withCode(string $text, ?string $code): string
    {
        $result = $text;
        $trimmedCode = rtrim((string)$code);

        if ('' !== $trimmedCode) {
            $separator = self::CODE_SEPARATOR;
            $result = "{$text}{$separator}{$trimmedCode}";
        }

        return $result;
    }
}
