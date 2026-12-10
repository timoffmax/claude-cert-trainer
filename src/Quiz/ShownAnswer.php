<?php

declare(strict_types=1);

namespace App\Quiz;

/**
 * Holds one answer as an item shows it: its letter in the shown order, its key and text, and its marks.
 */
final readonly class ShownAnswer
{
    /**
     * Takes the shown values; the mark tells no grade whenever the page may not reveal the answers.
     *
     * @param string $letter
     * @param string $key
     * @param string $text
     * @param bool $isSelected
     * @param AnswerMark $mark
     * @param list<TextSegment> $segments the text as plain and inline code segments
     */
    public function __construct(
        public string $letter,
        public string $key,
        public string $text,
        public bool $isSelected,
        public AnswerMark $mark,
        public array $segments,
    ) {
    }
}
