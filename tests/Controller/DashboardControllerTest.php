<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Question;
use App\Entity\QuestionFix;
use App\Enum\AttemptMode;
use App\Enum\AttemptStatus;
use App\Enum\ExamTopic;
use App\Enum\FixStatus;
use App\Stats\DrillRules;
use App\Stats\NextStepChooser;
use App\Stats\ReviewRules;
use App\Tests\AttemptFactoryTrait;
use App\Tests\Doctrine\QueryLog;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\QuestionFactoryTrait;
use App\Tests\QuizBrowserTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;

final class DashboardControllerTest extends WebTestCase
{
    use AttemptFactoryTrait;
    use ClockSensitiveTrait;
    use MigratedDatabaseTrait;
    use QuestionFactoryTrait;
    use QuizBrowserTrait;

    private const string OTHER_USERNAME = 'other';

    private const string TODAY = '2026-12-07 10:00:00';

    private const string LAST_WEEK = '2026-11-28 10:00:00';

    private const int TOOLS_QUESTIONS = 10;

    /** The twelve questions of setUp(): a pool below NextStepChooser::EXAM_MIN_SEEN. */
    private const int POOL = 12;

    /** The open attempt, four stats queries (events, topic totals, coverage, exam scores), askable ids and due ones. */
    private const int DASHBOARD_QUERIES = 7;

    private EntityManagerInterface $entityManager;

    /** @var array<string, Question> */
    private array $questions = [];

    protected function setUp(): void
    {
        self::mockTime('2026-12-07 12:00:00');
        $this->client = self::createClient();
        $this->connection = $this->resetDatabase($this->client->getKernel());
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->questions = ['agentic' => $this->makeQuestion('agentic'), 'known' => $this->makeQuestion('known')];

        for ($number = 1; $number <= self::TOOLS_QUESTIONS; ++$number) {
            $this->questions["tools{$number}"] = $this->makeQuestion("tools{$number}", examTopic: ExamTopic::ToolDesignMcp);
        }

        foreach ($this->questions as $question) {
            $this->entityManager->persist($question);
        }

        $this->entityManager->flush();
        $this->logIn();
    }

