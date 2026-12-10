<?php

declare(strict_types=1);

namespace App\Bank;

use Normalizer;
use UnexpectedValueException;

/**
 * Normalises question and answer texts for keys: NFC, trimmed, whitespace collapsed and, unless the case is kept,
 * lowercase.
 */
final readonly class TextNormalizer
{
    private const string WHITESPACE_PATTERN = '/\s+/u';

    private const string SPACE = ' ';

    /**
     * Returns the normalised form that keys are hashed from; answers keep the case, as it can decide the verdict.
     *
     * @param string $text
     * @param bool $keepsCase
     *
     * @return string
     */
    public function normalize(string $text, bool $keepsCase = false): string
    {
        $composed = Normalizer::normalize($text, Normalizer::FORM_C);

        if (false === is_string($composed)) {
            throw new UnexpectedValueException('A bank text is not valid UTF-8.');
        }

        $trimmed = trim($composed);
        $result = (string)preg_replace(self::WHITESPACE_PATTERN, self::SPACE, $trimmed);

        if (false === $keepsCase) {
            $result = mb_strtolower($result);
        }

        return $result;
    }

    /**
     * Returns the sha1 hex of the normalised text, cut to the given length.
     *
     * @param string $text
     * @param int $length
     * @param bool $keepsCase
     *
     * @return string
     */
    public function hash(string $text, int $length, bool $keepsCase = false): string
    {
        $normalized = $this->normalize($text, keepsCase: $keepsCase);
        $hash = sha1($normalized);

        return substr($hash, 0, $length);
    }
}
