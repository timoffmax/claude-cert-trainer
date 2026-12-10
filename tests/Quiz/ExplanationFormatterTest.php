<?php

declare(strict_types=1);

namespace App\Tests\Quiz;

use App\Quiz\ExplanationFormatter;
use App\Quiz\TextSegment;
use App\Tests\TextSegmentTrait;
use PHPUnit\Framework\TestCase;

final class ExplanationFormatterTest extends TestCase
{
    use TextSegmentTrait;

    public function testEmptyExplanationHasNoParagraph(): void
    {
        self::assertSame([], new ExplanationFormatter()->format(null));
        self::assertSame([], new ExplanationFormatter()->format("  \n "));
    }

    public function testLineBreaksStartParagraphsAndBackticksMarkCode(): void
    {
        $paragraphs = new ExplanationFormatter()->format("Use `#[Route]` here.\n\nThe <b>old</b> one is gone.\n`end`");

        self::assertSame(
            [
                [['Use ', false], ['#[Route]', true], [' here.', false]],
                [['The <b>old</b> one is gone.', false]],
                [['end', true]],
            ],
            $this->plain($paragraphs),
        );
    }

    public function testUnpairedBacktickKeepsThePlainText(): void
    {
        $paragraphs = new ExplanationFormatter()->format('A lone ` mark.');

        self::assertSame([[['A lone ` mark.', false]]], $this->plain($paragraphs));
    }

    /**
     * @param list<list<TextSegment>> $paragraphs
     *
     * @return list<list<array{string, bool}>>
     */
    private function plain(array $paragraphs): array
    {
        return array_map($this->plainSegments(...), $paragraphs);
    }
}
