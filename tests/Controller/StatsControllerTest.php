<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Question;
use App\Enum\AttemptMode;
use App\Enum\AttemptStatus;
use App\Enum\Bank;
use App\Enum\ExamTopic;
use App\Tests\AttemptFactoryTrait;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\QuestionFactoryTrait;
use App\Tests\QuizBrowserTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;

final class StatsControllerTest extends WebTestCase
{
    use AttemptFactoryTrait;
    use ClockSensitiveTrait;
    use MigratedDatabaseTrait;
    use QuestionFactoryTrait;
    use QuizBrowserTrait;

    private EntityManagerInterface $entityManager;

    /** @var array<string, Question> */
    private array $questions = [];

    protected function setUp(): void
    {
        self::mockTime('2026-12-07 12:00:00');
        $this->client = self::createClient();
        $this->connection = $this->resetDatabase($this->client->getKernel());
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->questions = [
            'agentic' => $this->makeQuestion('agentic'),
            'tools' => $this->makeQuestion('tools', category: '2.1 Tool interfaces', examTopic: ExamTopic::ToolDesignMcp),
            'known' => $this->makeQuestion('known'),
        ];

        foreach ($this->questions as $question) {
            $this->entityManager->persist($question);
        }

        $this->entityManager->flush();
    }

    public function testPagesNeedTheLogin(): void
    {
        foreach (['/stats', '/weak'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseRedirects('/login', Response::HTTP_FOUND, $path);
        }
    }

    public function testTheMenuMarksTheCurrentPageAndTheSkipLinkTargetsTheMain(): void
    {
        $this->logIn();

        $crawler = $this->client->request('GET', '/weak');

        self::assertResponseIsSuccessful();
        self::assertSame(['Weak'], $crawler->filter('.site-nav a[aria-current]')->each(static fn ($link): string => $link->text()));
        self::assertSame('page', $crawler->filter('.site-nav a[aria-current]')->attr('aria-current'));
        self::assertSelectorExists('a.skip-link[href="#main"]');
        self::assertSelectorExists('main#main');
    }

    public function testStatsPageShowsTopicsGridExamsAndCoverageAndWritesNothing(): void
    {
        $this->logIn();
        $this->storeWrongAnswers();
        $this->storeAttempt($this->entityManager, [[$this->questions['known'], ['known-a']]], AttemptMode::TimedExam);
        $before = $this->snapshot();

        $crawler = $this->client->request('GET', '/stats');

        self::assertResponseIsSuccessful();
        self::assertSame($before, $this->snapshot());
        self::assertSame('2/3 (66%)', $crawler->filter('.topic-agentic_architecture .all-time')->text());
        self::assertSame('0/1 (0%)', $crawler->filter('.topic-tool_design_mcp .all-time')->text());
        self::assertSame('1/2 (50%)', $crawler->filter('.topic-agentic_architecture .latest')->text());
        self::assertSame('Not enough data', $crawler->filter('.topic-agentic_architecture .readiness .readiness-state.is-no-data')->text());
        self::assertStringContainsString('at risk below 67%, ready from 77%, and no state below 10 questions', $crawler->filter('.readiness-hint')->text());
        self::assertCount(5, $crawler->filter('.stats-topics .topic-row'));
        self::assertCount(2, $crawler->filter('.week-cell[data-week="2026-W50"].is-failing'));
        self::assertCount(1, $crawler->filter('.exam-score'));
        self::assertCount(1, $crawler->filter('.stats-exams svg.columns line.bar-mark'));
        self::assertSame('2/2 (100%)', $crawler->filter('.coverage-agentic_architecture .coverage')->text());
        self::assertCount(0, $crawler->filter('script:not([src^="/assets/js/"])'));
    }

    public function testStatsPageSaysThatThePassLineIsAnEstimateOfTheScaledScoreOfTheRealExam(): void
    {
        $this->logIn();
        $this->storeWrongAnswers();

        $crawler = $this->client->request('GET', '/stats');

        self::assertSame(
            'The line is 72% of right answers: an estimate of the pass mark. The real exam passes at 720 of 1000 on a scaled score and publishes no percent.',
            $crawler->filter('.stats-exams .hint')->text(),
        );
        self::assertStringContainsString('Readiness is an estimate against the 72% pass line', $crawler->filter('.readiness-hint')->text());
        self::assertStringContainsString('Green: at or above the 72% line.', $crawler->filter('.stats-weeks .hint')->text());
    }

    public function testStatsPageNamesTheFiveDomainsInTheExamOrder(): void
    {
        $this->logIn();
        $this->storeWrongAnswers();

        $crawler = $this->client->request('GET', '/stats');

        $labels = [
            'Agentic Architecture & Orchestration',
            'Tool Design & MCP Integration',
            'Claude Code Configuration & Workflows',
            'Prompt Engineering & Structured Output',
            'Context Management & Reliability',
        ];
        self::assertSame($labels, $crawler->filter('.stats-topics .topic-row th')->each(static fn (Crawler $cell): string => $cell->text()));
        self::assertSame($labels, $crawler->filter('.stats-coverage .coverage-row th')->each(static fn (Crawler $cell): string => $cell->text()));
        $titles = $crawler->filter('main section.card h2')->each(static fn (Crawler $title): string => $title->text());
        self::assertSame(['Accuracy per domain', 'Domain by week', 'Timed exams', 'Per category', 'Single vs multiple answers', 'Coverage per domain'], $titles);
    }

    public function testPerTaskStatementSectionGroupsTheCategoriesOfEachBank(): void
    {
        $this->logIn();
        $private = $this->makeQuestion('private1', bank: Bank::Private, category: '5.2 Escalation');
        $this->entityManager->persist($private);
        $this->entityManager->flush();
        $this->storeWrongAnswers();
        $this->storeAttempt($this->entityManager, [[$private, ['private1-a']]], AttemptMode::Training);

        $crawler = $this->client->request('GET', '/stats');

        self::assertSame('Per category', $crawler->filter('.stats-banks h2')->text());
        self::assertSame('Open a bank to see its categories: the task statements or objectives of the exam guide.', $crawler->filter('.stats-banks .hint')->text());
        $banks = $crawler->filter('.stats-banks details.bank-details')->each(static fn (Crawler $bank): array => [
            $bank->filter('.bank-name')->text(),
            $bank->filter('.bank-accuracy')->text(),
            $bank->filter('.category-row')->each(static fn (Crawler $row): string => $row->filter('td')->eq(0)->text() . ': ' . $row->filter('td')->eq(1)->text()),
        ]);
        self::assertSame(
            [
                ['▾Claude Architect', '1/3 (33%)', ['1.1 Agentic loops: 1/2 (50%)', '2.1 Tool interfaces: 0/1 (0%)']],
                ['▾Private packs', '1/1 (100%)', ['5.2 Escalation: 1/1 (100%)']],
            ],
            $banks,
        );
    }

    public function testWeakListAndItsTopicFilter(): void
    {
        $this->logIn();
        $this->storeWrongAnswers();

        $all = $this->client->request('GET', '/weak');
        $tools = $this->client->request('GET', '/weak?topic=tool_design_mcp');

        self::assertResponseIsSuccessful();
        self::assertCount(2, $all->filter('.weak-row'));
        self::assertCount(1, $tools->filter('.weak-row'));
        self::assertSame('tool_design_mcp', $tools->filter('form.drill-form input[name="topic"]')->attr('value'));
    }

    public function testTopicSentAsAListShowsTheUnfilteredWeakList(): void
    {
        $this->logIn();
        $this->storeWrongAnswers();

        $crawler = $this->client->request('GET', '/weak?topic[]=tool_design_mcp');

        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('.weak-row'));
    }

