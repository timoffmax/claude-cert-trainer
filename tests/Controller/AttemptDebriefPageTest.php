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

final class AttemptDebriefPageTest extends WebTestCase
{
    use AttemptFactoryTrait;
    use ClockSensitiveTrait;
    use DatabaseReadTrait;
    use MigratedDatabaseTrait;
    use QuestionFactoryTrait;
    use QuizBrowserTrait;

    private const string OTHER = 'other';

    private const string DEADLINE = '2026-12-07 12:00:00';

    private const array TOPICS = [
        'agentic1' => ExamTopic::AgenticArchitecture,
        'agentic2' => ExamTopic::AgenticArchitecture,
        'tools1' => ExamTopic::ToolDesignMcp,
        'code1' => ExamTopic::ClaudeCode,
        'prompt1' => ExamTopic::PromptEngineering,
    ];

    private EntityManagerInterface $entityManager;

    /** @var array<string, Question> */
    private array $questions = [];

    protected function setUp(): void
    {
        self::mockTime('2026-12-07 12:00:00');
        $this->client = self::createClient();
        $this->connection = $this->resetDatabase($this->client->getKernel());
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);

        foreach (self::TOPICS as $name => $topic) {
            $this->questions[$name] = $this->makeQuestion($name, examTopic: $topic);
            $this->entityManager->persist($this->questions[$name]);
        }

