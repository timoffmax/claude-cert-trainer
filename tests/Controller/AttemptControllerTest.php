<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Attempt;
use App\Entity\AttemptItem;
use App\Entity\Question;
use App\Enum\AttemptMode;
use App\Enum\AttemptStatus;
use App\Enum\Certification;
use App\Enum\ExamTopic;
use App\Enum\FixStatus;
use App\Fix\FixInput;
use App\Fix\FixSaver;
use App\Tests\AnswerImportTrait;
use App\Tests\AttemptFactoryTrait;
use App\Tests\DatabaseReadTrait;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\QuestionFactoryTrait;
use App\Tests\QuizBrowserTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;

final class AttemptControllerTest extends WebTestCase
{
    use AnswerImportTrait;
    use AttemptFactoryTrait;
    use ClockSensitiveTrait;
    use DatabaseReadTrait;
    use MigratedDatabaseTrait;
    use QuestionFactoryTrait;
    use QuizBrowserTrait;

    private const string NOTE = 'The bank marks this answer wrongly.';

    private const string FIX_DOC_URL = 'https://platform.claude.com/docs/en/agents-and-tools/tool-use/overview';

    private EntityManagerInterface $entityManager;

    /** @var array<string, Question> */
    private array $questions = [];

    protected function setUp(): void
    {
        self::mockTime('2026-12-07 12:00:00');
        $this->client = self::createClient();
        $this->connection = $this->resetDatabase($this->client->getKernel());
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);

        foreach (['first', 'second'] as $name) {
            $this->questions[$name] = $this->makeQuestion($name);
            $this->entityManager->persist($this->questions[$name]);
        }