    public function testDrillStartsATrainingStyleAttemptOverTheWeakQuestionsOfTheTopic(): void
    {
        $this->logIn();
        $this->storeWrongAnswers();
        $token = $this->tokenFromPage('/weak', 'form.drill-form input[name="_token"]');

        $this->client->request('POST', '/drill', ['_token' => $token, 'topic' => 'tool_design_mcp', 'length' => '']);

        self::assertResponseRedirects('/quiz/q/1');
        $attemptId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        $attempt = $this->attemptRow($attemptId);
        self::assertSame([AttemptMode::Drill->value, AttemptStatus::Active->value, 1], [$attempt['mode'], $attempt['status'], $attempt['length']]);
        self::assertSame([$this->questions['tools']->getId()], $this->connection->fetchFirstColumn('SELECT question_id FROM attempt_item WHERE attempt_id = ?', [$attemptId]));
        $this->client->request('GET', '/quiz/q/1');
        self::assertResponseIsSuccessful();
    }

    public function testNewStartFinishesAnAnsweredDrillIntoTheWeakListAndAbandonsAnUnansweredOne(): void
    {
        $this->logIn();
        $this->storeWrongAnswers();
        $token = $this->tokenFromPage('/weak', 'form.drill-form input[name="_token"]');
        $this->client->request('POST', '/drill', ['_token' => $token, 'topic' => 'tool_design_mcp', 'length' => '']);
        $firstId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        $this->attemptId = $firstId;
        $this->answer(1, $this->correctKeys(1));
        $streakWhileOpen = $this->toolsRightStreak();

        $this->client->request('POST', '/drill', ['_token' => $token, 'topic' => '', 'length' => '']);

        $first = $this->attemptRow($firstId);
        self::assertSame([AttemptStatus::Finished->value, 1, 1], [$first['status'], $first['scored_count'], $first['correct_count']]);
        self::assertSame(['0/2', '1/2'], [$streakWhileOpen, $this->toolsRightStreak()]);
        $secondId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        self::assertSame(AttemptStatus::Active->value, $this->attemptRow($secondId)['status']);
        $this->client->request('POST', '/drill', ['_token' => $token, 'topic' => '', 'length' => '']);
        self::assertSame(AttemptStatus::Abandoned->value, $this->attemptRow($secondId)['status']);
    }

