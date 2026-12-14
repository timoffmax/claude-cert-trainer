<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Question;
use App\Enum\AttemptMode;
use App\Enum\AttemptStatus;
use App\Enum\Bank;
use App\Enum\Certification;
use App\Enum\FixStatus;
use App\Fix\FixInput;
use App\Fix\FixSaver;
use App\Stats\DashboardSummaryBuilder;
use App\Tests\AttemptFactoryTrait;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\QuestionFactoryTrait;
use App\Tests\QuizBrowserTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;

final class ReviewControllerTest extends WebTestCase
{
    use AttemptFactoryTrait;
    use ClockSensitiveTrait;
    use MigratedDatabaseTrait;
    use QuestionFactoryTrait;
    use QuizBrowserTrait;

    private const string TOKEN_SELECTOR = 'form.review-form input[name="_token"]';

    private const string OTHER_USERNAME = 'other';

    private EntityManagerInterface $entityManager;

    /** @var array<string, Question> */
    private array $questions = [];

    protected function setUp(): void
    {
        self::mockTime('2026-12-07 12:00:00');
        $this->client = self::createClient();
        $this->connection = $this->resetDatabase($this->client->getKernel());
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);

        foreach (['oldest', 'missed', 'recent', 'known', 'fresh'] as $key) {
            $this->questions[$key] = $this->makeQuestion($key);
            $this->entityManager->persist($this->questions[$key]);
        }

