<?php

declare(strict_types=1);

namespace App\Quiz;

/**
 * Splits a bank explanation into paragraphs (at line breaks) and each paragraph into plain and `inline code`
 * segments; the template prints every segment through autoescape, so bank text never becomes markup.
 */
final readonly class ExplanationFormatter
{
    /** A folded YAML text turns a blank line into one line break, so every line break starts a paragraph. */
    private const string PARAGRAPH_PATTERN = '/\s*\R\s*/u';

    /**
     * Takes the splitter of the inline code segments.
     *
     * @param InlineCodeSplitter $splitter
     */
    public function __construct(
        private InlineCodeSplitter $splitter = new InlineCodeSplitter(),
    ) {
    }

    /**
     * Returns the paragraphs of the explanation; none for an empty one.
     *
     * @param string|null $explanation
     *
     * @return list<list<TextSegment>>
     */
    public function format(?string $explanation): array
    {
        $result = [];
        $text = trim((string)$explanation);
        $paragraphs = preg_split(self::PARAGRAPH_PATTERN, $text);
        $paragraphTexts = (false === $paragraphs) ? [$text] : $paragraphs;

        foreach ($paragraphTexts as $paragraph) {
            $trimmed = trim($paragraph);

            if ('' !== $trimmed) {
                $result[] = $this->splitter->segments($trimmed);
            }
        }

        return $result;
    }
}