        $this->entityManager->flush();
        $this->logIn();
    }

    public function testDebriefCountsTheVerdictsOfTheAttempt(): void
    {
        $attemptId = $this->storeExam();
        self::getContainer()->get(FixSaver::class)->save($this->questions['prompt1'], new FixInput(FixStatus::Disputed, correctKeys: [], note: null, docUrl: null));

        $crawler = $this->client->request('GET', "/attempts/{$attemptId}");

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['2', '1', '1', '1'],
            [
                $crawler->filter('.debrief .count-right')->text(),
                $crawler->filter('.debrief .count-wrong')->text(),
                $crawler->filter('.debrief .count-unanswered')->text(),
                $crawler->filter('.debrief .count-not-scored')->text(),
            ],
        );
    }

    public function testDebriefListsTheTopicsOfTheAttemptWorstFirst(): void
    {
        $attemptId = $this->storeExam();

        $crawler = $this->client->request('GET', "/attempts/{$attemptId}");

        $rows = $crawler->filter('.debrief-topics .debrief-topic')->each(
            static fn (Crawler $row): string => $row->filter('th')->text() . ': ' . $row->filter('.topic-score')->text(),
        );
        self::assertSame(
            [
                'Claude Code Configuration & Workflows: 0/1 (0%)',
                'Prompt Engineering & Structured Output: 0/1 (0%)',
                'Agentic Architecture & Orchestration: 1/2 (50%)',
                'Tool Design & MCP Integration: 1/1 (100%)',
            ],
            $rows,
        );
    }

    public function testReviewShowsEveryItemByDefaultAndWithAnUnknownFilter(): void
    {
        $attemptId = $this->storeExam();

        $default = $this->client->request('GET', "/attempts/{$attemptId}");
        $unknown = $this->client->request('GET', "/attempts/{$attemptId}?show=cooking");

        self::assertSame(['item-1', 'item-2', 'item-3', 'item-4', 'item-5'], $this->shownItemIds($default));
        self::assertSame(['item-1', 'item-2', 'item-3', 'item-4', 'item-5'], $this->shownItemIds($unknown));
        self::assertSame('All (5)', $default->filter('.filter-link[aria-current]')->text());
    }

    public function testWrongFilterShowsTheWrongAndTheUnansweredItems(): void
    {
        $attemptId = $this->storeExam();

        $crawler = $this->client->request('GET', "/attempts/{$attemptId}?show=wrong");

        self::assertSame(['item-2', 'item-4', 'item-5'], $this->shownItemIds($crawler));
        self::assertSame('Wrong and unanswered (3)', $crawler->filter('.filter-link[aria-current]')->text());
    }

    public function testWrongFilterCountsAsTheWrongAndTheNotAnsweredCountsDo(): void
    {
        $attemptId = $this->storeExam();
        self::getContainer()->get(FixSaver::class)->save($this->questions['prompt1'], new FixInput(FixStatus::Disputed, correctKeys: [], note: null, docUrl: null));

        $crawler = $this->client->request('GET', "/attempts/{$attemptId}?show=wrong");

        self::assertSame(['item-2', 'item-4'], $this->shownItemIds($crawler));
        self::assertSame('Wrong and unanswered (2)', $crawler->filter('.filter-link[aria-current]')->text());
        self::assertSame(['1', '1'], [$crawler->filter('.debrief .count-wrong')->text(), $crawler->filter('.debrief .count-unanswered')->text()]);
        self::assertSame('Retry the 2 mistakes', $crawler->filter('form.retry-form button')->text());
    }

    public function testFlaggedFilterShowsTheFlaggedItems(): void
    {
        $attemptId = $this->storeExam(flaggedPosition: 3);

        $crawler = $this->client->request('GET', "/attempts/{$attemptId}?show=flagged");

        self::assertSame(['item-3'], $this->shownItemIds($crawler));
        self::assertSame('Flagged (1)', $crawler->filter('.filter-link[aria-current]')->text());
        self::assertSame('Flagged (1)', $crawler->filter('.filter-link.filter-flagged')->text());
    }

    public function testFilterWithoutAMatchOffersTheAllView(): void
    {
        $attemptId = $this->storeExam();

        $crawler = $this->client->request('GET', "/attempts/{$attemptId}?show=flagged");

        self::assertSame([], $this->shownItemIds($crawler));
        self::assertSame("/attempts/{$attemptId}", $crawler->filter('.no-shown-item a')->attr('href'));
    }

    public function testJumpGridNamesTheVerdictOfEachItem(): void
    {
        $attemptId = $this->storeExam(flaggedPosition: 3);

        $crawler = $this->client->request('GET', "/attempts/{$attemptId}");

        $cells = $crawler->filter('nav.jump-grid a.jump-cell')->each(
            static fn (Crawler $cell): string => $cell->attr('href') . ' ' . $cell->text(),
        );
        self::assertSame(
            [
                '#item-1 1✓, Correct',
                '#item-2 2✗, Wrong',
                '#item-3 3✓⚑, Correct, flagged',
                '#item-4 4–, Not answered',
                '#item-5 5✗, Wrong',
            ],
            $cells,
        );
        self::assertCount(2, $crawler->filter('nav.jump-grid a.jump-cell.verdict-correct'));
        self::assertCount(1, $crawler->filter('nav.jump-grid a.jump-cell.verdict-unanswered'));
    }

    public function testJumpCellOfAHiddenItemOpensTheAllView(): void
    {
        $attemptId = $this->storeExam();

        $crawler = $this->client->request('GET', "/attempts/{$attemptId}?show=wrong");

        $links = $crawler->filter('nav.jump-grid a.jump-cell')->each(static fn (Crawler $cell): ?string => $cell->attr('href'));
        self::assertSame(["/attempts/{$attemptId}#item-1", '#item-2', "/attempts/{$attemptId}#item-3", '#item-4', '#item-5'], $links);
    }

    public function testReviewPageWritesNothing(): void
    {
        $attemptId = $this->storeExam();
        $before = $this->snapshot();

        $this->client->request('GET', "/attempts/{$attemptId}?show=wrong");

        self::assertSame($before, $this->snapshot());
    }

    public function testRetryStartsADrillOverTheMistakesOfTheAttempt(): void
    {
        $attemptId = $this->storeExam();
        $crawler = $this->client->request('GET', "/attempts/{$attemptId}");
        self::assertSame('Retry the 3 mistakes', $crawler->filter('form.retry-form button')->text());
        $token = (string)$crawler->filter('form.retry-form input[name="_token"]')->attr('value');

        $this->client->request('POST', "/attempts/{$attemptId}/retry", ['_token' => $token]);

        self::assertResponseRedirects('/quiz/q/1');
        $drillId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        $drill = $this->attemptRow($drillId);
        self::assertSame([AttemptMode::Drill->value, AttemptStatus::Active->value, 3], [$drill['mode'], $drill['status'], $drill['length']]);
        self::assertSame($this->questionIdsOf($this->questions, ['agentic2', 'code1', 'prompt1']), $this->pickedQuestionIds($drillId));
        $this->client->request('GET', '/quiz/q/1');
        self::assertResponseIsSuccessful();
    }

    public function testRetrySkipsRetiredAndExcludedQuestions(): void
    {
        $attemptId = $this->storeExam();
        $this->questions['code1']->retire(new DateTimeImmutable('2026-12-07 11:00:00'));
        $this->entityManager->flush();
        self::getContainer()->get(FixSaver::class)->save($this->questions['prompt1'], new FixInput(FixStatus::Excluded, correctKeys: [], note: null, docUrl: null));
        $token = $this->retryToken($attemptId);

        $this->client->request('POST', "/attempts/{$attemptId}/retry", ['_token' => $token]);

        self::assertResponseRedirects('/quiz/q/1');
        $drillId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        self::assertSame($this->questionIdsOf($this->questions, ['agentic2']), $this->pickedQuestionIds($drillId));
    }

    public function testRetryButtonCountsOnlyTheMistakesTheRetryAsks(): void
    {
        $attemptId = $this->storeExam();
        $this->questions['code1']->retire(new DateTimeImmutable('2026-12-07 11:00:00'));
        $this->entityManager->flush();
        self::getContainer()->get(FixSaver::class)->save($this->questions['prompt1'], new FixInput(FixStatus::Excluded, correctKeys: [], note: null, docUrl: null));

        $crawler = $this->client->request('GET', "/attempts/{$attemptId}");

        self::assertSame('Retry the 1 mistake', $crawler->filter('form.retry-form button')->text());
        self::assertSame(
            'The retry leaves out 1 of the 2 mistakes: a retired question is not asked again.',
            $crawler->filter('.debrief .retry-left-out')->text(),
        );
    }

    public function testAttemptWithEveryMistakeAskableNamesNoLeftOutMistake(): void
    {
        $attemptId = $this->storeExam();

        $crawler = $this->client->request('GET', "/attempts/{$attemptId}");

        self::assertCount(0, $crawler->filter('.debrief .retry-left-out'));
    }

    public function testAttemptWithoutAnAskableMistakeOffersNoRetry(): void
    {
        $attemptId = $this->storeExam();
        $this->retireMistakes();

        $crawler = $this->client->request('GET', "/attempts/{$attemptId}");

        self::assertCount(0, $crawler->filter('form.retry-form'));
        self::assertSame(
            'No retry: the 3 mistakes of this attempt are retired, and a retired question is not asked again.',
            $crawler->filter('.debrief .retry-left-out')->text(),
        );
    }

    public function testOneRetiredMistakeIsNamedInTheSingular(): void
    {
        $attempt = $this->storeAttempt($this->entityManager, [[$this->questions['code1'], ['code1-b']]]);
        $this->questions['code1']->retire(new DateTimeImmutable('2026-12-07 11:00:00'));
        $this->entityManager->flush();

        $crawler = $this->client->request('GET', "/attempts/{$attempt->getId()}");

        self::assertSame(
            'No retry: the mistake of this attempt is retired, and a retired question is not asked again.',
            $crawler->filter('.debrief .retry-left-out')->text(),
        );
        self::assertCount(0, $crawler->filter('.debrief form.topic-practise'));
        self::assertCount(0, $crawler->filter('.debrief form.retry-form'));
    }

    public function testPractiseButtonSkipsATopicWithoutAQuestionToAsk(): void
    {
        $attemptId = $this->storeExam();
        $this->storeAttempt($this->entityManager, [[$this->questions['agentic1'], null]], AttemptMode::Exam, AttemptStatus::Active);
        $this->retireMistakes();

        $crawler = $this->client->request('GET', "/attempts/{$attemptId}");
        self::assertSame('Practise Agentic Architecture & Orchestration', $crawler->filter('.debrief form.topic-practise button')->text());
        self::assertCount(1, $crawler->filter('.debrief .start-warning'));
        $fields = $this->hiddenFields($crawler, '.debrief form.topic-practise');

        $this->client->request('POST', '/quiz/practise', $fields);

        self::assertResponseRedirects('/quiz/q/1');
        $runId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        self::assertSame($this->questionIdsOf($this->questions, ['agentic1']), $this->pickedQuestionIds($runId));
    }

    public function testDebriefWithoutAStartShowsNoOpenQuizWarning(): void
    {
        $attempt = $this->storeAttempt($this->entityManager, [[$this->questions['code1'], ['code1-b']]]);
        $this->storeAttempt($this->entityManager, [[$this->questions['agentic1'], null]], AttemptMode::Exam, AttemptStatus::Active);
        $this->questions['code1']->retire(new DateTimeImmutable('2026-12-07 11:00:00'));
        $this->entityManager->flush();

        $crawler = $this->client->request('GET', "/attempts/{$attempt->getId()}");

        self::assertCount(0, $crawler->filter('.debrief .start-warning'));
    }

    public function testRetryOfATrainingRunLeavesOutItsUnansweredQuestions(): void
    {
        $attempt = $this->storeAttempt(
            $this->entityManager,
            [[$this->questions['agentic1'], ['agentic1-b']], [$this->questions['tools1'], null]],
            AttemptMode::Training,
        );
        $attemptId = (int)$attempt->getId();
        $token = $this->retryToken($attemptId);

        $this->client->request('POST', "/attempts/{$attemptId}/retry", ['_token' => $token]);

        $drillId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        self::assertSame($this->questionIdsOf($this->questions, ['agentic1']), $this->pickedQuestionIds($drillId));
    }

    public function testRetryWithoutAnAskableMistakeStartsNothing(): void
    {
        $attemptId = $this->storeExam();
        $token = $this->retryToken($attemptId);
        $this->retireMistakes();

        $this->client->request('POST', "/attempts/{$attemptId}/retry", ['_token' => $token]);

        self::assertResponseRedirects("/attempts/{$attemptId}");
        self::assertSame(1, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM attempt'));
        $crawler = $this->client->followRedirect();
        self::assertSame('No mistake of this attempt can be asked again.', $crawler->filter('.alert-error')->text());
    }

    public function testRetryNeedsATokenAndAPost(): void
    {
        $attemptId = $this->storeExam();

        $this->client->request('POST', "/attempts/{$attemptId}/retry", []);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('GET', "/attempts/{$attemptId}/retry");
        self::assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED);
        self::assertSame(1, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM attempt'));
    }

    public function testRetryOfAnotherUsersOrAnUngradedAttemptIsNotFound(): void
    {
        $token = $this->retryToken($this->storeExam());
        $other = $this->testUser($this->entityManager, self::OTHER);
        $answers = [[$this->questions['agentic1'], ['agentic1-b']]];
        $theirs = $this->storeAttempt($this->entityManager, $answers, user: $other);
        $abandoned = $this->storeAttempt($this->entityManager, $answers, AttemptMode::Training, AttemptStatus::Abandoned);
        $open = $this->storeAttempt($this->entityManager, $answers, AttemptMode::Training, AttemptStatus::Active);
        $attemptCount = $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM attempt');

        foreach ([$theirs, $abandoned, $open] as $attempt) {
            $this->client->request('POST', "/attempts/{$attempt->getId()}/retry", ['_token' => $token]);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        }

        self::assertSame($attemptCount, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM attempt'));
        self::assertSame(AttemptStatus::Active->value, $this->attemptRow((int)$open->getId())['status']);
    }

    public function testPractiseButtonStartsATrainingOnTheWeakestTopic(): void
    {
        $attemptId = $this->storeExam();
        $crawler = $this->client->request('GET', "/attempts/{$attemptId}");
        $form = $crawler->filter('.debrief form.topic-practise[method="post"][action="/quiz/practise"]');
        self::assertSame('Practise Claude Code Configuration & Workflows', $form->filter('button')->text());
        $fields = $this->hiddenFields($crawler, '.debrief form.topic-practise');
        self::assertSame('claude_code', $fields['topic']);

        $this->client->request('POST', '/quiz/practise', $fields);

        self::assertResponseRedirects('/quiz/q/1');
        $runId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        self::assertSame(AttemptMode::Training->value, $this->attemptRow($runId)['mode']);
        self::assertSame($this->questionIdsOf($this->questions, ['code1']), $this->pickedQuestionIds($runId));
    }

    public function testAttemptWithoutAMistakeOffersNoNextAction(): void
    {
        $attempt = $this->storeAttempt($this->entityManager, [[$this->questions['agentic1'], ['agentic1-a']]]);

        $crawler = $this->client->request('GET', "/attempts/{$attempt->getId()}");

        self::assertCount(1, $crawler->filter('.debrief'));
        self::assertCount(0, $crawler->filter('form.retry-form'));
        self::assertCount(0, $crawler->filter('.debrief form.topic-practise'));
    }

    public function testAbandonedAttemptHasNoDebrief(): void
    {
        $attempt = $this->storeAttempt(
            $this->entityManager,
            [[$this->questions['agentic1'], ['agentic1-b']]],
            AttemptMode::Training,
            AttemptStatus::Abandoned,
        );

        $crawler = $this->client->request('GET', "/attempts/{$attempt->getId()}");

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.debrief'));
        self::assertSame(['item-1'], $this->shownItemIds($crawler));
    }

    public function testDebriefWarnsThatAStartClosesTheOpenQuiz(): void
    {
        $attemptId = $this->storeExam();
        $this->storeAttempt($this->entityManager, [[$this->questions['agentic1'], null]], AttemptMode::Exam, AttemptStatus::Active);

        $crawler = $this->client->request('GET', "/attempts/{$attemptId}");

        self::assertStringContainsString('Starting a new one abandons it.', $crawler->filter('.debrief .start-warning')->text());
    }

    public function testTimedExamShowsTheTimeUsedAgainstTheLimit(): void
    {
        $attemptId = $this->storeTimedExam(AttemptStatus::Finished, '2026-12-07 11:02:41');

        $crawler = $this->client->request('GET', "/attempts/{$attemptId}");

        self::assertSame('62 min 41 s of 120 min', $crawler->filter('.attempt-time')->text());
    }

    public function testExpiredTimedExamShowsTheWholeLimitAsUsed(): void
    {
        $attemptId = $this->storeTimedExam(AttemptStatus::Expired, self::DEADLINE);

        $crawler = $this->client->request('GET', "/attempts/{$attemptId}");

        self::assertSame('120 min 0 s of 120 min', $crawler->filter('.attempt-time')->text());
    }

    public function testUntimedAttemptShowsNoTimeUsed(): void
    {
        $attemptId = $this->storeExam();

        $crawler = $this->client->request('GET', "/attempts/{$attemptId}");

        self::assertCount(0, $crawler->filter('.attempt-time'));
    }

    /**
     * Stores a finished exam: agentic1 and tools1 right, agentic2 and prompt1 wrong, code1 unanswered.
     */
    private function storeExam(?int $flaggedPosition = null): int
    {
        $attempt = $this->storeAttempt(
            $this->entityManager,
            [
                [$this->questions['agentic1'], ['agentic1-a']],
                [$this->questions['agentic2'], ['agentic2-b']],
                [$this->questions['tools1'], ['tools1-a']],
                [$this->questions['code1'], null],
                [$this->questions['prompt1'], ['prompt1-c']],
            ],
        );

        if (null !== $flaggedPosition) {
            $attempt->findItem($flaggedPosition)?->setFlagged(flagged: true);
            $this->entityManager->flush();
        }

        return (int)$attempt->getId();
    }

    /**
     * Stores a timed exam of one question that started at 10:00 with 120 minutes and closed at the given time.
     */
    private function storeTimedExam(AttemptStatus $status, string $closedAt): int
    {
        $questionId = (int)$this->questions['agentic1']->getId();
        $attempt = new Attempt(
            $this->testUser($this->entityManager),
            AttemptMode::TimedExam,
            Certification::ClaudeArchitect,
            [$questionId],
            1,
            new DateTimeImmutable('2026-12-07 10:00:00'),
            new DateTimeImmutable(self::DEADLINE),
        );
        new AttemptItem($attempt, 1, $this->questions['agentic1'], ['agentic1-a', 'agentic1-b', 'agentic1-c', 'agentic1-d']);
        $attempt->close($status, new DateTimeImmutable($closedAt));
        $this->entityManager->persist($attempt);
        $this->entityManager->flush();

        return (int)$attempt->getId();
    }

    /**
     * Retires the three questions that storeExam() answers wrong or leaves unanswered.
     */
    private function retireMistakes(): void
    {
        $now = new DateTimeImmutable('2026-12-07 11:00:00');

        foreach (['agentic2', 'code1', 'prompt1'] as $name) {
            $this->questions[$name]->retire($now);
        }

        $this->entityManager->flush();
    }

    private function retryToken(int $attemptId): string
    {
        return $this->tokenFromPage("/attempts/{$attemptId}", 'form.retry-form input[name="_token"]');
    }

    /**
     * @return list<string>
     */
    private function shownItemIds(Crawler $crawler): array
    {
        return $crawler->filter('article.item-review')->each(static fn (Crawler $item): string => (string)$item->attr('id'));
    }
}
