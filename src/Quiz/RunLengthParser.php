<?php

declare(strict_types=1);

namespace App\Quiz;

/**
 * Reads the optional length field of the drill and review forms: a whole number from the shortest to the longest run.
 */
final readonly class RunLengthParser
{
    /** One to three digits; the range check follows. */
    private const string LENGTH_PATTERN = '/^\d{1,3}$/';

    private const string MESSAGE_BAD_LENGTH = 'The length must be a whole number from %d to %d.';

    /**
     * Returns the posted length, the default for an empty field, or null when it is not a whole number in range.
     *
     * @param string $lengthValue
     * @param int $defaultLength
     *
     * @return int|null
     */
    public function parse(string $lengthValue, int $defaultLength): ?int
    {
        $result = null;
        $trimmed = trim($lengthValue);
        $isNumber = (1 === preg_match(self::LENGTH_PATTERN, $trimmed));
        $length = (int)$trimmed;
        $isInRange = $isNumber && (QuizSetup::MIN_LENGTH <= $length) && (QuizSetup::MAX_LENGTH >= $length);

        if (QuizSetupOptions::DEFAULT_LENGTH_VALUE === $trimmed) {
            $result = $defaultLength;
        }

        if ($isInRange) {
            $result = $length;
        }

        return $result;
    }

    /**
     * Returns the message for a length that parse() refuses; it names the range.
     *
     * @return string
     */
    public function refusalMessage(): string
    {
        return sprintf(self::MESSAGE_BAD_LENGTH, QuizSetup::MIN_LENGTH, QuizSetup::MAX_LENGTH);
    }
}