    public function testDrillStartsOverTheQuestionsThatAreWeakAfterTheOpenRunCloses(): void
    {
        $this->logIn();
        $this->storeWrongAnswers();
        $this->storeRightToolsAnswer();
        $token = $this->tokenFromPage('/weak', 'form.drill-form input[name="_token"]');
        $this->client->request('POST', '/drill', ['_token' => $token, 'topic' => 'tool_design_mcp', 'length' => '']);
        $this->attemptId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        $this->answer(1, $this->correctKeys(1));

        $this->client->request('POST', '/drill', ['_token' => $token, 'topic' => '', 'length' => '']);

        self::assertResponseRedirects('/quiz/q/1');
        $newId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        self::assertNotSame($this->attemptId, $newId);
        self::assertSame(AttemptStatus::Finished->value, $this->attemptRow($this->attemptId)['status']);
        self::assertSame([$this->questions['agentic']->getId()], $this->connection->fetchFirstColumn('SELECT question_id FROM attempt_item WHERE attempt_id = ?', [$newId]));
    }

    public function testStartOnlyClosesTheOpenDrillWhenItLeftNoWeakQuestion(): void
    {
        $this->logIn();
        $this->storeWrongAnswers();
        $this->storeRightToolsAnswer();
        $token = $this->tokenFromPage('/weak', 'form.drill-form input[name="_token"]');
        $this->client->request('POST', '/drill', ['_token' => $token, 'topic' => 'tool_design_mcp', 'length' => '']);
        $this->attemptId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        $this->answer(1, $this->correctKeys(1));

        $this->client->request('POST', '/drill', ['_token' => $token, 'topic' => 'tool_design_mcp', 'length' => '']);

        self::assertResponseRedirects('/weak');
        self::assertSame($this->attemptId, $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt'));
        self::assertSame(AttemptStatus::Finished->value, $this->attemptRow($this->attemptId)['status']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-error', 'No weak question is left to drill.');
    }

    public function testOpenQuizHintShowsOnlyBesideAnEnabledDrillButton(): void
    {
        $this->logIn();
        $this->storeAttempt($this->entityManager, [[$this->questions['known'], ['known-a']]], AttemptMode::Training, AttemptStatus::Active);

        $empty = $this->client->request('GET', '/weak');
        $this->storeWrongAnswers();
        $filled = $this->client->request('GET', '/weak');

        self::assertCount(1, $empty->filter('form.drill-form button[disabled]'));
        self::assertCount(0, $empty->filter('.start-warning'));
        self::assertCount(0, $filled->filter('form.drill-form button[disabled]'));
        self::assertStringContainsString('Starting a drill finishes it and keeps your answers.', $filled->filter('.start-warning')->text());
    }

    public function testIDontKnowInADrillShowsTheAnswerAndResetsTheRightStreak(): void
    {
        $this->logIn();
        $this->storeWrongAnswers();
        $this->storeRightToolsAnswer();
        $streakBefore = $this->toolsRightStreak();
        $token = $this->tokenFromPage('/weak', 'form.drill-form input[name="_token"]');
        $this->client->request('POST', '/drill', ['_token' => $token, 'topic' => 'tool_design_mcp', 'length' => '']);
        $this->attemptId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');

        $this->answer(1, [], ['go' => 'unknown']);

        self::assertResponseRedirects('/quiz/q/1/feedback');
        $crawler = $this->client->followRedirect();
        self::assertSame('Not known', $crawler->filter('.verdict-banner .verdict')->text());
        $this->client->submit($crawler->filter('.actions form')->form());
        $attempt = $this->attemptRow($this->attemptId);
        self::assertSame([AttemptStatus::Finished->value, 1, 0], [$attempt['status'], $attempt['scored_count'], $attempt['correct_count']]);
        self::assertSame(['1/2', '0/2'], [$streakBefore, $this->toolsRightStreak()]);
    }

    public function testDrillTakesAllTopicsAndTheGivenLength(): void
    {
        $this->logIn();
        $this->storeWrongAnswers();
        $token = $this->tokenFromPage('/weak', 'form.drill-form input[name="_token"]');

        $this->client->request('POST', '/drill', ['_token' => $token, 'topic' => '', 'length' => '1']);
        $length = $this->attemptRow($this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt'))['length'];
        $this->client->request('POST', '/drill', ['_token' => $token, 'topic' => '']);
        $defaultLength = $this->attemptRow($this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt'))['length'];

        self::assertSame([1, 2], [$length, $defaultLength]);
    }

    public function testDrillReadsATopicAndALengthSentAsListsAsEmpty(): void
    {
        $this->logIn();
        $this->storeWrongAnswers();
        $token = $this->tokenFromPage('/weak', 'form.drill-form input[name="_token"]');

        $this->client->request('POST', '/drill', ['_token' => $token, 'topic' => ['tool_design_mcp'], 'length' => ['1']]);

        self::assertResponseRedirects('/quiz/q/1');
        self::assertSame(2, $this->attemptRow($this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt'))['length']);
    }

    public function testDrillIsRefusedWithoutWeakQuestionsWithABadFieldOrWithoutToken(): void
    {
        $this->logIn();
        $token = $this->tokenFromPage('/weak', 'form.drill-form input[name="_token"]');
        $cases = [
            'no weak question' => ['_token' => $token],
            'unknown topic' => ['_token' => $token, 'topic' => 'cooking'],
            'length too long' => ['_token' => $token, 'length' => '201'],
            'length not a number' => ['_token' => $token, 'length' => '1e1'],
        ];

        foreach ($cases as $case => $fields) {
            $this->client->request('POST', '/drill', $fields);
            self::assertResponseRedirects('/weak', Response::HTTP_FOUND, $case);
        }

        $this->client->request('POST', '/drill', []);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM attempt'));
    }

    public function testDrillGetIsNotAllowed(): void
    {
        $this->logIn();

        $this->client->request('GET', '/drill');

        self::assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED);
    }

    private function storeWrongAnswers(): void
    {
        $this->storeAttempt(
            $this->entityManager,
            [[$this->questions['agentic'], ['agentic-b']], [$this->questions['tools'], ['tools-b']], [$this->questions['known'], ['known-a']]],
            AttemptMode::Training,
            at: new DateTimeImmutable('2026-12-06 22:30:00'),
        );
    }

    private function storeRightToolsAnswer(): void
    {
        $this->storeAttempt(
            $this->entityManager,
            [[$this->questions['tools'], ['tools-a']]],
            AttemptMode::Training,
            at: new DateTimeImmutable('2026-12-06 23:30:00'),
        );
    }

    private function toolsRightStreak(): string
    {
        $crawler = $this->client->request('GET', '/weak?topic=tool_design_mcp');

        return $crawler->filter('.weak-row td[data-label="Right since"]')->text();
    }
}
