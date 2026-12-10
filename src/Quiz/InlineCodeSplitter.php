<?php

declare(strict_types=1);

namespace App\Quiz;

/**
 * Splits bank text into plain and `inline code` segments; the templates print every segment through autoescape, so
 * bank text never becomes markup.
 */
final readonly class InlineCodeSplitter
{
    private const string CODE_MARK = '`';

    /** A code span: a run of marks, the code, a run of the same length (`code` or ``code``). */
    private const string SPAN_PATTERN = '/(?<!`)(`+)(?!`)(.+?)(?<!`)\\1(?!`)/u';

    /** The split gives a plain piece, then per span its marks and its code. */
    private const int PIECES_PER_SPAN = 3;

    private const int MARKS_PIECE = 1;

    private const int CODE_PIECE = 2;

    private const string LINE_PATTERN = '/\R/u';

    private const string LINE_BREAK = "\n";

    private const int FIRST_LINE = 0;

    /**
     * Returns the plain and code segments of one paragraph or line, in order; a text with a mark outside a code span
     * has no clear spans and stays plain.
     *
     * @param string $text
     *
     * @return list<TextSegment>
     */
    public function segments(string $text): array
    {
        $result = [];
        $pieces = preg_split(self::SPAN_PATTERN, $text, flags: PREG_SPLIT_DELIM_CAPTURE);
        $spanPieces = (false === $pieces) ? [$text] : $pieces;

        foreach ($spanPieces as $index => $piece) {
            $position = $index % self::PIECES_PER_SPAN;
            $isSegment = ('' !== $piece) && (self::MARKS_PIECE !== $position);

            $isCode = (self::CODE_PIECE === $position);

            if ($isSegment) {
                $result[] = new TextSegment($piece, $isCode);
            }
        }

        if ($this->hasStrayMark($result)) {
            $result = [new TextSegment($text, isCode: false)];
        }

        return $result;
    }

    /**
     * Returns the segments of a text that keeps its line breaks; the marks pair within one line, so a stray mark
     * leaves only its own line plain.
     *
     * @param string $text
     *
     * @return list<TextSegment>
     */
    public function lines(string $text): array
    {
        $result = [];
        $lines = preg_split(self::LINE_PATTERN, $text);
        $lineTexts = (false === $lines) ? [$text] : $lines;

        foreach ($lineTexts as $index => $line) {
            if (self::FIRST_LINE !== $index) {
                $lineBreak = new TextSegment(self::LINE_BREAK, isCode: false);
                $result = $this->appended($result, $lineBreak);
            }

            $segments = $this->segments($line);

            foreach ($segments as $segment) {
                $result = $this->appended($result, $segment);
            }
        }

        return $result;
    }

    /**
     * Tells whether a plain segment still holds a mark.
     *
     * @param list<TextSegment> $segments
     *
     * @return bool
     */
    private function hasStrayMark(array $segments): bool
    {
        $result = false;

        foreach ($segments as $segment) {
            $isStray = (false === $segment->isCode) && str_contains($segment->text, self::CODE_MARK);
            $result = $result || $isStray;
        }

        return $result;
    }

    /**
     * Returns the segments with one more; a plain segment joins a plain one before it.
     *
     * @param list<TextSegment> $segments
     * @param TextSegment $segment
     *
     * @return list<TextSegment>
     */
    private function appended(array $segments, TextSegment $segment): array
    {
        $result = $segments;
        $lastIndex = array_key_last($result);
        $last = (null === $lastIndex) ? null : $result[$lastIndex];
        $joinsLast = (null !== $last) && (false === $last->isCode) && (false === $segment->isCode);

        if ($joinsLast) {
            $result[$lastIndex] = new TextSegment("{$last->text}{$segment->text}", isCode: false);
        }

        if (false === $joinsLast) {
            $result[] = $segment;
        }

        return $result;
    }
}