    public function testNewAccountSeesTheWelcomeAndItsButtonStartsTenTrainingQuestions(): void
    {
        $crawler = $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.next-step.next-step-welcome'));
        self::assertSame('Start 10 training questions', $crawler->filter('.next-step button')->text());
        self::assertCount(0, $crawler->filter('.progress-row, .weakest-topics'));
        self::assertCount(1, $crawler->filter('.start-cards a[href="/quiz/new"]'));
        self::assertCount(1, $crawler->filter('.start-cards form.timed-start'));
        self::assertCount(1, $crawler->filter('main .btn-primary'));

        $this->client->submit($crawler->filter('.next-step form')->form());

        self::assertResponseRedirects('/quiz/q/1');
        $attempt = $this->attemptRow($this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt'));
        self::assertSame([AttemptMode::Training->value, AttemptStatus::Active->value, 10], [$attempt['mode'], $attempt['status'], $attempt['length']]);
    }

    public function testTrainingStartPostsOnlyTheCertificationTheModeAndTheLengthSoTheRunTakesEveryDomain(): void
    {
        $crawler = $this->client->request('GET', '/');
        self::assertSame(['_token', 'certification', 'mode', 'length'], $crawler->filter('.next-step form.training-start input')->extract(['name']));
        self::assertSame(['ccar-f', 'training', '10'], $crawler->filter('.next-step form.training-start input:not([name="_token"])')->extract(['value']));

        $this->client->submit($crawler->filter('.next-step form')->form());

        self::assertResponseRedirects('/quiz/q/1');
        $attemptId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        self::assertSame(['[]'], $this->connection->fetchFirstColumn('SELECT topics FROM attempt WHERE id = ?', [$attemptId]));
        $domains = $this->connection->fetchFirstColumn('SELECT DISTINCT q.exam_topic FROM attempt_item i JOIN question q ON q.id = i.question_id WHERE i.attempt_id = ? ORDER BY q.exam_topic', [$attemptId]);
        self::assertSame(['agentic_architecture', 'tool_design_mcp'], $domains);
    }

    public function testProgressRowShowsTheLastExamTheRecentAccuracyTheCoverageAndTheCountsAndTheGetWritesNothing(): void
    {
        $this->storeAttempt($this->entityManager, [[$this->questions['agentic'], ['agentic-b']]], AttemptMode::Training, at: new DateTimeImmutable('2026-10-01 10:00:00'));
        $this->storeAttempt($this->entityManager, [[$this->questions['known'], ['known-a']], [$this->questions['tools1'], ['tools1-b']]], AttemptMode::TimedExam, at: new DateTimeImmutable(self::LAST_WEEK));
        $this->storeAttempt($this->entityManager, [[$this->questions['known'], ['known-a']]], AttemptMode::TimedExam, at: new DateTimeImmutable(self::TODAY));
        $this->storeAttempt($this->entityManager, [[$this->questions['tools2'], ['tools2-b']]], AttemptMode::Training, AttemptStatus::Active);
        $this->storeAttempt($this->entityManager, [[$this->questions['tools3'], ['tools3-b']]], AttemptMode::Training, user: $this->testUser($this->entityManager, self::OTHER_USERNAME));
        $before = $this->snapshot();

        $crawler = $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSame($before, $this->snapshot());
        self::assertSame('100%', $crawler->filter('.progress-exam dd')->first()->text());
        self::assertStringContainsString('pass line 72% (an estimate)', $crawler->filter('.progress-exam')->text());
        self::assertSame('66%', $crawler->filter('.progress-recent dd')->first()->text());
        self::assertStringContainsString('2/3 answers right', $crawler->filter('.progress-recent')->text());
        self::assertSame('3/12', $crawler->filter('.progress-seen dd')->first()->text());
        self::assertSame('2', $crawler->filter('.progress-weak dd')->first()->text());
        self::assertSame('2', $crawler->filter('.progress-due dd')->first()->text());
        self::assertCount(0, $crawler->filter('script:not([src^="/assets/js/"])'));
    }

    public function testPassLineIsShownAsAnEstimateOfTheScaledScoreOfTheRealExam(): void
    {
        $this->storeAttempt($this->entityManager, [[$this->questions['known'], ['known-a']]], AttemptMode::TimedExam, at: new DateTimeImmutable(self::TODAY));

        $crawler = $this->client->request('GET', '/');

        self::assertSame('pass line 72% (an estimate)', $crawler->filter('.progress-exam dd.hint')->text());
        $hint = $crawler->filter('.weakest-topics > .hint')->text();
        self::assertStringContainsString('An estimate: the real exam passes at 720 of 1000 on a scaled score and publishes no percent;', $hint);
        self::assertStringContainsString('the app compares your share of right answers with 72%.', $hint);
        self::assertSame('Weakest domains', $crawler->filter('.weakest-topics h2')->text());
    }

    public function testExamSimulationCardNamesTheLengthAndTheTimeOfTheRealExam(): void
    {
        $crawler = $this->client->request('GET', '/');

        self::assertSame('Start the timed exam (60 questions, 120 min)', $crawler->filter('.start-cards form.timed-start button')->text());
        self::assertStringContainsString('60 questions against the clock (120 minutes)', $crawler->filter('.start-cards')->text());
        self::assertStringContainsString('drawn from every domain by the exam weights', $crawler->filter('.start-cards')->text());
    }

    public function testDueReviewsAreTheNextStepAndItsButtonStartsTheReview(): void
    {
        $this->storeAttempt($this->entityManager, [[$this->questions['agentic'], ['agentic-b']], [$this->questions['known'], ['known-a']]], AttemptMode::Training, at: new DateTimeImmutable(self::LAST_WEEK));

        $crawler = $this->client->request('GET', '/');

        self::assertCount(1, $crawler->filter('.next-step.next-step-review'));
        self::assertSame('Review 2 due questions', $crawler->filter('.next-step button')->text());
        $this->client->submit($crawler->filter('.next-step form')->form());
        self::assertResponseRedirects('/quiz/q/1');
        $attempt = $this->attemptRow($this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt'));
        self::assertSame([AttemptMode::Review->value, 2], [$attempt['mode'], $attempt['length']]);
    }

    public function testReviewButtonNamesTheLengthOfOneRunWhenMoreQuestionsAreDue(): void
    {
        $count = NextStepChooser::EXAM_MIN_SEEN;
        $length = ReviewRules::DEFAULT_REVIEW_LENGTH;
        $this->seeEnoughQuestionsForTheExam(self::LAST_WEEK);

        $crawler = $this->client->request('GET', '/');

        self::assertStringContainsString("{$count} questions are due for review.", $crawler->filter('.next-step-review .next-step-text')->text());
        self::assertSame("Review {$length} due questions", $crawler->filter('.next-step button')->text());
    }

    public function testDrillButtonNamesTheLengthOfOneRunWhenMoreQuestionsAreWeak(): void
    {
        $count = NextStepChooser::EXAM_MIN_SEEN;
        $length = DrillRules::DEFAULT_DRILL_LENGTH;
        $this->seeEnoughQuestionsForTheExam(letter: 'b');

        $crawler = $this->client->request('GET', '/');

        self::assertStringContainsString("You have {$count} weak questions", $crawler->filter('.next-step-drill .next-step-text')->text());
        self::assertSame("Drill {$length} weak questions", $crawler->filter('.next-step button')->text());
    }

    public function testWeakQuestionsAreTheNextStepWhenNoReviewIsDueAndItsButtonStartsTheDrill(): void
    {
        $this->storeAttempt($this->entityManager, [[$this->questions['agentic'], ['agentic-b']], [$this->questions['known'], ['known-a']]], AttemptMode::Training, at: new DateTimeImmutable(self::TODAY));

        $crawler = $this->client->request('GET', '/');

        self::assertCount(1, $crawler->filter('.next-step.next-step-drill'));
        self::assertSame('Drill 1 weak question', $crawler->filter('.next-step button')->text());
        $this->client->submit($crawler->filter('.next-step form')->form());
        self::assertResponseRedirects('/quiz/q/1');
        $attempt = $this->attemptRow($this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt'));
        self::assertSame([AttemptMode::Drill->value, 1], [$attempt['mode'], $attempt['length']]);
    }

    public function testTopicAtRiskIsNoNextStepAndKeepsItsPractiseButtonInTheWeakestTopics(): void
    {
        $this->answerTools(rightCount: 2, at: self::TODAY);
        $this->excludeWrongToolsWithoutRegrade(rightCount: 2);
        $this->seeEnoughQuestionsForTheExam();

        $crawler = $this->client->request('GET', '/');

        self::assertCount(1, $crawler->filter('.next-step.next-step-timed-exam'));
        self::assertSame(['Tool Design & MCP Integration', '2/10 (20%)', 'At risk'], $this->weakestRows($crawler)[0]);
        self::assertCount(1, $crawler->filter('.weakest-tool_design_mcp .readiness-state.is-at-risk'));
        $this->client->submit($crawler->filter('.weakest-tool_design_mcp form.topic-practise')->form());
        self::assertResponseRedirects('/quiz/q/1');
        $attemptId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        self::assertSame(AttemptMode::Training->value, $this->attemptRow($attemptId)['mode']);
        self::assertSame(['["tool_design_mcp"]'], $this->connection->fetchFirstColumn('SELECT topics FROM attempt WHERE id = ?', [$attemptId]));
    }

    public function testUnansweredExamQuestionsAreNeitherWeakNorDueNorInTheWeakestTopics(): void
    {
        $answers = [[$this->questions['known'], ['known-a']]];

        for ($number = 1; $number <= self::TOOLS_QUESTIONS; ++$number) {
            $answers[] = [$this->questions["tools{$number}"], null];
        }

        $this->storeAttempt($this->entityManager, $answers, AttemptMode::TimedExam, AttemptStatus::Expired, new DateTimeImmutable(self::LAST_WEEK));

        $crawler = $this->client->request('GET', '/');

        self::assertSame('9%', $crawler->filter('.progress-exam dd')->first()->text());
        self::assertSame('1/12', $crawler->filter('.progress-seen dd')->first()->text());
        self::assertSame('0', $crawler->filter('.progress-weak dd')->first()->text());
        self::assertSame('1', $crawler->filter('.progress-due dd')->first()->text());
        self::assertCount(0, $crawler->filter('.weakest-topic'));
        self::assertSame('Review 1 due question', $crawler->filter('.next-step.next-step-review button')->text());
    }

    public function testRetiredQuestionsLeaveTheReadinessSoTheirTopicIsNeitherAtRiskNorInTheWeakestTopics(): void
    {
        $this->answerTools(rightCount: 2, at: self::TODAY);
        $this->retireWrongTools(rightCount: 2);
        $this->storeAttempt($this->entityManager, [[$this->questions['known'], ['known-a']]], AttemptMode::TimedExam, at: new DateTimeImmutable(self::TODAY));

        $crawler = $this->client->request('GET', '/');

        self::assertCount(1, $crawler->filter('.next-step.next-step-training'));
        self::assertCount(0, $crawler->filter('.weakest-topic'));
        self::assertSame('3/4', $crawler->filter('.progress-seen dd')->first()->text());
        self::assertSame('0', $crawler->filter('.progress-weak dd')->first()->text());
        $stats = $this->client->request('GET', '/stats');
        self::assertSame('2/2 (100%)', $stats->filter('.topic-tool_design_mcp .latest')->text());
        self::assertSame('Not enough data', $stats->filter('.topic-tool_design_mcp .readiness-state')->text());
    }

    public function testDashboardReadsItsNumbersWithAFixedNumberOfQueries(): void
    {
        $this->answerTools(rightCount: 2, at: self::LAST_WEEK);
        $this->storeAttempt($this->entityManager, [[$this->questions['known'], ['known-a']]], AttemptMode::TimedExam, at: new DateTimeImmutable(self::TODAY));
        $queryLog = self::getContainer()->get(QueryLog::class);
        $queryLog->start();

        $this->client->request('GET', '/');

        $statements = $queryLog->stop();
        self::assertResponseIsSuccessful();
        self::assertCount(self::DASHBOARD_QUERIES, $statements, implode("\n", $statements));
    }

    public function testTimedExamIsTheNextStepWithoutOneInTheLastSevenDays(): void
    {
        $this->answerTools(rightCount: 7, at: self::TODAY);
        $this->excludeWrongToolsWithoutRegrade(rightCount: 7);
        $this->seeEnoughQuestionsForTheExam();

        $crawler = $this->client->request('GET', '/');

        self::assertCount(1, $crawler->filter('.next-step.next-step-timed-exam form.timed-start'));
        self::assertSame('–', $crawler->filter('.progress-exam dd')->first()->text());
        self::assertStringContainsString('you saw at least 100 questions', $crawler->filter('.next-step-text')->text());
        self::assertStringContainsString('or you closed no timed exam in the last 7 days.', $crawler->filter('.next-step-text')->text());
        self::assertSame('Borderline', $this->weakestRows($crawler)[0][2]);
    }

    public function testTrainingIsTheNextStepOfABeginnerWhoSawTooFewQuestionsForTheTimedExam(): void
    {
        $this->storeAttempt($this->entityManager, [[$this->questions['known'], ['known-a']]], AttemptMode::Training, at: new DateTimeImmutable(self::TODAY));

        $crawler = $this->client->request('GET', '/');

        self::assertCount(1, $crawler->filter('.next-step.next-step-training'));
        self::assertCount(0, $crawler->filter('.next-step form.timed-start'));
        self::assertSame('–', $crawler->filter('.progress-exam dd')->first()->text());
        self::assertStringContainsString(sprintf('The dashboard does not suggest the timed exam before you saw %d questions.', self::POOL), $crawler->filter('.next-step-text')->text());
        self::assertSame('No domain has 10 answered questions yet.', $crawler->filter('.weakest-topics .placeholder')->text());
    }

    public function testTrainingCardMakesNoExamPromiseWhenEnoughQuestionsAreSeenButAnExamIsRecent(): void
    {
        $this->seeEnoughQuestionsForTheExam();
        $this->answerTools(rightCount: 7, at: self::TODAY, mode: AttemptMode::TimedExam);
        $this->excludeWrongToolsWithoutRegrade(rightCount: 7);

        $crawler = $this->client->request('GET', '/');

        self::assertCount(1, $crawler->filter('.next-step.next-step-training'));
        self::assertStringNotContainsString('timed exam', $crawler->filter('.next-step-text')->text());
    }

    public function testTimedExamIsTheNextStepRightAfterAnExamWhenEveryRatedTopicIsReady(): void
    {
        $this->seeEnoughQuestionsForTheExam();
        $this->answerTools(rightCount: 10, at: self::TODAY, mode: AttemptMode::TimedExam);

        $crawler = $this->client->request('GET', '/');

        self::assertCount(1, $crawler->filter('.next-step.next-step-timed-exam'));
        self::assertSame(['Tool Design & MCP Integration', '10/10 (100%)', 'Ready'], $this->weakestRows($crawler)[0]);
    }

    public function testTrainingIsTheNextStepAfterARecentExamBelowThePassLineThoughEveryRatedTopicIsReady(): void
    {
        $this->seeEnoughQuestionsForTheExam();
        $this->answerTools(rightCount: 10, at: self::TODAY);
        $failedExam = [[$this->questions['known'], ['known-a']], [$this->questions['agentic'], null]];
        $this->storeAttempt($this->entityManager, $failedExam, AttemptMode::TimedExam, at: new DateTimeImmutable(self::TODAY));

        $crawler = $this->client->request('GET', '/');

        self::assertSame('50%', $crawler->filter('.progress-exam dd')->first()->text());
        self::assertSame(['Tool Design & MCP Integration', '10/10 (100%)', 'Ready'], $this->weakestRows($crawler)[0]);
        self::assertCount(1, $crawler->filter('.next-step.next-step-training'));
    }

    public function testTrainingIsTheNextStepAfterARecentExamWhileNoTopicIsRated(): void
    {
        $this->storeAttempt($this->entityManager, [[$this->questions['known'], ['known-a']]], AttemptMode::TimedExam, at: new DateTimeImmutable(self::TODAY));

        $crawler = $this->client->request('GET', '/');

        self::assertCount(1, $crawler->filter('.next-step.next-step-training'));
        self::assertSame('Start 10 training questions', $crawler->filter('.next-step button')->text());
        $this->client->submit($crawler->filter('.next-step form')->form());
        self::assertResponseRedirects('/quiz/q/1');
    }

    public function testWeakestTopicsHaveAPractiseButtonThatStartsATopicPractice(): void
    {
        $this->answerTools(rightCount: 7, at: self::TODAY);

        $crawler = $this->client->request('GET', '/');

        self::assertSame([['Tool Design & MCP Integration', '7/10 (70%)', 'Borderline']], $this->weakestRows($crawler));
        self::assertSame('10/10', $crawler->filter('.weakest-tool_design_mcp td[data-label="Seen"]')->text());
        $this->client->submit($crawler->filter('.weakest-tool_design_mcp form.topic-practise')->form());
        self::assertResponseRedirects('/quiz/q/1');
        $attemptId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        self::assertSame(['["tool_design_mcp"]'], $this->connection->fetchFirstColumn('SELECT topics FROM attempt WHERE id = ?', [$attemptId]));
    }

    public function testQuizInProgressCardNamesNoDomainOfAQuizOverEveryDomain(): void
    {
        $welcome = $this->client->request('GET', '/');
        $this->client->submit($welcome->filter('.next-step form')->form());

        $crawler = $this->client->request('GET', '/');

        self::assertStringContainsString('Training · 10 questions', $crawler->filter('.active-attempt p')->first()->text());
        self::assertCount(0, $crawler->filter('.active-attempt .attempt-topics'));
    }

    public function testQuizInProgressCardShowsTheDomainsOfTheQuiz(): void
    {
        $this->answerTools(rightCount: 7, at: self::TODAY);
        $rated = $this->client->request('GET', '/');
        $this->client->submit($rated->filter('.weakest-tool_design_mcp form.topic-practise')->form());

        $crawler = $this->client->request('GET', '/');

        self::assertSame('· Tool Design & MCP Integration', $crawler->filter('.active-attempt .attempt-topics')->text());
        self::assertStringContainsString('Training · Tool Design & MCP Integration · 10 questions', $crawler->filter('.active-attempt p')->first()->text());
    }

    public function testOpenQuizCardOfAQuizThatTheSessionDoesNotHoldShowsItsTopicsAndResume(): void
    {
        $this->answerTools(rightCount: 7, at: self::TODAY);
        $rated = $this->client->request('GET', '/');
        $this->client->submit($rated->filter('.weakest-tool_design_mcp form.topic-practise')->form());
        $this->client->restart();
        $this->logIn();

        $crawler = $this->client->request('GET', '/');

        self::assertSame('Open quiz', $crawler->filter('.active-attempt h2')->text());
        self::assertSame('· Tool Design & MCP Integration', $crawler->filter('.active-attempt .attempt-topics')->text());
        self::assertStringContainsString('Training · Tool Design & MCP Integration · 10 questions', $crawler->filter('.active-attempt p')->first()->text());
        self::assertSame('Resume', $crawler->filter('.active-attempt form[action="/quiz/resume"] button')->text());
        self::assertCount(0, $crawler->filter('.active-attempt a.btn'));
    }

    public function testWhileAQuizIsOpenItsContinueIsTheOnlyPrimaryButton(): void
    {
        $this->storeAttempt($this->entityManager, [[$this->questions['known'], ['known-a']]], AttemptMode::Training, at: new DateTimeImmutable(self::LAST_WEEK));
        $crawler = $this->client->request('GET', '/');
        self::assertSame(['Review 1 due question'], $crawler->filter('main .btn-primary')->each(static fn (Crawler $button): string => $button->text()));

        $this->client->submit($crawler->filter('.next-step form')->form());
        $open = $this->client->request('GET', '/');

        self::assertSame(['Continue'], $open->filter('main .btn-primary')->each(static fn (Crawler $button): string => $button->text()));
        self::assertCount(1, $open->filter('.next-step'));
        self::assertCount(1, $open->filter('.start-warning'));
    }

    /**
     * Stores one closed run over the ten Tool Design questions: the first ones right, the others wrong.
     */
    private function answerTools(int $rightCount, string $at, AttemptMode $mode = AttemptMode::Training): void
    {
        $answers = [];

        for ($number = 1; $number <= self::TOOLS_QUESTIONS; ++$number) {
            $letter = ($number <= $rightCount) ? 'a' : 'b';
            $answers[] = [$this->questions["tools{$number}"], ["tools{$number}-{$letter}"]];
        }

        $this->storeAttempt($this->entityManager, $answers, $mode, at: new DateTimeImmutable($at));
    }

    /**
     * Stores an excluded fix on the wrong Tool Design questions and skips the regrade that a saved fix runs: their answers
     * stay scored, but no drill, review or pool holds them.
     */
    private function excludeWrongToolsWithoutRegrade(int $rightCount): void
    {
        for ($number = $rightCount + 1; $number <= self::TOOLS_QUESTIONS; ++$number) {
            $fix = new QuestionFix($this->questions["tools{$number}"], FixStatus::Excluded, [], note: null, docUrl: null, now: new DateTimeImmutable(self::TODAY));
            $this->entityManager->persist($fix);
        }

        $this->entityManager->flush();
    }

    /**
     * Stores as many new Claude Code questions as the timed-exam step needs, with one closed run that gives each the
     * answer of the letter ("a" is the right one).
     */
    private function seeEnoughQuestionsForTheExam(string $at = self::TODAY, string $letter = 'a'): void
    {
        $answers = [];

        for ($number = 1; NextStepChooser::EXAM_MIN_SEEN >= $number; ++$number) {
            $question = $this->makeQuestion("seen{$number}", examTopic: ExamTopic::ClaudeCode);
            $this->entityManager->persist($question);
            $answers[] = [$question, ["seen{$number}-{$letter}"]];
        }

        $this->entityManager->flush();
        $this->storeAttempt($this->entityManager, $answers, AttemptMode::Training, at: new DateTimeImmutable($at));
    }

    /**
     * @return list<array{string, string, string}>
     */
    private function weakestRows(Crawler $crawler): array
    {
        return $crawler->filter('.weakest-topic')->each(static fn (Crawler $row): array => [
            $row->filter('th')->text(),
            $row->filter('.latest')->text(),
            $row->filter('.readiness-state')->text(),
        ]);
    }

    private function retireWrongTools(int $rightCount): void
    {
        for ($number = $rightCount + 1; self::TOOLS_QUESTIONS >= $number; ++$number) {
            $this->questions["tools{$number}"]->retire(new DateTimeImmutable(self::TODAY));
        }

        $this->entityManager->flush();
    }
}
