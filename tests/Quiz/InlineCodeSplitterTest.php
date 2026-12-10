<?php

declare(strict_types=1);

namespace App\Tests\Quiz;

use App\Quiz\InlineCodeSplitter;
use App\Tests\TextSegmentTrait;
use PHPUnit\Framework\TestCase;

final class InlineCodeSplitterTest extends TestCase
{
    use TextSegmentTrait;

    public function testBackticksMarkCode(): void
    {
        $segments = new InlineCodeSplitter()->segments('`#[Route]` sets a <b>route</b>, `name` too');

        self::assertSame([['#[Route]', true], [' sets a <b>route</b>, ', false], ['name', true], [' too', false]], $this->plainSegments($segments));
    }

    public function testUnpairedBacktickKeepsThePlainText(): void
    {
        $segments = new InlineCodeSplitter()->segments('A lone ` mark.');

        self::assertSame([['A lone ` mark.', false]], $this->plainSegments($segments));
    }

    public function testDoubledBackticksMarkCode(): void
    {
        $segments = new InlineCodeSplitter()->segments('Compare ``include`` and ``require``, or `eval`.');

        self::assertSame(
            [['Compare ', false], ['include', true], [' and ', false], ['require', true], [', or ', false], ['eval', true], ['.', false]],
            $this->plainSegments($segments),
        );
    }

    public function testDoubledBackticksKeepASingleBacktickInTheCode(): void
    {
        $segments = new InlineCodeSplitter()->segments('Run ``echo `date` `` now');

        self::assertSame([['Run ', false], ['echo `date` ', true], [' now', false]], $this->plainSegments($segments));
    }

    public function testAMarkOutsideACodeSpanKeepsThePlainText(): void
    {
        $splitter = new InlineCodeSplitter();

        self::assertSame([['Use `a` and ``b`.', false]], $this->plainSegments($splitter->segments('Use `a` and ``b`.')));
        self::assertSame([['An empty `` pair.', false]], $this->plainSegments($splitter->segments('An empty `` pair.')));
    }

    public function testLinesKeepTheLineBreaksInThePlainSegments(): void
    {
        $segments = new InlineCodeSplitter()->lines("framework:\n    secret: `x`\n\nend");

        self::assertSame([["framework:\n    secret: ", false], ['x', true], ["\n\nend", false]], $this->plainSegments($segments));
    }

    public function testAStrayBacktickLeavesOnlyItsOwnLinePlain(): void
    {
        $segments = new InlineCodeSplitter()->lines("Use `a` here\nnot ` there\n`b`");

        self::assertSame([['Use ', false], ['a', true], [" here\nnot ` there\n", false], ['b', true]], $this->plainSegments($segments));
    }

    public function testAnEmptyTextHasNoSegment(): void
    {
        self::assertSame([], new InlineCodeSplitter()->lines(''));
        self::assertSame([], new InlineCodeSplitter()->segments(''));
    }
}
