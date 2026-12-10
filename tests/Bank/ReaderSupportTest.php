<?php

declare(strict_types=1);

namespace App\Tests\Bank;

use App\Bank\Reader\ReaderSupport;
use App\Bank\SourceAnswer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class ReaderSupportTest extends TestCase
{
    public function testAnswersAreLabelledAndScalarValuesBecomeText(): void
    {
        $answers = new ReaderSupport()->answers([
            ['value' => 'text', 'correct' => true],
            ['value' => 7, 'correct' => false],
            ['value' => true, 'correct' => false],
            ['value' => false, 'correct' => false],
        ], 'here');

        self::assertSame(['A', 'B', 'C', 'D'], array_map(static fn (SourceAnswer $answer): string => $answer->label, $answers));
        self::assertSame(['text', '7', 'true', 'false'], array_map(static fn (SourceAnswer $answer): string => $answer->text, $answers));
    }

    public function testMissingAnswersReadAsNoneAndAreNotUsable(): void
    {
        $support = new ReaderSupport();

        self::assertSame([], $support->answers(null, 'here'));
        self::assertFalse($support->isUsable([]));
        self::assertFalse($support->isUsable([new SourceAnswer('A', 'x', correct: false)]));
        self::assertTrue($support->isUsable([new SourceAnswer('A', 'x', correct: false), new SourceAnswer('B', 'y', correct: true)]));
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function badAnswers(): iterable
    {
        yield 'not a list' => [['value' => 'x'], 'the answers must be a list'];
        yield 'no verdict' => [[['value' => 'x']], 'every answer needs a true or false "correct"'];
        yield 'list value' => [[['value' => ['x'], 'correct' => true]], 'a value must be a scalar'];
    }

    #[DataProvider('badAnswers')]
    public function testBadAnswersFail(mixed $answers, string $message): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIsOrContains($message);

        new ReaderSupport()->answers($answers, 'here');
    }

    public function testOptionalTextMustBeAString(): void
    {
        self::assertNull(new ReaderSupport()->optionalText(null, 'here'));
        self::assertSame('x', new ReaderSupport()->optionalText('x', 'here'));
        $this->expectException(UnexpectedValueException::class);

        new ReaderSupport()->optionalText(3, 'here');
    }

    public function testCodeGoesBelowTheTextOnlyWhenThereIsSome(): void
    {
        $support = new ReaderSupport();

        self::assertSame('Q?', $support->withCode('Q?', null));
        self::assertSame('Q?', $support->withCode('Q?', "  \n"));
        self::assertSame("Q?\n\necho 1;", $support->withCode('Q?', "echo 1;\n"));
    }
}
