<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Doctrine\DbValue;
use App\Entity\Question;
use App\Entity\QuestionFix;
use App\Entity\User;
use App\Enum\CheckVerdict;
use App\Enum\FixStatus;
use App\Tests\CheckFactoryTrait;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\QuestionFactoryTrait;
use App\Tests\QuizBrowserTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class AnswerCheckPagesTest extends WebTestCase
{
    use CheckFactoryTrait;
    use MigratedDatabaseTrait;
    use QuestionFactoryTrait;
    use QuizBrowserTrait;

    private const array TRAINING = ['mode' => 'training', 'length' => '5'];

    private const array EXAM = ['mode' => 'exam', 'length' => '5'];

    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->connection = $this->resetDatabase($this->client->getKernel());
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);

        for ($index = 1; $index <= 5; ++$index) {
            $this->entityManager->persist($this->makeQuestion("loop{$index}", [true, false, true, false]));
        }

        $this->entityManager->flush();
        $this->logIn();
    }

    public function testFeedbackShowsTheTrustBarTheExplanationAndTheEvidenceUnderTheExplanation(): void
    {
        $this->startQuiz(self::TRAINING);
        $this->storeCheck($this->itemQuestion(1), CheckVerdict::Correct, 92);
        $this->answer(1, $this->correctKeys(1));

        $crawler = $this->client->followRedirect();

        $check = $crawler->filter('article.item-review div.answer-check');
        self::assertCount(1, $check);
        self::assertSame(['answer-check', 'trust-high'], explode(' ', (string)$check->attr('class')));
        self::assertSame('AI-checked: 92% sure the marked answers are right', $check->filter('.answer-check-score > span')->first()->text());
        self::assertSame('High confidence', $check->filter('.trust-band')->text());
        $meter = $check->filter('svg.trust-meter[role="meter"]');
        self::assertSame(['92', '0', '100', '92% sure (high confidence)'], [$meter->attr('aria-valuenow'), $meter->attr('aria-valuemin'), $meter->attr('aria-valuemax'), $meter->attr('aria-valuetext')]);
        self::assertSame('92', $meter->filter('.trust-fill')->attr('width'));
        self::assertSame('<b>tool_use</b>', $check->filter('p code')->text());
        $html = (string)$this->client->getResponse()->getContent();
        self::assertStringContainsString('&lt;i&gt;starts&lt;/i&gt;', $html);
        self::assertStringNotContainsString('<i>starts</i>', $html);
        $links = $check->filter('.answer-check-evidence a');
        self::assertSame(['Docs Tool use', 'Docs MCP architecture'], $links->each(static fn (Crawler $link): string => $link->text()));
        self::assertSame([self::CHECK_DOCS_URL, 'noopener noreferrer', '_blank'], [$links->attr('href'), $links->attr('rel'), $links->attr('target')]);
        self::assertSame(['Tool use', 'MCP architecture'], $links->filter('.evidence-kind + .evidence-label')->each(static fn (Crawler $label): string => $label->text()));
        self::assertSelectorNotExists('.answer-check-warning');
        self::assertSelectorNotExists('.answer-check-fix');
        self::assertSelectorTextContains('.answer-check-date', 'Checked 2026-12-08.');
        self::assertCount(1, $crawler->filter('.explanation + div.answer-check, .help + div.answer-check, .answers-review + div.answer-check'));
    }

    public function testAWrongVerdictWarnsWithTheSuggestedLettersOfThePage(): void
    {
        $this->startQuiz(self::TRAINING);
        $wrongKeys = $this->wrongKeys(1);
        $this->storeCheck($this->itemQuestion(1), CheckVerdict::Wrong, 8, $wrongKeys);
        $this->answer(1, $this->correctKeys(1));

        $crawler = $this->client->followRedirect();

        $letters = [];
        $shownLetters = $crawler->filter('.answer-mark .answer-letter')->each(static fn (Crawler $letter): string => rtrim($letter->text(), '.'));

        foreach ($shownLetters as $index => $letter) {
            $letters[$this->shownKey(1, $index)] = $letter;
        }

        $expected = array_map(static fn (string $key): string => $letters[$key], $wrongKeys);
        sort($expected);
        self::assertSame('trust-low', explode(' ', (string)$crawler->filter('div.answer-check')->attr('class'))[1]);
        self::assertStringContainsString("The bank's marked answer looks wrong.", $crawler->filter('.answer-check-warning')->text());
        self::assertSame(implode(', ', $expected), $crawler->filter('.answer-check-warning .suggested-letters')->text());
        self::assertStringContainsString('Suggested answers:', $crawler->filter('.answer-check-warning')->text());
    }

    public function testAWrongVerdictWithoutSuggestionsAndAnUnsureOneSaySo(): void
    {
        $this->startQuiz(self::TRAINING);
        $this->storeCheck($this->itemQuestion(1), CheckVerdict::Wrong, 30);
        $this->storeCheck($this->itemQuestion(2), CheckVerdict::Unsure, 60);
        $this->answer(1, $this->correctKeys(1));

        $wrong = $this->client->followRedirect();
        $this->answer(2, $this->correctKeys(2));
        $unsure = $this->client->followRedirect();

        self::assertStringContainsString('The check found no clear right answer.', $wrong->filter('.answer-check-warning')->text());
        self::assertSame('The check could not decide whether the marked answers are right.', $unsure->filter('.answer-check-unsure')->text());
        self::assertStringContainsString('trust-medium', (string)$unsure->filter('div.answer-check')->attr('class'));
    }

    public function testAWrongVerdictWithSuggestedKeysOfNoAnswerDoesNotClaimNoClearAnswer(): void
    {
        $this->startQuiz(self::TRAINING);
        $this->storeCheck($this->itemQuestion(1), CheckVerdict::Wrong, 30, ['gone-key']);
        $this->answer(1, $this->correctKeys(1));

        $crawler = $this->client->followRedirect();

        $warning = $crawler->filter('.answer-check-warning')->text();
        self::assertStringNotContainsString('no clear right answer', $warning);
        self::assertStringContainsString('A suggested answer is not on this page, so no letters are shown.', $warning);
        self::assertCount(0, $crawler->filter('.suggested-letters'));
    }

    public function testAnOutdatedCheckShowsOnlyItsNote(): void
    {
        $this->startQuiz(self::TRAINING);
        $this->storeCheck($this->itemQuestion(1), CheckVerdict::Wrong, 5, contentHash: 'an-older-hash');
        $this->answer(1, $this->correctKeys(1));

        $crawler = $this->client->followRedirect();

        self::assertSame('AI-checked: outdated. The check of 2026-12-08 is about an earlier version of this question, so it is not shown.', $crawler->filter('div.answer-check.is-stale .answer-check-stale')->text());
        self::assertCount(0, $crawler->filter('.trust-meter, .answer-check-warning, .answer-check-evidence'));
    }

    public function testAFixThatOverridesTheAnswersSaysTheCheckIsAboutTheBanksAnswer(): void
    {
        $this->startQuiz(self::TRAINING);
        $question = $this->itemQuestion(1);
        $this->storeCheck($question, CheckVerdict::Correct, 90);
        $this->entityManager->persist(new QuestionFix($question, FixStatus::Overridden, $this->wrongKeys(1), null, null, new DateTimeImmutable()));
        $this->entityManager->flush();
        $this->answer(1, $this->wrongKeys(1));

        $crawler = $this->client->followRedirect();

        self::assertSame("This check is about the bank's original answer, not your fix.", $crawler->filter('.answer-check-fix')->text());
    }

    public function testATimedExamShowsNoCheckBeforeItsReview(): void
    {
        $attemptId = $this->startQuiz(self::EXAM);

        for ($position = 1; $position <= 5; ++$position) {
            $this->storeCheck($this->itemQuestion($position), CheckVerdict::Wrong, 3, $this->wrongKeys($position));
        }

        $page = $this->client->request('GET', '/quiz/q/1');
        self::assertCount(0, $page->filter('.answer-check'));
        self::assertStringNotContainsString('AI-checked', (string)$this->client->getResponse()->getContent());
        $this->answer(1, $this->correctKeys(1), ['go' => 'next']);
        $next = $this->client->followRedirect();
        self::assertCount(0, $next->filter('.answer-check'));
        $this->client->request('GET', "/attempts/{$attemptId}");
        self::assertResponseStatusCodeSame(404);

        $this->answer(2, [], ['go' => 'finish']);
        $review = $this->client->followRedirect();

        self::assertCount(5, $review->filter('article.item-review div.answer-check.trust-low'));
        self::assertCount(0, $review->filter('section.answer-check, [aria-label="AI-checked"]'));
        self::assertCount(5, $review->filter('.answer-check-warning'));
    }

    public function testTrainingFeedbackLinksTheQuestionPage(): void
    {
        $this->startQuiz(self::TRAINING);
        $questionId = $this->itemQuestion(1)->getId();
        $this->answer(1, $this->correctKeys(1));

        $crawler = $this->client->followRedirect();

        $link = $crawler->filter('article.item-review .item-head a.question-link');
        self::assertSame(["/questions/{$questionId}"], $link->each(static fn (Crawler $node): ?string => $node->attr('href')));
        self::assertSame("Question page #{$questionId}", $link->text());
    }

    public function testAnExamLinksTheQuestionPagesOnlyInItsReview(): void
    {
        $this->startQuiz(self::EXAM);
        $expected = [];

        for ($position = 1; $position <= 5; ++$position) {
            $expected[] = "/questions/{$this->itemQuestion($position)->getId()}";
        }

        $page = $this->client->request('GET', '/quiz/q/1');
        self::assertCount(0, $page->filter('a[href^="/questions/"]'));
        $this->answer(1, $this->correctKeys(1), ['go' => 'next']);
        $next = $this->client->followRedirect();
        self::assertCount(0, $next->filter('a[href^="/questions/"]'));

        $this->answer(2, [], ['go' => 'finish']);
        $review = $this->client->followRedirect();

        self::assertSame($expected, $review->filter('article.item-review a.question-link')->each(static fn (Crawler $node): ?string => $node->attr('href')));
    }

    public function testTheQuestionPageShowsTheCheckWithTheBankLetters(): void
    {
        $question = $this->entityManager->getRepository(Question::class)->findOneBy(['stableKey' => 'claude-architect:loop3']);
        self::assertInstanceOf(Question::class, $question);
        $this->storeCheck($question, CheckVerdict::Wrong, 20, ['loop3-d', 'loop3-b']);
        $this->entityManager->persist(new QuestionFix($question, FixStatus::Overridden, ['loop3-b'], note: null, docUrl: null, now: new DateTimeImmutable()));
        $this->entityManager->flush();
        $this->client->loginUser($this->testUser($this->entityManager, roles: [User::ROLE_ADMIN]));

        $crawler = $this->client->request('GET', "/questions/{$question->getId()}");

        self::assertResponseIsSuccessful();
        self::assertSame('B, D', $crawler->filter('section.card .answer-check-warning .suggested-letters')->text());
        self::assertCount(1, $crawler->filter('.answer-check-fix'));
        self::assertSame('AI-checked: 20% sure the marked answers are right', $crawler->filter('.answer-check-score > span')->first()->text());
    }

    public function testTheQuestionPageSaysNothingOfTheFixWhenTheOverrideIsStale(): void
    {
        $question = $this->entityManager->getRepository(Question::class)->findOneBy(['stableKey' => 'claude-architect:loop3']);
        self::assertInstanceOf(Question::class, $question);
        $this->storeCheck($question, CheckVerdict::Correct, 90);
        $fix = new QuestionFix($question, FixStatus::Overridden, ['loop3-b'], note: null, docUrl: null, now: new DateTimeImmutable());
        $fix->restore(FixStatus::Overridden, ['loop3-b'], note: null, docUrl: null, basedOnHash: 'an-older-hash', updatedAt: new DateTimeImmutable());
        $this->entityManager->persist($fix);
        $this->entityManager->flush();

        $crawler = $this->client->request('GET', "/questions/{$question->getId()}");

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('section.card div.answer-check'));
        self::assertCount(0, $crawler->filter('.answer-check-fix'));
    }

    private function itemQuestion(int $position): Question
    {
        $questionId = $this->fetchInt($this->connection, 'SELECT question_id FROM attempt_item WHERE attempt_id = ? AND position = ?', [$this->attemptId, $position]);
        $question = $this->entityManager->find(Question::class, $questionId);
        self::assertInstanceOf(Question::class, $question);

        return $question;
    }

    private function shownKey(int $position, int $index): string
    {
        $order = $this->fetchNullableString($this->connection, 'SELECT answer_order FROM attempt_item WHERE attempt_id = ? AND position = ?', [$this->attemptId, $position]);
        $keys = json_decode((string)$order, associative: true);
        self::assertIsArray($keys);

        return DbValue::toString($keys[$index]);
    }
}
