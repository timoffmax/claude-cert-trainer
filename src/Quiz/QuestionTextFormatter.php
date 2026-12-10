<?php

declare(strict_types=1);

namespace App\Quiz;

use App\Bank\Reader\ReaderSupport;

/**
 * Splits a question or answer text for display only: prose with `inline code`, fenced code blocks and the code part
 * that a bank reader put below the question. The stored text stays as it is.
 */
final readonly class QuestionTextFormatter
{
    /** A fence line (three marks, an optional language), the code lines, and the closing fence line; LF or CRLF. */
    private const string FENCE_PATTERN = '/^[ \t]*```[^`\r\n]*\R(.*?)^[ \t]*```[ \t]*\r?$/msu';

    private const int PROSE = 0;

    private const int PIECE_KINDS = 2;

    private const int TEXT_AND_CODE = 2;

    private const string LINE_BREAKS = "\r\n";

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
     * Returns the prose and code blocks of a question text, in order; with hasAppendedCode, all text after the
     * first blank line is one code block, and only the text before it is read for fences.
     *
     * @param string $text
     * @param bool $hasAppendedCode
     *
     * @return list<TextBlock>
     */
    public function blocks(string $text, bool $hasAppendedCode): array
    {
        $result = [];
        $question = $text;
        $appendedCode = '';

        if ($hasAppendedCode) {
            $parts = explode(ReaderSupport::CODE_SEPARATOR, $text, self::TEXT_AND_CODE);
            $question = $parts[0];
            $appendedCode = $parts[1] ?? '';
        }

        $pieces = preg_split(self::FENCE_PATTERN, $question, flags: PREG_SPLIT_DELIM_CAPTURE);
        $pieceTexts = (false === $pieces) ? [$question] : $pieces;

        foreach ($pieceTexts as $index => $piece) {
            $isCode = (self::PROSE !== ($index % self::PIECE_KINDS));
            $result = $this->withBlock($result, $piece, $isCode);
        }

        return $this->withBlock($result, $appendedCode, isCode: true);
    }

    /**
     * Returns the plain and inline code segments of an answer text; the line breaks stay in the plain segments.
     *
     * @param string $text
     *
     * @return list<TextSegment>
     */
    public function inline(string $text): array
    {
        return $this->splitter->lines($text);
    }

    /**
     * Returns the blocks with one more, made from the piece; an empty piece adds none.
     *
     * @param list<TextBlock> $blocks
     * @param string $piece
     * @param bool $isCode
     *
     * @return list<TextBlock>
     */
    private function withBlock(array $blocks, string $piece, bool $isCode): array
    {
        $result = $blocks;
        $text = $isCode ? $this->codeText($piece) : trim($piece);

        if ('' !== $text) {
            $segments = $isCode ? [] : $this->splitter->lines($text);
            $result[] = new TextBlock($text, $isCode, $segments);
        }

        return $result;
    }

    /**
     * Returns the code without the line breaks around it; the indent of its first line stays.
     *
     * @param string $code
     *
     * @return string
     */
    private function codeText(string $code): string
    {
        $withoutLeadingBreaks = ltrim($code, self::LINE_BREAKS);

        return rtrim($withoutLeadingBreaks);
    }
}
