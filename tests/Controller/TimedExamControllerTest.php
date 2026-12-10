<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Enum\Bank;
use App\Enum\Certification;
use App\Enum\ExamTopic;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\QuestionFactoryTrait;
use App\Tests\QuizBrowserTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Response;

final class TimedExamControllerTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use DomainSeedTrait;
    use ExamSeedTrait;
    use MigratedDatabaseTrait;
    use QuestionFactoryTrait;
    use QuizBrowserTrait;

    private const string STARTED_AT = '2026-12-07 10:00:00';

    private const string DEADLINE = '2026-12-07 12:00:00';

    private const array TIMED_EXAM = ['mode' => 'timed_exam'];

    private const array TRAINING = ['mode' => 'training', 'length' => '5'];

    /** The questions ExamSeedTrait seeds; fewer than a timed exam asks, so it takes them all. */
    private const int SEEDED_QUESTION_COUNT = 6;

    /** More questions than a timed exam takes from any domain, twice over. */
    private const int LARGE_DOMAIN_COUNT = 40;

    private const int SHORT_DOMAIN_COUNT = 3;

    /** The places of each domain in a timed exam, by the exam weights 27, 18, 20, 20 and 15. */
    private const array EXAM_SPLIT = [
        'agentic_architecture' => 16,
        'claude_code' => 12,
        'context_management' => 9,
        'prompt_engineering' => 12,
        'tool_design_mcp' => 11,
    ];

    private const array FULL_DOMAINS = ['agentic_architecture', 'claude_code', 'prompt_engineering', 'tool_design_mcp'];

    private MockClock $clock;

    protected function setUp(): void
    {
        $clock = self::mockTime(self::STARTED_AT);
        self::assertInstanceOf(MockClock::class, $clock);
        $this->clock = $clock;
        $this->client = self::createClient();
        $this->connection = $this->resetDatabase($this->client->getKernel());
        $this->seedQuestions();
        $this->logIn();
    }

    public function testStartTakesTheFixedSetupAndSetsTheDeadlineTwoHoursAhead(): void
    {
        $attemptId = $this->startQuiz(self::TIMED_EXAM + ['length' => '5', 'topics' => [ExamTopic::ToolDesignMcp->value], 'skip_doubted' => '0']);

        $attempt = $this->attemptRow($attemptId);
        self::assertSame('timed_exam', $attempt['mode']);
        self::assertSame('[]', $attempt['topics']);
        self::assertSame(1, $this->intCell($attempt, 'skips_doubted'));
        self::assertSame(self::DEADLINE, $attempt['deadline_at']);
        self::assertSame(self::SEEDED_QUESTION_COUNT, $attempt['length']);
        self::assertSame([ExamTopic::AgenticArchitecture->value => self::FIRST_DOMAIN_QUESTION_COUNT, ExamTopic::ToolDesignMcp->value => 1], $this->domainCounts($attemptId));
    }

    public function testTimedExamDrawsFromThePublicBankAndAPrivatePack(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($this->makeQuestion('mine:own-1', bank: Bank::Private));
        $entityManager->flush();

        $attemptId = $this->startQuiz(self::TIMED_EXAM);

        self::assertSame(['claude-architect', 'private'], $this->connection->fetchFirstColumn('SELECT DISTINCT q.bank FROM attempt_item i JOIN question q ON q.id = i.question_id WHERE i.attempt_id = ? ORDER BY q.bank', [$attemptId]));
    }

    public function testTimedExamHasSixtyQuestionsSplitByTheDomainWeights(): void
    {
        $this->seedEveryDomain(self::LARGE_DOMAIN_COUNT);

        $attemptId = $this->startQuiz(self::TIMED_EXAM);

        self::assertSame(60, $this->attemptRow($attemptId)['length']);
        self::assertSame(self::EXAM_SPLIT, $this->domainCounts($attemptId));
    }

    public function testTheSetupPageNamesTheLengthAndTheTimeOfTheTimedExam(): void
    {
        $crawler = $this->client->request('GET', '/quiz/new');

        self::assertStringStartsWith('60 questions in 120 minutes, the length and the time of the real exam, drawn from every domain by the exam weights.', $crawler->filter('.timed-offer .hint')->text());
    }

    public function testADomainThatIsShortPassesItsOpenPlacesToTheOtherDomains(): void
    {
        $counts = array_fill_keys(array_column(ExamTopic::of(Certification::ClaudeArchitect), 'value'), self::LARGE_DOMAIN_COUNT);
        $counts[ExamTopic::ContextManagement->value] = self::SHORT_DOMAIN_COUNT;
        $this->seedDomains($counts);

        $attemptId = $this->startQuiz(self::TIMED_EXAM);

        $picked = $this->domainCounts($attemptId);
        self::assertSame(Certification::ClaudeArchitect->examLength(), array_sum($picked));
        self::assertSame(self::SHORT_DOMAIN_COUNT, $picked[ExamTopic::ContextManagement->value]);

        foreach (self::FULL_DOMAINS as $domain) {
            self::assertGreaterThanOrEqual(self::EXAM_SPLIT[$domain], $picked[$domain], $domain);
        }
    }

    public function testASecondTimedExamAsksTheUnansweredQuestionsOfEachDomainFirst(): void
    {
        $this->seedEveryDomain(self::LARGE_DOMAIN_COUNT);
        $firstId = $this->startQuiz(self::TIMED_EXAM);

        for ($position = 1; Certification::ClaudeArchitect->examLength() >= $position; ++$position) {
            $this->answer($position, $this->correctKeys($position), ['go' => 'next']);
        }

        $this->answer(1, $this->correctKeys(1), ['go' => 'finish']);
        $secondId = $this->startQuiz(self::TIMED_EXAM);

        self::assertSame('finished', $this->attemptRow($firstId)['status']);
        self::assertSame(self::EXAM_SPLIT, $this->domainCounts($secondId));
        self::assertSame([], array_intersect($this->pickedQuestionIds($firstId), $this->pickedQuestionIds($secondId)));
    }

    public function testQuestionPageShowsTheTimeLeftTheGridAndTheFinishButtonTheTimerPosts(): void
    {
        $this->startQuiz(self::TIMED_EXAM);

        $crawler = $this->client->request('GET', '/quiz/q/1');

        self::assertResponseIsSuccessful();
        self::assertSame('7200', $crawler->filter('.exam-timer')->attr('data-seconds-left'));
        self::assertSame('120:00', $crawler->filter('.exam-timer-value')->text());
        self::assertCount(1, $crawler->filter('script[src^="/assets/js/timer-"]'));
        self::assertCount(self::SEEDED_QUESTION_COUNT, $crawler->filter('.position-grid button'));
        self::assertCount(1, $crawler->filter('form.question-form button[name="go"][value="finish"][data-timer-finish]'));
        self::assertCount(1, $crawler->filter('form.question-form input[name="_token"]'));
        self::assertCount(1, $crawler->filter('form.question-form input[name="flagged"]'));
    }

    public function testDashboardWarnsThatAStartAbandonsTheOpenQuizOnlyWhileOneIsOpen(): void
    {
        $empty = $this->client->request('GET', '/');
        self::assertCount(0, $empty->filter('.start-warning'));
        $this->startQuiz(self::TIMED_EXAM);

        $running = $this->client->request('GET', '/');
        self::assertStringContainsString('Starting a new one abandons it', $running->filter('.start-warning')->text());
        $this->client->restart();
        $this->logIn();
        $resumable = $this->client->request('GET', '/');
        self::assertCount(1, $resumable->selectButton('Resume'));
        self::assertCount(1, $resumable->filter('.start-warning'));
    }

    public function testUntimedRunsHaveNoDeadlineAndNoTimer(): void
    {
        $attemptId = $this->startQuiz(['mode' => 'exam', 'length' => '5']);
        $this->clock->modify('+10 years');

        $crawler = $this->client->request('GET', '/quiz/q/1');

        self::assertResponseIsSuccessful();
        self::assertNull($this->attemptRow($attemptId)['deadline_at']);
        self::assertCount(0, $crawler->filter('.exam-timer'));
        self::assertCount(0, $crawler->filter('script[src^="/assets/js/timer-"]'));
        $this->answer(1, $this->correctKeys(1), ['go' => 'next']);
        self::assertResponseRedirects('/quiz/q/2');
    }

    public function testOneSecondBeforeTheDeadlineThePageStillAsks(): void
    {
        $this->startQuiz(self::TIMED_EXAM);
        $this->clock->modify('2026-12-07 11:59:59');

        $crawler = $this->client->request('GET', '/quiz/q/1');

        self::assertResponseIsSuccessful();
        self::assertSame('1', $crawler->filter('.exam-timer')->attr('data-seconds-left'));
        self::assertSame('0:01', $crawler->filter('.exam-timer-value')->text());
        self::assertCount(1, $crawler->filter('form.question-form'));
    }

    public function testAtTheDeadlineEveryGetDerivesExpiryAndWritesNothing(): void
    {
        $attemptId = $this->startQuiz(self::TIMED_EXAM);
        $this->answer(1, $this->correctKeys(1), ['go' => 'next']);
        $this->clock->modify(self::DEADLINE);
        $before = $this->snapshot();

        $page = $this->client->request('GET', '/quiz/q/2');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Time is up');
        self::assertCount(0, $page->filter('form.question-form'));
        self::assertSame((string)$attemptId, $this->hiddenFields($page, 'form[action="/quiz/expired"]')['active_attempt_id']);

        $dashboard = $this->client->request('GET', '/');
        self::assertCount(1, $dashboard->selectButton('Save expired result'));
        self::assertCount(0, $dashboard->selectButton('Abandon'));
        self::assertCount(0, $dashboard->filter('.start-warning'));
        $list = $this->client->request('GET', '/attempts');
        self::assertSame('Expired (not saved yet)', $list->filter('tr.attempt-row td')->eq(5)->text());
        self::assertSame('–', $list->filter('tr.attempt-row .attempt-score')->text());

        foreach (['/quiz/q/1', '/quiz/q/1/feedback', '/quiz/q/99', '/quiz/new', "/attempts/{$attemptId}"] as $path) {
            $this->client->request('GET', $path);
            self::assertLessThan(Response::HTTP_INTERNAL_SERVER_ERROR, $this->client->getResponse()->getStatusCode(), $path);
        }

        self::assertSame($before, $this->snapshot());
        self::assertSame('active', $this->attemptRow($attemptId)['status']);
    }

    public function testAnswerOneSecondBeforeTheDeadlineKeepsTheExamOpen(): void
    {
        $attemptId = $this->startQuiz(self::TIMED_EXAM);
        $this->clock->modify('2026-12-07 11:59:59');

        $this->answer(1, $this->correctKeys(1), ['go' => 'next']);

        self::assertResponseRedirects('/quiz/q/2');
        self::assertSame('active', $this->attemptRow($attemptId)['status']);
        self::assertNotNull($this->itemRow(1)['selected_keys']);
    }

    public function testFinishBeforeTheDeadlineClosesTheExamAsFinished(): void
    {
        $attemptId = $this->startQuiz(self::TIMED_EXAM);
        $this->clock->modify('2026-12-07 11:59:59');

        $this->answer(1, $this->correctKeys(1), ['go' => 'finish']);

        self::assertResponseRedirects("/attempts/{$attemptId}");
        $attempt = $this->attemptRow($attemptId);
        self::assertSame('finished', $attempt['status']);
        self::assertSame(self::SEEDED_QUESTION_COUNT, $attempt['scored_count']);
        self::assertSame(1, $attempt['correct_count']);
    }

    public function testTimerFinishAtZeroSavesTheOpenAnswerAndClosesTheExamAsExpired(): void
    {
        $attemptId = $this->startQuiz(self::TIMED_EXAM);
        $page = $this->client->request('GET', '/quiz/q/2');
        $fields = $this->hiddenFields($page, 'form.question-form');
        $this->clock->modify(self::DEADLINE);

        $this->client->request('POST', '/quiz/q/2', $fields + ['answers' => $this->correctKeys(2), 'go' => 'finish']);

        self::assertResponseRedirects("/attempts/{$attemptId}");
        $attempt = $this->attemptRow($attemptId);
        self::assertSame('expired', $attempt['status']);
        self::assertSame(self::DEADLINE, $attempt['finished_at']);
        self::assertSame(self::SEEDED_QUESTION_COUNT, $attempt['scored_count']);
        self::assertSame(1, $attempt['correct_count']);
        self::assertNotNull($this->itemRow(2)['selected_keys']);
    }

    public function testAnswerAtTheLastSecondOfTheGraceIsSavedAndClosesTheExam(): void
    {
        $attemptId = $this->startQuiz(self::TIMED_EXAM);
        $page = $this->client->request('GET', '/quiz/q/1');
        $fields = $this->hiddenFields($page, 'form.question-form');
        $this->clock->modify('2026-12-07 12:00:05');

        $this->client->request('POST', '/quiz/q/1', $fields + ['answers' => $this->correctKeys(1), 'go' => 'next']);

        self::assertResponseRedirects("/attempts/{$attemptId}");
        $attempt = $this->attemptRow($attemptId);
        self::assertSame('expired', $attempt['status']);
        self::assertSame(1, $attempt['correct_count']);
        self::assertNotNull($this->itemRow(1)['selected_keys']);
    }

    public function testAnswerAfterTheGraceIsRefusedAndClosesTheExamWithTheAnswersSavedInTime(): void
    {
        $attemptId = $this->startQuiz(self::TIMED_EXAM);
        $this->answer(1, $this->correctKeys(1), ['go' => 'next']);
        $page = $this->client->request('GET', '/quiz/q/2');
        $fields = $this->hiddenFields($page, 'form.question-form');
        $this->clock->modify('2026-12-07 12:00:05.000001');

        $this->client->request('POST', '/quiz/q/2', $fields + ['answers' => $this->correctKeys(2), 'go' => 'next']);

        self::assertResponseRedirects("/attempts/{$attemptId}");
        $attempt = $this->attemptRow($attemptId);
        self::assertSame('expired', $attempt['status']);
        self::assertSame(self::DEADLINE, $attempt['finished_at']);
        self::assertSame(self::SEEDED_QUESTION_COUNT, $attempt['scored_count']);
        self::assertSame(1, $attempt['correct_count']);
        self::assertNull($this->itemRow(2)['selected_keys']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-error', 'was not saved');
        $this->client->request('GET', '/quiz/q/2');
        self::assertResponseRedirects('/quiz/new');
    }

    public function testLatePostWithAnUnknownPositionStillClosesTheExam(): void
    {
        $attemptId = $this->startQuiz(self::TIMED_EXAM);
        $page = $this->client->request('GET', '/quiz/q/1');
        $fields = $this->hiddenFields($page, 'form.question-form');
        $this->clock->modify('2026-12-07 12:01:00');

        $this->client->request('POST', '/quiz/q/99', $fields + ['go' => 'next']);

        self::assertResponseRedirects("/attempts/{$attemptId}");
        self::assertSame('expired', $this->attemptRow($attemptId)['status']);
    }

    public function testLateFormOfAnotherAttemptChangesNothing(): void
    {
        $this->startQuiz(self::TIMED_EXAM);
        $oldPage = $this->client->request('GET', '/quiz/q/1');
        $oldFields = $this->hiddenFields($oldPage, 'form.question-form');
        $newId = $this->startQuiz(self::TIMED_EXAM);
        $this->clock->modify('2026-12-07 12:01:00');
        $before = $this->snapshot();

        $this->client->request('POST', '/quiz/q/1', $oldFields + ['go' => 'next']);

        self::assertResponseRedirects('/');
        self::assertSame($before, $this->snapshot());
        self::assertSame('active', $this->attemptRow($newId)['status']);
    }

    public function testFinishRouteAtTheDeadlineClosesTheExamAsExpiredWithNoLateNotice(): void
    {
        $fields = $this->finishFieldsOfATimedExam();
        $this->answer(1, $this->correctKeys(1), ['go' => 'next']);
        $this->clock->modify(self::DEADLINE);

        $this->client->request('POST', '/quiz/finish', $fields);

        self::assertResponseRedirects("/attempts/{$this->attemptId}");
        $attempt = $this->attemptRow($this->attemptId);
        self::assertSame('expired', $attempt['status']);
        self::assertSame(self::DEADLINE, $attempt['finished_at']);
        self::assertSame(1, $attempt['correct_count']);
        $this->client->followRedirect();
        self::assertSelectorNotExists('.alert-error');
    }

    public function testFinishRouteAtTheLastSecondOfTheGraceClosesTheExamAsExpired(): void
    {
        $fields = $this->finishFieldsOfATimedExam();
        $this->answer(1, $this->correctKeys(1), ['go' => 'next']);
        $this->clock->modify('2026-12-07 12:00:05');

        $this->client->request('POST', '/quiz/finish', $fields);

        self::assertResponseRedirects("/attempts/{$this->attemptId}");
        $attempt = $this->attemptRow($this->attemptId);
        self::assertSame('expired', $attempt['status']);
        self::assertSame(self::DEADLINE, $attempt['finished_at']);
        self::assertSame(self::SEEDED_QUESTION_COUNT, $attempt['scored_count']);
        self::assertSame(1, $attempt['correct_count']);
        $this->client->followRedirect();
        self::assertSelectorNotExists('.alert-error');
    }

    public function testFinishRouteAfterTheGraceClosesTheExamWithTheAnswersSavedInTimeAndNamesNoLostPost(): void
    {
        $fields = $this->finishFieldsOfATimedExam();
        $this->answer(1, $this->correctKeys(1), ['go' => 'next']);
        $this->clock->modify('2026-12-07 12:00:05.000001');

        $this->client->request('POST', '/quiz/finish', $fields);

        self::assertResponseRedirects("/attempts/{$this->attemptId}");
        $attempt = $this->attemptRow($this->attemptId);
        self::assertSame('expired', $attempt['status']);
        self::assertSame(self::DEADLINE, $attempt['finished_at']);
        self::assertSame(self::SEEDED_QUESTION_COUNT, $attempt['scored_count']);
        self::assertSame(1, $attempt['correct_count']);
        $this->client->followRedirect();
        self::assertSelectorNotExists('.alert-error');
        self::assertSelectorTextSame('.alert-notice', 'Time ran out: the exam closed with the answers saved in time.');
    }

    public function testAbandonOneSecondBeforeTheDeadlineAbandons(): void
    {
        $attemptId = $this->startQuiz(self::TIMED_EXAM);
        $page = $this->client->request('GET', '/quiz/q/1');
        $this->clock->modify('2026-12-07 11:59:59');

        $this->client->submit($page->selectButton('Abandon')->form());

        self::assertResponseRedirects('/');
        self::assertSame('abandoned', $this->attemptRow($attemptId)['status']);
    }

    public function testAbandonAtTheDeadlineKeepsTheResultAsExpired(): void
    {
        $attemptId = $this->startQuiz(self::TIMED_EXAM);
        $this->answer(1, $this->correctKeys(1), ['go' => 'next']);
        $page = $this->client->request('GET', '/quiz/q/2');
        $this->clock->modify(self::DEADLINE);

        $this->client->submit($page->selectButton('Abandon')->form());

        self::assertResponseRedirects("/attempts/{$attemptId}");
        $attempt = $this->attemptRow($attemptId);
        self::assertSame('expired', $attempt['status']);
        self::assertSame(1, $attempt['correct_count']);
        $this->client->followRedirect();
        self::assertSelectorNotExists('.alert-error');
        self::assertAnySelectorTextContains('.alert', 'Time ran out before the abandon');
    }

    public function testSaveExpiredResultIsRefusedWhileTimeIsLeftAndSavesAtTheDeadline(): void
    {
        $attemptId = $this->startQuiz(self::TIMED_EXAM);
        $this->answer(1, $this->correctKeys(1), ['go' => 'next']);
        $this->clock->modify(self::DEADLINE);
        $dashboard = $this->client->request('GET', '/');
        $fields = $this->hiddenFields($dashboard, 'form[action="/quiz/expired"]');
        $this->clock->modify('2026-12-07 11:59:59');
        $before = $this->snapshot();

        $this->client->request('POST', '/quiz/expired', $fields);
        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-error', 'still has time left');
        $this->client->request('POST', '/quiz/expired', ['active_attempt_id' => '999999'] + $fields);
        self::assertResponseRedirects('/');
        self::assertSame($before, $this->snapshot());

        $this->clock->modify(self::DEADLINE);
        $this->client->request('POST', '/quiz/expired', $fields);

        self::assertResponseRedirects("/attempts/{$attemptId}");
        $attempt = $this->attemptRow($attemptId);
        self::assertSame('expired', $attempt['status']);
        self::assertSame(self::DEADLINE, $attempt['finished_at']);
        self::assertSame(self::SEEDED_QUESTION_COUNT, $attempt['scored_count']);
        self::assertSame(1, $attempt['correct_count']);
        $review = $this->client->followRedirect();
        self::assertSame('Expired', $review->filter('.attempt-summary dd')->eq(5)->text());
    }

    public function testSaveExpiredResultWorksFromANewSession(): void
    {
        $attemptId = $this->startQuiz(self::TIMED_EXAM);
        $this->client->restart();
        $this->logIn();
        $this->clock->modify('2026-12-07 12:30:00');

        $dashboard = $this->client->request('GET', '/');
        self::assertCount(0, $dashboard->selectButton('Resume'));
        $this->client->submit($dashboard->selectButton('Save expired result')->form());

        self::assertResponseRedirects("/attempts/{$attemptId}");
        $attempt = $this->attemptRow($attemptId);
        self::assertSame('expired', $attempt['status']);
        self::assertSame(self::DEADLINE, $attempt['finished_at']);
    }

    public function testNewStartClosesAnExpiredExamWithItsResult(): void
    {
        $examId = $this->startQuiz(self::TIMED_EXAM);
        $this->answer(1, $this->correctKeys(1), ['go' => 'next']);
        $this->clock->modify('2026-12-07 13:00:00');

        $this->startQuiz(self::TRAINING);

        $exam = $this->attemptRow($examId);
        self::assertSame('expired', $exam['status']);
        self::assertSame(self::SEEDED_QUESTION_COUNT, $exam['scored_count']);
        self::assertSame(1, $exam['correct_count']);
        self::assertSame(self::DEADLINE, $exam['finished_at']);
    }

    public function testNewStartBeforeTheDeadlineAbandonsTheExam(): void
    {
        $examId = $this->startQuiz(self::TIMED_EXAM);
        $this->clock->modify('2026-12-07 11:59:59');

        $this->startQuiz(self::TRAINING);

        self::assertSame('abandoned', $this->attemptRow($examId)['status']);
    }

    public function testSaveExpiredResultNeedsAPostWithItsCsrfToken(): void
    {
        $this->startQuiz(self::TIMED_EXAM);
        $this->clock->modify(self::DEADLINE);
        $before = $this->snapshot();

        $this->client->request('GET', '/quiz/expired');
        self::assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED);
        $this->client->request('POST', '/quiz/expired', ['_token' => 'not-the-token']);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        self::assertSame($before, $this->snapshot());
    }

    /**
     * @return array<string, string>
     */
    private function finishFieldsOfATimedExam(): array
    {
        $this->startQuiz(self::TRAINING);
        $page = $this->client->request('GET', '/quiz/q/1');
        $fields = $this->hiddenFields($page, 'form[action="/quiz/finish"]');
        $examId = $this->startQuiz(self::TIMED_EXAM);

        return ['active_attempt_id' => (string)$examId] + $fields;
    }
}
