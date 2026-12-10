<?php

declare(strict_types=1);

namespace App\Quiz;

/**
 * Holds one piece of a bank text: plain text, or inline code that the page shows in a code element.
 */
final readonly class TextSegment
{
    /**
     * Takes the text and whether it is inline code.
     *
     * @param string $text
     * @param bool $isCode
     */
    public function __construct(
        public string $text,
        public bool $isCode,
    ) {
    }
}
