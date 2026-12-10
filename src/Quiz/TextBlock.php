<?php

declare(strict_types=1);

namespace App\Quiz;

/**
 * Holds one block of a question text: prose with its inline segments, or a code block that the page shows in a pre
 * element.
 */
final readonly class TextBlock
{
    /**
     * Takes the block's text, whether it is a code block, and the segments of a prose block (none for code).
     *
     * @param string $text
     * @param bool $isCode
     * @param list<TextSegment> $segments
     */
    public function __construct(
        public string $text,
        public bool $isCode,
        public array $segments = [],
    ) {
    }
}
