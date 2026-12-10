<?php

declare(strict_types=1);

namespace App\Tests\Quiz;

use App\Bank\Reader\ReaderSupport;
use App\Quiz\QuestionTextFormatter;
use App\Tests\TextSegmentTrait;
use PHPUnit\Framework\TestCase;

final class QuestionTextFormatterTest extends TestCase
{
    use TextSegmentTrait;

    private const string FENCED = "Given:\n```php\nclass Order {\n    public array \$lines = [];\n}\n```\nWhat does `count()` return?";

    private const string WITH_APPENDED_CODE = "What is the output of `this` code ?\n\n<?php\n\n\$array = [1.1 => '1'];\n\n    echo count(\$array);";

    public function testAPlainTextIsOneProseBlockWithItsLineBreaks(): void
    {
        $blocks = new QuestionTextFormatter()->blocks("Which is true?\nPick `one`.", hasAppendedCode: false);

        self::assertSame([["Which is true?\nPick `one`.", false]], $this->plainBlocks($blocks));
        self::assertSame([["Which is true?\nPick ", false], ['one', true], ['.', false]], $this->plainSegments($blocks[0]->segments));
    }

    public function testAFencedBlockIsACodeBlockWithoutItsFenceLines(): void
    {
        $blocks = new QuestionTextFormatter()->blocks(self::FENCED, hasAppendedCode: false);

        self::assertSame(
            [
                ['Given:', false],
                ["class Order {\n    public array \$lines = [];\n}", true],
                ['What does `count()` return?', false],
            ],
            $this->plainBlocks($blocks),
        );
        self::assertSame([], $blocks[1]->segments);
        self::assertSame([['What does ', false], ['count()', true], [' return?', false]], $this->plainSegments($blocks[2]->segments));
    }

    public function testACodeBlockKeepsItsIndentAndItsBackticks(): void
    {
        $blocks = new QuestionTextFormatter()->blocks("```\n    indented: `x`\n\n  next\n```", hasAppendedCode: false);

        self::assertSame([["    indented: `x`\n\n  next", true]], $this->plainBlocks($blocks));
    }

    public function testTwoFencedBlocksAreTwoCodeBlocks(): void
    {
        $blocks = new QuestionTextFormatter()->blocks("A\n```yaml\na: 1\n```\nB\n```twig\n{{ b }}\n```", hasAppendedCode: false);

        self::assertSame([['A', false], ['a: 1', true], ['B', false], ['{{ b }}', true]], $this->plainBlocks($blocks));
    }

    public function testAFencedBlockWithWindowsLineBreaksIsACodeBlock(): void
    {
        $blocks = new QuestionTextFormatter()->blocks("Given:\r\n```php\r\necho 1;\r\n```\r\nWhat does it print?", hasAppendedCode: false);

        self::assertSame([['Given:', false], ['echo 1;', true], ['What does it print?', false]], $this->plainBlocks($blocks));
    }

    public function testAFenceThatNeverClosesStaysProse(): void
    {
        $text = "Given:\n```php\necho 1;";

        $blocks = new QuestionTextFormatter()->blocks($text, hasAppendedCode: false);

        self::assertSame([[$text, false]], $this->plainBlocks($blocks));
    }

    public function testThreeBackticksInsideALineAreNoFence(): void
    {
        $text = 'A fence starts with ``` on its own line.';

        $blocks = new QuestionTextFormatter()->blocks($text, hasAppendedCode: false);

        self::assertSame([[$text, false]], $this->plainBlocks($blocks));
    }

    public function testTheTextAfterTheFirstBlankLineIsTheCodeOfABankThatAppendsIt(): void
    {
        $blocks = new QuestionTextFormatter()->blocks(self::WITH_APPENDED_CODE, hasAppendedCode: true);

        self::assertSame(
            [
                ['What is the output of `this` code ?', false],
                ["<?php\n\n\$array = [1.1 => '1'];\n\n    echo count(\$array);", true],
            ],
            $this->plainBlocks($blocks),
        );
        self::assertSame('this', $blocks[0]->segments[1]->text);
    }

    public function testTheCodeThatAReaderAppendsComesBackAsTheCodeBlock(): void
    {
        $text = new ReaderSupport()->withCode('Is `this` valid ?', "  first: 1\n\nsecond: 2\n");

        $blocks = new QuestionTextFormatter()->blocks($text, hasAppendedCode: true);

        self::assertSame([['Is `this` valid ?', false], ["  first: 1\n\nsecond: 2", true]], $this->plainBlocks($blocks));
    }

    public function testASecondParagraphShowsAsCodeInABankThatAppendsCode(): void
    {
        $blocks = new QuestionTextFormatter()->blocks("Given a form.\n\nWhich option is valid ?", hasAppendedCode: true);

        self::assertSame([['Given a form.', false], ['Which option is valid ?', true]], $this->plainBlocks($blocks));
    }

    public function testABlankLineStartsNoCodeInTheOtherBanks(): void
    {
        $blocks = new QuestionTextFormatter()->blocks(self::WITH_APPENDED_CODE, hasAppendedCode: false);

        self::assertSame([[self::WITH_APPENDED_CODE, false]], $this->plainBlocks($blocks));
    }

    public function testATextWithoutABlankLineHasNoAppendedCode(): void
    {
        $blocks = new QuestionTextFormatter()->blocks('Is the code valid ?', hasAppendedCode: true);

        self::assertSame([['Is the code valid ?', false]], $this->plainBlocks($blocks));
    }

    public function testAnEmptyTextHasNoBlock(): void
    {
        self::assertSame([], new QuestionTextFormatter()->blocks(" \n ", hasAppendedCode: true));
    }

    public function testAnAnswerKeepsItsLineBreaksAndShowsItsInlineCode(): void
    {
        $segments = new QuestionTextFormatter()->inline("Set `public: true`\nor <b>none</b>");

        self::assertSame([['Set ', false], ['public: true', true], ["\nor <b>none</b>", false]], $this->plainSegments($segments));
    }
}
