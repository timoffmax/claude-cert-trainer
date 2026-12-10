<?php

declare(strict_types=1);

namespace App\Tests\Check;

use App\Check\CheckEntry;
use App\Check\CheckPresenter;
use App\Check\Evidence;
use App\Check\EvidenceLink;
use App\Entity\Question;
use App\Entity\QuestionCheck;
use App\Enum\CheckVerdict;
use App\Enum\EvidenceKind;
use App\Enum\TrustBand;
use App\Quiz\TextSegment;
use App\Tests\QuestionFactoryTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CheckPresenterTest extends TestCase
{
    use QuestionFactoryTrait;

    public function testNoCheckGivesNoView(): void
    {
        self::assertNull(new CheckPresenter()->present(null, [], isAboutBankAnswers: false));
    }

    public function testShowsTheBandTheParagraphsTheEvidenceAndTheSuggestedLettersOfThePage(): void
    {
        $question = $this->makeQuestion('q', [true, false, true, false]);
        $evidence = [
            new Evidence(EvidenceKind::Docs, 'https://platform.claude.com/docs/en/build-with-claude/prompt-caching', 'Prompt caching'),
            new Evidence(EvidenceKind::Docs, 'javascript:alert(1)', 'Bad'),
            new Evidence(EvidenceKind::Docs, 'https://symfony.com/doc/8.2/routing.html', 'Old host'),
            new Evidence(EvidenceKind::Docs, 'https://modelcontextprotocol.io/docs/learn/architecture', 'X'),
        ];
        $check = $this->check($question, CheckVerdict::Wrong, 12, ['q-d', 'q-b'], $evidence);

        $view = new CheckPresenter()->present($check, ['q-a' => 'C', 'q-b' => 'D', 'q-c' => 'A', 'q-d' => 'B'], isAboutBankAnswers: true);

        self::assertNotNull($view);
        self::assertFalse($view->isStale);
        self::assertSame(12, $view->trust);
        self::assertSame(TrustBand::Low, $view->band);
        self::assertTrue($view->isWrong());
        self::assertFalse($view->isUnsure());
        self::assertTrue($view->hasSeveralMarked);
        self::assertTrue($view->isAboutBankAnswers);
        self::assertSame(['B', 'D'], $view->suggestedLetters);
        self::assertFalse($view->hasUnshownSuggestions);
        self::assertSame(
            [['Docs', 'https://platform.claude.com/docs/en/build-with-claude/prompt-caching', 'Prompt caching'], ['Docs', 'https://modelcontextprotocol.io/docs/learn/architecture', 'X']],
            array_map(static fn (EvidenceLink $link): array => [$link->kind, $link->url, $link->label], $view->evidence),
        );
        self::assertSame('2026-12-08', $view->checked);
        self::assertCount(1, $view->explanation);
        self::assertSame(['Use ', 'x()'], array_map(static fn (TextSegment $segment): string => $segment->text, $view->explanation[0]));
    }

    public function testASuggestedKeyThePageDoesNotShowGivesNoLetters(): void
    {
        $question = $this->makeQuestion('q', [true, false, true, false]);
        $check = $this->check($question, CheckVerdict::Wrong, 12, ['q-d', 'gone'], []);

        $view = new CheckPresenter()->present($check, ['q-a' => 'C', 'q-b' => 'D', 'q-c' => 'A', 'q-d' => 'B'], isAboutBankAnswers: false);

        self::assertNotNull($view);
        self::assertSame([], $view->suggestedLetters);
        self::assertTrue($view->hasUnshownSuggestions);
    }

    public function testACheckOfAnotherContentHashIsStale(): void
    {
        $question = $this->makeQuestion('q', [true, false]);
        $check = new QuestionCheck($question, new CheckEntry('other', 'other-hash', 90, CheckVerdict::Unsure, [], 'Text.', [], '2026-12-08'));

        $view = new CheckPresenter()->present($check, [], isAboutBankAnswers: false);

        self::assertNotNull($view);
        self::assertTrue($view->isStale);
        self::assertTrue($view->isUnsure());
        self::assertFalse($view->hasSeveralMarked);
    }

    /**
     * @return iterable<string, array{int, TrustBand}>
     */
    public static function trusts(): iterable
    {
        yield 'none' => [0, TrustBand::Low];
        yield 'below medium' => [49, TrustBand::Low];
        yield 'medium' => [50, TrustBand::Medium];
        yield 'below high' => [79, TrustBand::Medium];
        yield 'high' => [80, TrustBand::High];
        yield 'full' => [100, TrustBand::High];
    }

    #[DataProvider('trusts')]
    public function testGroupsTheTrustIntoBands(int $trust, TrustBand $band): void
    {
        self::assertSame($band, TrustBand::fromTrust($trust));
        self::assertStringEndsWith('confidence', $band->label());
    }

    /**
     * @param list<string> $suggestedKeys
     * @param list<Evidence> $evidence
     */
    private function check(Question $question, CheckVerdict $verdict, int $trust, array $suggestedKeys, array $evidence): QuestionCheck
    {
        $entry = new CheckEntry($question->getStableKey(), $question->getContentHash(), $trust, $verdict, $suggestedKeys, 'Use `x()`', $evidence, '2026-12-08');

        return new QuestionCheck($question, $entry);
    }
}