        $this->entityManager->flush();
    }

    public function testPageNeedsTheLogin(): void
    {
        $this->client->request('GET', '/review');

        self::assertResponseRedirects('/login');
    }

    public function testPageShowsTheDueTheUpcomingAndTheBoxesAndWritesNothing(): void
    {
        $this->logIn();
        $this->storeHistory();
        $before = $this->snapshot();

        $crawler = $this->client->request('GET', '/review');

        self::assertResponseIsSuccessful();
        self::assertSame(['Review'], $crawler->filter('.site-nav a[aria-current]')->each(static fn (Crawler $link): string => $link->text()));
        self::assertSame(['3', '1'], [$crawler->filter('.review-due')->text(), $crawler->filter('.review-upcoming')->text()]);
        self::assertSame(['3', '1', '0', '0', '0'], $crawler->filter('.review-box-row td[data-label="Questions"]')->each(static fn (Crawler $cell): string => $cell->text()));
        self::assertSame('Review (3 due)', $crawler->filter('form.review-form button')->text());
        self::assertSame($before, $this->snapshot());
    }

    public function testEmptyScheduleDisablesTheStartAndHidesTheOpenQuizHint(): void
    {
        $this->logIn();
        $this->storeAttempt($this->entityManager, [[$this->questions['oldest'], null]], AttemptMode::Training, AttemptStatus::Active);

        $crawler = $this->client->request('GET', '/review');

        self::assertSame('0', $crawler->filter('.review-due')->text());
        self::assertSelectorExists('form.review-form button[disabled]');
        self::assertCount(0, $crawler->filter('.start-warning'));
    }

    public function testStartOpensAReviewRunOverTheDueQuestions(): void
    {
        $this->logIn();
        $this->storeHistory();
        $token = $this->tokenFromPage('/review', self::TOKEN_SELECTOR);

        $this->client->request('POST', '/review', ['_token' => $token, 'length' => '']);

        self::assertResponseRedirects('/quiz/q/1');
        $attemptId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        $attempt = $this->attemptRow($attemptId);
        self::assertSame([AttemptMode::Review->value, AttemptStatus::Active->value, 3], [$attempt['mode'], $attempt['status'], $attempt['length']]);
        self::assertSame($this->questionIdsOf($this->questions, ['oldest', 'missed', 'recent']), $this->pickedQuestionIds($attemptId));
        $crawler = $this->client->request('GET', '/quiz/q/1');
        self::assertSame('Review · Agentic Architecture & Orchestration', $crawler->filter('.quiz-progress')->text());
    }

    public function testGivenLengthTakesTheMostOverdueQuestions(): void
    {
        $this->logIn();
        $this->storeHistory();
        $token = $this->tokenFromPage('/review', self::TOKEN_SELECTOR);

        $this->client->request('POST', '/review', ['_token' => $token, 'length' => '2']);

        $attemptId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        self::assertSame($this->questionIdsOf($this->questions, ['oldest', 'missed']), $this->pickedQuestionIds($attemptId));
    }

    public function testLengthSentAsAListIsNotApplied(): void
    {
        $this->logIn();
        $this->storeHistory();
        $token = $this->tokenFromPage('/review', self::TOKEN_SELECTOR);

        $this->client->request('POST', '/review', ['_token' => $token, 'length' => ['2']]);

        self::assertResponseRedirects('/quiz/q/1');
        self::assertSame(3, $this->attemptRow($this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt'))['length']);
    }

    public function testRightAnswerShowsTheFeedbackAndMovesTheQuestionOutOfTheDueOnes(): void
    {
        $this->logIn();
        $this->storeHistory();
        $token = $this->tokenFromPage('/review', self::TOKEN_SELECTOR);
        $this->client->request('POST', '/review', ['_token' => $token, 'length' => '1']);
        $this->attemptId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');

        $this->answer(1, $this->correctKeys(1));

        self::assertResponseRedirects('/quiz/q/1/feedback');
        $crawler = $this->client->followRedirect();
        $this->client->submit($crawler->filter('.actions form')->form());
        self::assertSame(AttemptStatus::Finished->value, $this->attemptRow($this->attemptId)['status']);
        $page = $this->client->request('GET', '/review');
        self::assertSame(['2', '2'], [$page->filter('.review-due')->text(), $page->filter('.review-upcoming')->text()]);
        self::assertSame(['2', '2', '0', '0', '0'], $page->filter('.review-box-row td[data-label="Questions"]')->each(static fn (Crawler $cell): string => $cell->text()));
    }

    public function testNewStartFinishesAnAnsweredReviewAndKeepsItsAnswers(): void
    {
        $this->logIn();
        $this->storeHistory();
        $token = $this->tokenFromPage('/review', self::TOKEN_SELECTOR);
        $this->client->request('POST', '/review', ['_token' => $token, 'length' => '']);
        $firstId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        $this->attemptId = $firstId;
        $this->answer(1, $this->correctKeys(1));
        $warning = $this->client->request('GET', '/review')->filter('.review-start .start-warning')->text();

        $this->client->request('POST', '/review', ['_token' => $token, 'length' => '']);

        $first = $this->attemptRow($firstId);
        self::assertStringContainsString('Starting a review finishes it and keeps your answers.', $warning);
        self::assertSame([AttemptStatus::Finished->value, 1, 1], [$first['status'], $first['scored_count'], $first['correct_count']]);
        $secondId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        self::assertSame([AttemptStatus::Active->value, 2], [$this->attemptRow($secondId)['status'], $this->attemptRow($secondId)['length']]);
    }

    public function testStartOnlyClosesTheOpenReviewWhenItAnsweredEveryDueQuestion(): void
    {
        $this->logIn();
        $this->storeAttempt($this->entityManager, [[$this->questions['oldest'], ['oldest-b']]], AttemptMode::Training, at: new DateTimeImmutable('2026-12-01 10:00:00'));
        $token = $this->tokenFromPage('/review', self::TOKEN_SELECTOR);
        $this->client->request('POST', '/review', ['_token' => $token]);
        $this->attemptId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        $this->answer(1, $this->wrongKeys(1));

        $this->client->request('POST', '/review', ['_token' => $token]);

        self::assertResponseRedirects('/review');
        self::assertSame($this->attemptId, $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt'));
        self::assertSame(AttemptStatus::Finished->value, $this->attemptRow($this->attemptId)['status']);
        self::assertSame('0', $this->client->followRedirect()->filter('.review-due')->text());
    }

    public function testRetiredAndExcludedQuestionsAreNeverDue(): void
    {
        $this->logIn();
        $this->storeHistory();
        $this->questions['oldest']->retire(new DateTimeImmutable('2026-12-07 11:00:00'));
        $this->entityManager->flush();
        self::getContainer()->get(FixSaver::class)->save($this->questions['missed'], new FixInput(FixStatus::Excluded, correctKeys: [], note: null, docUrl: null));

        $crawler = $this->client->request('GET', '/review');
        $token = $crawler->filter(self::TOKEN_SELECTOR)->attr('value');
        $this->client->request('POST', '/review', ['_token' => $token]);

        self::assertSame('1', $crawler->filter('.review-due')->text());
        self::assertSame(['1', '1', '0', '0', '0'], $crawler->filter('.review-box-row td[data-label="Questions"]')->each(static fn (Crawler $cell): string => $cell->text()));
        $attemptId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        self::assertSame($this->questionIdsOf($this->questions, ['recent']), $this->pickedQuestionIds($attemptId));
    }

    public function testRegradedAnswerChangesTheSchedule(): void
    {
        $this->logIn();
        $this->storeHistory();

        self::getContainer()->get(FixSaver::class)->save($this->questions['known'], new FixInput(FixStatus::Overridden, correctKeys: ['known-b'], note: null, docUrl: null));

        $crawler = $this->client->request('GET', '/review');
        self::assertSame(['4', '0'], [$crawler->filter('.review-due')->text(), $crawler->filter('.review-upcoming')->text()]);
    }

    public function testAnotherUsersAnswersDoNotCount(): void
    {
        $this->storeHistory();
        $other = $this->testUser($this->entityManager, self::OTHER_USERNAME);
        $this->client->loginUser($other);

        $crawler = $this->client->request('GET', '/review');
        $token = $crawler->filter(self::TOKEN_SELECTOR)->attr('value');
        $this->client->request('POST', '/review', ['_token' => $token]);

        self::assertSame('0', $crawler->filter('.review-due')->text());
        self::assertResponseRedirects('/review');
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM attempt WHERE user_id = ?', [$other->getId()]));
    }

    public function testStartIsRefusedWithNothingDueOrWithoutToken(): void
    {
        $this->logIn();
        $token = $this->tokenFromPage('/review', self::TOKEN_SELECTOR);

        $this->client->request('POST', '/review', ['_token' => $token]);

        self::assertResponseRedirects('/review');
        self::assertSame('No question is due for review.', $this->client->followRedirect()->filter('.alert-error')->text());
        $this->client->request('POST', '/review', []);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM attempt'));
    }

    #[DataProvider('badLengths')]
    public function testBadLengthStartsNoReviewAndKeepsTheOpenAttempt(string $length): void
    {
        $this->logIn();
        $this->storeHistory();
        $open = $this->storeAttempt($this->entityManager, [[$this->questions['fresh'], ['fresh-a']]], AttemptMode::Training, AttemptStatus::Active);
        $token = $this->tokenFromPage('/review', self::TOKEN_SELECTOR);
        $attemptCount = $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM attempt');

        $this->client->request('POST', '/review', ['_token' => $token, 'length' => $length]);

        self::assertResponseRedirects('/review');
        self::assertSame('The length must be a whole number from 1 to 200.', $this->client->followRedirect()->filter('.alert-error')->text());
        self::assertSame($attemptCount, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM attempt'));
        self::assertSame(AttemptStatus::Active->value, $this->attemptRow((int)$open->getId())['status']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badLengths(): iterable
    {
        yield 'too long' => ['201'];
        yield 'zero' => ['0'];
        yield 'not a whole number' => ['1e1'];
        yield 'negative' => ['-1'];
    }

    public function testDueCopyOfATextTakesNoPlaceOfTheLength(): void
    {
        $this->logIn();
        $copy = $this->makeQuestion('copy', bank: Bank::Private, text: $this->questions['oldest']->getText());
        $this->entityManager->persist($copy);
        $this->entityManager->flush();
        $this->storeAttempt($this->entityManager, [[$copy, ['copy-b']]], AttemptMode::Training, at: new DateTimeImmutable('2026-12-02 10:00:00'));
        $this->storeHistory();
        $token = $this->tokenFromPage('/review', self::TOKEN_SELECTOR);

        $this->client->request('POST', '/review', ['_token' => $token, 'length' => '2']);

        $attemptId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        self::assertSame($this->questionIdsOf($this->questions, ['oldest', 'missed']), $this->pickedQuestionIds($attemptId));
    }

    public function testDueCopyOfATextCountsOnceOnThePageAndOnTheDashboard(): void
    {
        $this->logIn();
        $copy = $this->makeQuestion('copy', bank: Bank::Private, text: $this->questions['oldest']->getText());
        $this->entityManager->persist($copy);
        $this->entityManager->flush();
        $this->storeAttempt($this->entityManager, [[$copy, ['copy-b']]], AttemptMode::Training, at: new DateTimeImmutable('2026-12-02 10:00:00'));
        $this->storeHistory();

        $crawler = $this->client->request('GET', '/review');

        self::assertSame('3', $crawler->filter('.review-due')->text());
        self::assertSame('Review (3 due)', $crawler->filter('form.review-form button')->text());
        self::assertSame(['4', '1', '0', '0', '0'], $crawler->filter('.review-box-row td[data-label="Questions"]')->each(static fn (Crawler $cell): string => $cell->text()));
        $summary = self::getContainer()->get(DashboardSummaryBuilder::class)->build($this->testUser($this->entityManager), Certification::ClaudeArchitect);
        self::assertSame(3, $summary->dueCount);
    }

    /**
     * Stores the test user's answers: "oldest" wrong on 1 December, "missed" and "recent" wrong later, "known" right on
     * 6 December (due on the 9th); "fresh" has no answer. Now is 7 December, 14:00 in Helsinki.
     */
    private function storeHistory(): void
    {
        $this->storeAttempt($this->entityManager, [[$this->questions['oldest'], ['oldest-b']]], AttemptMode::Training, at: new DateTimeImmutable('2026-12-01 10:00:00'));
        $this->storeAttempt($this->entityManager, [[$this->questions['missed'], ['missed-b']]], AttemptMode::TimedExam, at: new DateTimeImmutable('2026-12-04 10:00:00'));
        $this->storeAttempt(
            $this->entityManager,
            [[$this->questions['recent'], ['recent-b']], [$this->questions['known'], ['known-a']]],
            AttemptMode::Drill,
            at: new DateTimeImmutable('2026-12-06 10:00:00'),
        );
    }
}
