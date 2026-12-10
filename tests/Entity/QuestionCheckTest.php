<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Check\CheckEntry;
use App\Check\Evidence;
use App\Entity\QuestionCheck;
use App\Enum\CheckVerdict;
use App\Enum\EvidenceKind;
use App\Tests\QuestionFactoryTrait;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class QuestionCheckTest extends TestCase
{
    use QuestionFactoryTrait;

    public function testKeepsTheCheckDateObjectWhenTheDayStaysAndReplacesItOnAnotherDay(): void
    {
        $question = $this->makeQuestion('q');
        $check = new QuestionCheck($question, $this->entry($question->getContentHash(), '2026-12-08'));
        $dateProperty = new ReflectionProperty(QuestionCheck::class, 'checkedOn');
        $firstDate = $dateProperty->getValue($check);

        $check->apply($this->entry($question->getContentHash(), '2026-12-08'));
        self::assertSame($firstDate, $dateProperty->getValue($check));

        $check->apply($this->entry('other', '2026-12-09'));
        self::assertSame('2026-12-09', $check->getChecked());
        self::assertTrue($check->isStale());
        self::assertSame(77, $check->getTrust());
        self::assertSame('other', $check->getContentHash());
        self::assertSame($question, $check->getQuestion());
        self::assertNull($check->getId());
    }

    public function testLeavesOutStoredEvidenceOfAnUnknownKind(): void
    {
        $question = $this->makeQuestion('q');
        $check = new QuestionCheck($question, $this->entry($question->getContentHash(), '2026-12-08'));
        new ReflectionProperty(QuestionCheck::class, 'evidence')->setValue($check, [
            ['kind' => 'blog', 'url' => 'https://example.com', 'label' => 'Blog'],
            ['kind' => 'docs', 'url' => 'https://platform.claude.com/docs/en/x', 'label' => 'X'],
        ]);

        self::assertEquals([new Evidence(EvidenceKind::Docs, 'https://platform.claude.com/docs/en/x', 'X')], $check->getEvidence());
    }

    public function testRefusesADateThatIsNoDay(): void
    {
        $question = $this->makeQuestion('q');

        $this->expectException(InvalidArgumentException::class);

        new QuestionCheck($question, $this->entry($question->getContentHash(), 'yesterday'));
    }

    private function entry(string $contentHash, string $checked): CheckEntry
    {
        return new CheckEntry('claude-architect:q', $contentHash, 77, CheckVerdict::Correct, [], 'Fine.', [], $checked);
    }
}
