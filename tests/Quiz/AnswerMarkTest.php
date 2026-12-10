<?php

declare(strict_types=1);

namespace App\Tests\Quiz;

use App\Quiz\AnswerMark;
use App\Quiz\Verdict;
use PHPUnit\Framework\TestCase;

final class AnswerMarkTest extends TestCase
{
    public function testEachAnswerMarkHasItsTextAndSymbol(): void
    {
        $shown = array_map(static fn (AnswerMark $mark): array => [$mark->symbol(), $mark->label()], AnswerMark::cases());

        self::assertSame(
            [
                ['✓', 'Your answer, correct'],
                ['✗', 'Your answer, wrong'],
                ['✓', 'Correct answer, you missed it'],
                ['', 'Your answer'],
                ['', ''],
            ],
            $shown,
        );
    }

    public function testEachVerdictHasItsBannerSymbol(): void
    {
        $symbols = array_map(static fn (Verdict $verdict): string => $verdict->symbol(), Verdict::cases());

        self::assertSame(['✓', '✗', '?', '–', ''], $symbols);
    }
}