        $this->entityManager->flush();
        $this->logIn();
    }

    public function testReviewShowsTheOwnerNoteStatusAndDocLinkOfAFixedQuestion(): void
    {
        $attempt = $this->storeAttempt($this->entityManager, [[$this->questions['first'], ['first-b']]]);
        $saver = self::getContainer()->get(FixSaver::class);
        $saver->save($this->questions['first'], new FixInput(FixStatus::Disputed, [], self::NOTE, self::FIX_DOC_URL));
        $attemptId = (int)$attempt->getId();

        $crawler = $this->client->request('GET', "/attempts/{$attemptId}");

        self::assertResponseIsSuccessful();
        $note = self::NOTE;
        self::assertSame("Your note: {$note}", $crawler->filter('.fix-note')->text());
        self::assertSame('not scored (disputed)', $crawler->filter('.not-scored')->text());
        self::assertSame(self::FIX_DOC_URL, $crawler->filter('.doc-link a')->attr('href'));
    }

    public function testReviewMarksTheWrongPickAndTheMissedAnswer(): void
    {
        $attempt = $this->storeAttempt($this->entityManager, [[$this->questions['first'], ['first-b']]]);
        $attemptId = (int)$attempt->getId();

        $crawler = $this->client->request('GET', "/attempts/{$attemptId}");

        self::assertResponseIsSuccessful();
        self::assertSame('Wrong', $crawler->filter('article.verdict-wrong .verdict-banner .verdict')->text());
        $marks = $this->answerMarks($crawler);
        ksort($marks);
        self::assertSame(
            [
                'Answer a of first' => 'missed: Correct answer, you missed it',
                'Answer b of first' => 'picked-wrong: Your answer, wrong',
                'Answer c of first' => 'not-picked: ',
                'Answer d of first' => 'not-picked: ',
            ],
            $marks,
        );
    }

    public function testReviewShowsTheAnswerTextsTheUserSawAfterAnImportRewordedThem(): void
    {
        $attempt = $this->storeAttempt($this->entityManager, [[$this->questions['first'], ['first-b']]]);
        $this->rewordAnswers($this->questions['first'], [1 => 'Reworded b', 3 => 'Reworded d']);
        $this->entityManager->flush();
        $attemptId = (int)$attempt->getId();

        $crawler = $this->client->request('GET', "/attempts/{$attemptId}");

        self::assertResponseIsSuccessful();
        $marks = $this->answerMarks($crawler);
        ksort($marks);
        self::assertSame(
            [
                'Answer a of first' => 'missed: Correct answer, you missed it',
                'Answer b of first' => 'picked-wrong: Your answer, wrong',
                'Answer c of first' => 'not-picked: ',
                'Answer d of first' => 'not-picked: ',
            ],
            $marks,
        );
    }

    public function testReviewOfAnOpenAttemptIsNotFound(): void
    {
        $attempt = $this->storeAttempt($this->entityManager, [[$this->questions['first'], ['first-a']]], status: AttemptStatus::Active);
        $attemptId = (int)$attempt->getId();

        $this->client->request('GET', "/attempts/{$attemptId}");

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testExamReviewSaysWhetherTheScoreReachesThePassLine(): void
    {
        $passed = $this->storeAttempt($this->entityManager, [[$this->questions['first'], ['first-a']], [$this->questions['second'], ['second-a']]]);
        $failed = $this->storeAttempt($this->entityManager, [[$this->questions['first'], ['first-a']], [$this->questions['second'], ['second-b']]]);
        $passedId = (int)$passed->getId();
        $failedId = (int)$failed->getId();

        $passedPage = $this->client->request('GET', "/attempts/{$passedId}");
        $failedPage = $this->client->request('GET', "/attempts/{$failedId}");

        self::assertStringContainsString('at or above the line', $passedPage->filter('.pass-line')->text());
        self::assertStringContainsString('below the line', $failedPage->filter('.pass-line')->text());
    }

    public function testPassLineSaysThatItEstimatesTheScaledScoreOfTheRealExam(): void
    {
        $attempt = $this->storeAttempt($this->entityManager, [[$this->questions['first'], ['first-a']]]);

        $crawler = $this->client->request('GET', "/attempts/{$attempt->getId()}");

        self::assertSame("✓ Pass line 72% (an estimate of the real exam's 720 of 1000): at or above the line.", $crawler->filter('.pass-line')->text());
    }

    public function testPassLineIsReachedAtSeventyTwoPercentAndMissedJustBelow(): void
    {
        $atLine = $this->storeAttempt($this->entityManager, $this->examAnswers(rightCount: 18, wrongCount: 7));
        $below = $this->storeAttempt($this->entityManager, $this->examAnswers(rightCount: 5, wrongCount: 2));

        $atLinePage = $this->client->request('GET', "/attempts/{$atLine->getId()}");
        $belowPage = $this->client->request('GET', "/attempts/{$below->getId()}");

        self::assertSame('18/25 (72%)', $atLinePage->filter('.attempt-score')->text());
        self::assertStringContainsString('at or above the line', $atLinePage->filter('.pass-line')->text());
        self::assertSame('5/7 (71%)', $belowPage->filter('.attempt-score')->text());
        self::assertStringContainsString('below the line', $belowPage->filter('.pass-line')->text());
    }

    public function testTrainingReviewHasNoPassLine(): void
    {
        $attempt = $this->storeAttempt($this->entityManager, [[$this->questions['first'], ['first-a']]], AttemptMode::Training);
        $attemptId = (int)$attempt->getId();

        $crawler = $this->client->request('GET', "/attempts/{$attemptId}");

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.pass-line'));
    }

    public function testAbandonedExamShowsNoScoreAndNoPassLine(): void
    {
        $attempt = $this->storeAttempt($this->entityManager, [[$this->questions['first'], ['first-a']]], status: AttemptStatus::Abandoned);

        $page = $this->client->request('GET', "/attempts/{$attempt->getId()}");
        $list = $this->client->request('GET', '/attempts');

        self::assertSame('–', $page->filter('.attempt-score')->text());
        self::assertCount(0, $page->filter('.pass-line'));
        self::assertSame('–', $list->filter('.attempt-row .attempt-score')->text());
    }

    public function testListShowsTheNewestAttemptFirst(): void
    {
        $older = $this->storeAttempt($this->entityManager, [[$this->questions['first'], ['first-a']]], at: new DateTimeImmutable('2026-12-06 09:00:00'));
        $newer = $this->storeAttempt($this->entityManager, [[$this->questions['second'], ['second-a']]], at: new DateTimeImmutable('2026-12-07 09:00:00'));

        $crawler = $this->client->request('GET', '/attempts');

        $ids = $crawler->filter('tr.attempt-row td:first-child')->each(static fn (Crawler $cell): string => trim($cell->text()));
        self::assertSame([(string)$newer->getId(), (string)$older->getId()], $ids);
    }

    public function testListAndPageNameTheDomainsOfAnAttemptAndNoSourceOrScope(): void
    {
        $everyDomain = $this->storeAttempt($this->entityManager, [[$this->questions['first'], ['first-a']]], at: new DateTimeImmutable('2026-12-06 09:00:00'));
        $picked = $this->storeAttemptOfDomains([ExamTopic::ToolDesignMcp, ExamTopic::ContextManagement]);

        $list = $this->client->request('GET', '/attempts');
        $pickedPage = $this->client->request('GET', "/attempts/{$picked->getId()}");
        $everyDomainPage = $this->client->request('GET', "/attempts/{$everyDomain->getId()}");

        $headers = $list->filter('table.attempts thead th')->each(static fn (Crawler $header): string => $header->text());
        self::assertSame(['#', 'Started (UTC)', 'Mode', 'Domains', 'Questions', 'Status', 'Score', 'Action'], $headers);
        $domains = $list->filter('tr.attempt-row td[data-label="Domains"]')->each(static fn (Crawler $cell): string => $cell->text());
        self::assertSame(['Tool Design & MCP Integration, Context Management & Reliability', 'All'], $domains);
        $terms = $pickedPage->filter('dl.attempt-summary dt')->each(static fn (Crawler $term): string => $term->text());
        self::assertSame(['Certification', 'Mode', 'Domains', 'Started', 'Ended', 'Status', 'Score'], $terms);
        self::assertSame('Tool Design & MCP Integration, Context Management & Reliability', $pickedPage->filter('dl.attempt-summary .attempt-topics')->text());
        self::assertSame('All', $everyDomainPage->filter('dl.attempt-summary .attempt-topics')->text());
    }

    public function testListAndPageShowADashAsTheDomainsOfADrillAndAReview(): void
    {
        $drill = $this->storeAttempt($this->entityManager, [[$this->questions['first'], ['first-a']]], AttemptMode::Drill, at: new DateTimeImmutable('2026-12-06 09:00:00'));
        $review = $this->storeAttempt($this->entityManager, [[$this->questions['second'], ['second-a']]], AttemptMode::Review, at: new DateTimeImmutable('2026-12-07 09:00:00'));

        $list = $this->client->request('GET', '/attempts');
        $drillPage = $this->client->request('GET', "/attempts/{$drill->getId()}");
        $reviewPage = $this->client->request('GET', "/attempts/{$review->getId()}");

        $domains = $list->filter('tr.attempt-row td[data-label="Domains"]')->each(static fn (Crawler $cell): string => $cell->text());
        self::assertSame(['–', '–'], $domains);
        self::assertSame('–', $drillPage->filter('dl.attempt-summary .attempt-topics')->text());
        self::assertSame('–', $reviewPage->filter('dl.attempt-summary .attempt-topics')->text());
    }

    public function testEmptyListOffersToStartAQuiz(): void
    {
        $crawler = $this->client->request('GET', '/attempts');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.placeholder a[href="/quiz/new"]'));
    }

    /**
     * Builds the answers of an exam over new questions: the first ones right, the others wrong.
     *
     * @return list<array{Question, list<string>}>
     */
    private function examAnswers(int $rightCount, int $wrongCount): array
    {
        $result = [];
        $prefix = "exam{$rightCount}of";

        for ($number = 1; ($rightCount + $wrongCount) >= $number; ++$number) {
            $letter = ($rightCount >= $number) ? 'a' : 'b';
            $question = $this->makeQuestion("{$prefix}{$number}");
            $this->entityManager->persist($question);
            $result[] = [$question, ["{$prefix}{$number}-{$letter}"]];
        }

        $this->entityManager->flush();

        return $result;
    }

    /**
     * Stores a finished training run of one unanswered question whose setup ticked the given domains.
     *
     * @param list<ExamTopic> $topics
     */
    private function storeAttemptOfDomains(array $topics): Attempt
    {
        $question = $this->questions['second'];
        $startedAt = new DateTimeImmutable('2026-12-07 09:00:00');
        $result = new Attempt($this->testUser($this->entityManager), AttemptMode::Training, Certification::ClaudeArchitect, [(int)$question->getId()], 1, $startedAt, null, topics: $topics);
        new AttemptItem($result, 1, $question, ['second-a', 'second-b', 'second-c', 'second-d']);
        $result->close(AttemptStatus::Finished, $startedAt);
        $this->entityManager->persist($result);
        $this->entityManager->flush();

        return $result;
    }
}
