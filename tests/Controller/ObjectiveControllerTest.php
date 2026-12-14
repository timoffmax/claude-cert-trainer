<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Question;
use App\Entity\QuestionFix;
use App\Enum\AttemptMode;
use App\Enum\Bank;
use App\Enum\CheckVerdict;
use App\Enum\ExamTopic;
use App\Enum\FixStatus;
use App\Quiz\QuizSetup;
use App\Tests\AttemptFactoryTrait;
use App\Tests\CheckFactoryTrait;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\QuestionFactoryTrait;
use App\Tests\QuizBrowserTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;

/** The study page per task statement or objective and its "Practise" button. */
final class ObjectiveControllerTest extends WebTestCase
{
    use AttemptFactoryTrait;
    use CheckFactoryTrait;
    use MigratedDatabaseTrait;
    use QuestionFactoryTrait;
    use QuizBrowserTrait;

    private const string LOOPS = '1.1 Agentic loops';

    private const string ORCHESTRATION = '1.2 Orchestration';

    /** Sorts after 1.2 by its number, before it by its text. */
    private const string TENTH = '1.10 Escalation';

    private const string TOOLS = '2.1 Tool interfaces';

    private const string DEVELOPER_CATEGORY = '1.1 Architecture and runtime selection';

    private const string AGENTIC = 'agentic_architecture';

    private const string TOOLS_TOPIC = 'tool_design_mcp';

    private const string LOOPS_DOC = 'https://platform.claude.com/docs/en/agent-sdk/agent-loop';

    private const string TOOLS_DOC = 'https://platform.claude.com/docs/en/agents-and-tools/tool-use/define-tools';

    private const string FIXED_DOC = 'https://platform.claude.com/docs/en/build-with-claude/handling-stop-reasons';

    /** More questions of the first category, so that it holds more than a practice asks. */
    private const int EXTRA_LOOPS = 10;

    private const string ERROR_NO_QUESTION = 'No question of this task statement matches. Pick one from the list.';

    private EntityManagerInterface $entityManager;

    /** @var array<string, Question> */
    private array $questions = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->connection = $this->resetDatabase($this->client->getKernel());
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->seedQuestions();
    }

    public function testThePagesNeedTheLogin(): void
    {
        $this->client->request('GET', '/objectives');
        self::assertResponseRedirects('/login', Response::HTTP_FOUND);

        $this->client->request('POST', '/objectives/practise');
        self::assertResponseRedirects('/login', Response::HTTP_FOUND);
    }

    public function testThePageListsTheCategoriesByDomainInNaturalOrderAndWritesNothing(): void
    {
        $this->logIn();
        $before = $this->snapshot();

        $crawler = $this->client->request('GET', '/objectives');

        self::assertResponseIsSuccessful();
        self::assertSame($before, $this->snapshot());
        self::assertSame('Study by task statement', $crawler->filter('h1')->text());
        self::assertSame(['Study'], $crawler->filter('.site-nav a[aria-current="page"]')->each(static fn (Crawler $link): string => $link->text()));
        self::assertSame(
            ['Agentic Architecture & Orchestration (27%)', 'Tool Design & MCP Integration (18%)'],
            $crawler->filter('.study-domain h2')->each(static fn (Crawler $title): string => $title->text()),
        );
        self::assertSame([self::LOOPS, self::ORCHESTRATION, self::TENTH], $this->rowNames($crawler, ExamTopic::AgenticArchitecture));
        self::assertSame([self::TOOLS], $this->rowNames($crawler, ExamTopic::ToolDesignMcp));
        self::assertSame('0/13 seen', $this->row($crawler, self::LOOPS)->filter('.objective-coverage')->text());
        self::assertSame('–', $this->row($crawler, self::LOOPS)->filter('.objective-accuracy')->text());
        self::assertCount(0, $crawler->filter('.start-warning'));
    }

    public function testTheOtherCertificationsCategoriesAreNotListed(): void
    {
        $this->logIn();

        $crawler = $this->client->request('GET', '/objectives');

        self::assertCount(0, $this->rowsNamed($crawler, self::DEVELOPER_CATEGORY));
    }

    public function testEachCategoryListsItsHttpDocLinksMostCitedFirstAndAFixLinkReplacesTheBankLink(): void
    {
        $this->logIn();
        $fix = new QuestionFix($this->questions['orchestration2'], FixStatus::Disputed, [], note: null, docUrl: self::FIXED_DOC, now: new DateTimeImmutable('2026-12-07 10:00:00'));
        $this->entityManager->persist($fix);
        $this->entityManager->flush();

        $crawler = $this->client->request('GET', '/objectives');
        $links = $this->row($crawler, self::ORCHESTRATION)->filter('.objective-links a');

        self::assertSame([self::TOOLS_DOC, self::FIXED_DOC], $links->extract(['href']));
        self::assertSame(['noopener noreferrer', 'noopener noreferrer'], $links->extract(['rel']));
        self::assertSame(
            ['platform.claude.com/docs/en/agents-and-tools/tool-use/define-tools (2 questions)', 'platform.claude.com/docs/en/build-with-claude/handling-stop-reasons (1 question)'],
            $this->row($crawler, self::ORCHESTRATION)->filter('.objective-links li')->each(static fn (Crawler $item): string => $item->text()),
        );
        self::assertSame([self::LOOPS_DOC], $this->row($crawler, self::LOOPS)->filter('.objective-links a')->extract(['href']));
        self::assertSame('No question of this task statement has a documentation link.', $this->row($crawler, self::TENTH)->filter('.objective-no-links')->text());
    }

    public function testCoverageAndAccuracyCountTheScoredAnswersOfClosedAttempts(): void
    {
        $this->logIn();
        $tools = $this->questions['tools1'];
        $orchestration = $this->questions['orchestration1'];
        $this->storeAttempt($this->entityManager, [[$tools, ['tools1-a']], [$orchestration, ['orchestration1-b']]], AttemptMode::Training);
        $this->storeAttempt($this->entityManager, [[$tools, ['tools1-b']]], AttemptMode::Training);

        $crawler = $this->client->request('GET', '/objectives');

        self::assertSame('1/3 seen', $this->row($crawler, self::TOOLS)->filter('.objective-coverage')->text());
        self::assertSame('1/2 (50%)', $this->row($crawler, self::TOOLS)->filter('.objective-accuracy')->text());
        self::assertSame('1/3 seen', $this->row($crawler, self::ORCHESTRATION)->filter('.objective-coverage')->text());
        self::assertSame('0/1 (0%)', $this->row($crawler, self::ORCHESTRATION)->filter('.objective-accuracy')->text());
    }

    public function testCoverageLeavesOutAQuestionWithADisputedFix(): void
    {
        $this->logIn();
        $tools = $this->questions['tools1'];
        $fix = new QuestionFix($this->questions['tools2'], FixStatus::Disputed, [], note: null, docUrl: null, now: new DateTimeImmutable('2026-12-07 10:00:00'));
        $this->entityManager->persist($fix);
        $this->entityManager->flush();
        $this->storeAttempt($this->entityManager, [[$tools, ['tools1-a']]], AttemptMode::Training);

        $crawler = $this->client->request('GET', '/objectives');

        self::assertSame('1/2 seen', $this->row($crawler, self::TOOLS)->filter('.objective-coverage')->text());
    }

    public function testPractiseStartsATrainingRunOverTheCategoryFromEveryBank(): void
    {
        $this->logIn();
        $crawler = $this->client->request('GET', '/objectives');

        $this->client->submit($this->row($crawler, self::TOOLS)->filter('form.objective-practise')->form());

        self::assertResponseRedirects('/quiz/q/1');
        $attemptId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        $attempt = $this->attemptRow($attemptId);
        self::assertSame('training', $attempt['mode']);
        self::assertSame('["tool_design_mcp"]', $attempt['topics']);
        self::assertSame(3, $attempt['length']);
        self::assertSame(['claude-architect:tools1', 'claude-architect:tools2', 'private:mine:own-tools'], $this->questionKeys($attemptId));

        $this->client->followRedirect();

        self::assertResponseIsSuccessful();
    }

    public function testPractiseAsksAtMostTheDefaultLengthOfALargeCategory(): void
    {
        $this->logIn();

        $this->client->request('POST', '/objectives/practise', ['_token' => $this->practiseToken(), 'topic' => self::AGENTIC, 'category' => self::LOOPS]);

        self::assertResponseRedirects('/quiz/q/1');
        $attemptId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        self::assertSame(QuizSetup::DEFAULT_LENGTH, $this->attemptRow($attemptId)['length']);
        self::assertSame(['agentic_architecture'], array_keys($this->domainCounts($attemptId)));
    }

    public function testPractiseTakesTheUnseenQuestionsFirst(): void
    {
        $this->logIn();
        $answered = [$this->questions['loops1'], $this->questions['loops2'], $this->questions['loops3']];
        $this->storeAttempt($this->entityManager, array_map(static fn (Question $question): array => [$question, [$question->getAnswers()[0]['key']]], $answered), AttemptMode::Training);

        $this->client->request('POST', '/objectives/practise', ['_token' => $this->practiseToken(), 'topic' => self::AGENTIC, 'category' => self::LOOPS]);

        $keys = $this->questionKeys($this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt'));
        self::assertCount(QuizSetup::DEFAULT_LENGTH, $keys);
        self::assertSame([], array_intersect($keys, ['claude-architect:loops1', 'claude-architect:loops2', 'claude-architect:loops3']));
    }

    public function testPractiseKeepsADoubtedQuestion(): void
    {
        $this->logIn();
        $this->storeCheck($this->questions['tools1'], CheckVerdict::Wrong, 10);

        $this->client->request('POST', '/objectives/practise', ['_token' => $this->practiseToken(), 'topic' => self::TOOLS_TOPIC, 'category' => self::TOOLS]);

        $attemptId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        self::assertSame(0, $this->intCell($this->attemptRow($attemptId), 'skips_doubted'));
        self::assertContains('claude-architect:tools1', $this->questionKeys($attemptId));
    }

    public function testANameTwoDomainsShareIsOneRowAndOnePracticeEach(): void
    {
        $this->logIn();
        $this->entityManager->persist($this->makeQuestion('mine:agentic-tools', bank: Bank::Private, category: self::TOOLS));
        $this->entityManager->flush();

        $crawler = $this->client->request('GET', '/objectives');

        self::assertSame([self::LOOPS, self::ORCHESTRATION, self::TENTH, self::TOOLS], $this->rowNames($crawler, ExamTopic::AgenticArchitecture));

        $this->client->submit($crawler->filter('.study-tool_design_mcp .objective-row form.objective-practise')->form());

        $attemptId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        self::assertSame('["tool_design_mcp"]', $this->attemptRow($attemptId)['topics']);
        self::assertSame(['claude-architect:tools1', 'claude-architect:tools2', 'private:mine:own-tools'], $this->questionKeys($attemptId));
    }

    public function testPractiseLeavesOutAnExcludedQuestion(): void
    {
        $this->logIn();
        $fix = new QuestionFix($this->questions['tools2'], FixStatus::Excluded, [], note: null, docUrl: null, now: new DateTimeImmutable('2026-12-07 10:00:00'));
        $this->entityManager->persist($fix);
        $this->entityManager->flush();

        $this->client->request('POST', '/objectives/practise', ['_token' => $this->practiseToken(), 'topic' => self::TOOLS_TOPIC, 'category' => self::TOOLS]);

        $attemptId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        self::assertSame(['claude-architect:tools1', 'private:mine:own-tools'], $this->questionKeys($attemptId));
    }

    public function testPractiseClosesTheOpenQuizAndThePageWarnsAboutIt(): void
    {
        $this->logIn();
        $openId = $this->startQuiz(['mode' => 'training']);

        $crawler = $this->client->request('GET', '/objectives');

        self::assertStringContainsString('Starting a practice abandons it.', $crawler->filter('.start-warning')->text());

        $this->client->request('POST', '/objectives/practise', ['_token' => $this->practiseToken(), 'topic' => self::TOOLS_TOPIC, 'category' => self::TOOLS]);

        self::assertResponseRedirects('/quiz/q/1');
        self::assertSame('abandoned', $this->attemptRow($openId)['status']);
    }

    public function testPractiseRefusesAnUnknownNameOrDomainAndAnotherCertificationsCategoryWithoutAWrite(): void
    {
        $this->logIn();
        $token = $this->practiseToken();
        $before = $this->snapshot();

        $posts = [
            ['topic' => self::TOOLS_TOPIC, 'category' => 'nope'],
            ['topic' => self::TOOLS_TOPIC, 'category' => [self::TOOLS]],
            ['topic' => self::TOOLS_TOPIC, 'category' => ''],
            ['category' => self::TOOLS],
            ['topic' => 'nope', 'category' => self::TOOLS],
            ['topic' => self::AGENTIC, 'category' => self::TOOLS],
            ['topic' => 'dev_agents_workflows', 'category' => self::DEVELOPER_CATEGORY],
        ];

        foreach ($posts as $fields) {
            $this->client->request('POST', '/objectives/practise', ['_token' => $token] + $fields);

            self::assertResponseRedirects('/objectives');
            self::assertSame(self::ERROR_NO_QUESTION, $this->client->followRedirect()->filter('.alert-error')->text());
        }

        self::assertSame($before, $this->snapshot());
    }

    public function testANumericCategoryNameOfAPrivatePackIsListedAndPractised(): void
    {
        $this->logIn();
        $this->entityManager->persist($this->makeQuestion('mine:numbered', bank: Bank::Private, category: '12', examTopic: ExamTopic::ToolDesignMcp));
        $this->entityManager->flush();

        $crawler = $this->client->request('GET', '/objectives');

        self::assertSame([self::TOOLS, '12'], $this->rowNames($crawler, ExamTopic::ToolDesignMcp));

        $this->client->submit($this->row($crawler, '12')->filter('form.objective-practise')->form());

        self::assertResponseRedirects('/quiz/q/1');
        self::assertSame(['private:mine:numbered'], $this->questionKeys($this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt')));
    }

    public function testPractiseMatchesANameWhoseLineBreaksTheBrowserSendsAsCrlf(): void
    {
        $this->logIn();
        $this->entityManager->persist($this->makeQuestion('mine:folded', bank: Bank::Private, category: "3.4 Caching\n", examTopic: ExamTopic::ToolDesignMcp));
        $this->entityManager->persist($this->makeQuestion('mine:windows', bank: Bank::Private, category: "3.5 Hooks\r\n", examTopic: ExamTopic::ToolDesignMcp));
        $this->entityManager->flush();

        foreach (["3.4 Caching\r\n" => 'private:mine:folded', "3.5 Hooks\r\n" => 'private:mine:windows'] as $posted => $key) {
            $this->client->request('POST', '/objectives/practise', ['_token' => $this->practiseToken(), 'topic' => self::TOOLS_TOPIC, 'category' => $posted]);

            self::assertResponseRedirects('/quiz/q/1');
            self::assertSame([$key], $this->questionKeys($this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt')));
        }
    }

    public function testPractiseRefusesAPageOfAnotherCertification(): void
    {
        $this->logIn();
        $before = $this->snapshot();

        $this->client->request('POST', '/objectives/practise', ['_token' => $this->practiseToken(), 'topic' => self::TOOLS_TOPIC, 'category' => self::TOOLS, 'certification' => 'ccdv-f']);

        self::assertResponseRedirects('/objectives');
        self::assertSame('The certification changed. Check the page and start again.', $this->client->followRedirect()->filter('.alert-error')->text());
        self::assertSame($before, $this->snapshot());
    }

    public function testPractiseIsAPostWithItsOwnCsrfToken(): void
    {
        $this->logIn();
        $before = $this->snapshot();

        $this->client->request('GET', '/objectives/practise');
        self::assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED);
        $this->client->request('POST', '/objectives/practise', ['_token' => 'not-the-token', 'topic' => self::TOOLS_TOPIC, 'category' => self::TOOLS]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $quizToken = $this->tokenFromPage('/stats', 'form.topic-practise input[name="_token"]');
        $this->client->request('POST', '/objectives/practise', ['_token' => $quizToken, 'topic' => self::TOOLS_TOPIC, 'category' => self::TOOLS]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame($before, $this->snapshot());
    }

    private function practiseToken(): string
    {
        return $this->tokenFromPage('/objectives', 'form.objective-practise input[name="_token"]');
    }

    /**
     * @return list<string>
     */
    private function rowNames(Crawler $crawler, ExamTopic $topic): array
    {
        return $crawler->filter(".study-{$topic->value} .objective-row .objective-name")->each(static fn (Crawler $name): string => ltrim($name->text(), '▾'));
    }

    private function row(Crawler $crawler, string $name): Crawler
    {
        $rows = $this->rowsNamed($crawler, $name);
        self::assertCount(1, $rows, $name);

        return $rows;
    }

    private function rowsNamed(Crawler $crawler, string $name): Crawler
    {
        return $crawler->filter('.objective-row')->reduce(static fn (Crawler $row): bool => "▾{$name}" === $row->filter('.objective-name')->text());
    }

    /**
     * @return list<string>
     */
    private function questionKeys(int $attemptId): array
    {
        $keys = $this->connection->fetchFirstColumn('SELECT q.stable_key FROM attempt_item i JOIN question q ON q.id = i.question_id WHERE i.attempt_id = ? ORDER BY q.stable_key', [$attemptId]);

        return array_map(static fn (mixed $key): string => is_string($key) ? $key : '', $keys);
    }

    private function seedQuestions(): void
    {
        $this->questions = [
            'loops1' => $this->makeQuestion('loops1', docUrl: self::LOOPS_DOC),
            'loops2' => $this->makeQuestion('loops2', docUrl: 'javascript:alert(1)'),
            'loops3' => $this->makeQuestion('loops3'),
            'orchestration1' => $this->makeQuestion('orchestration1', category: self::ORCHESTRATION, docUrl: self::TOOLS_DOC),
            'orchestration2' => $this->makeQuestion('orchestration2', category: self::ORCHESTRATION, docUrl: self::TOOLS_DOC),
            'orchestration3' => $this->makeQuestion('orchestration3', category: self::ORCHESTRATION, docUrl: self::TOOLS_DOC),
            'tenth' => $this->makeQuestion('tenth', category: self::TENTH),
            'tools1' => $this->makeQuestion('tools1', category: self::TOOLS, examTopic: ExamTopic::ToolDesignMcp),
            'tools2' => $this->makeQuestion('tools2', category: self::TOOLS, examTopic: ExamTopic::ToolDesignMcp),
            'own-tools' => $this->makeQuestion('mine:own-tools', bank: Bank::Private, category: self::TOOLS, examTopic: ExamTopic::ToolDesignMcp),
            'developer' => $this->makeQuestion('developer', category: self::DEVELOPER_CATEGORY, examTopic: ExamTopic::DevAgentsWorkflows),
        ];

        for ($index = 1; $index <= self::EXTRA_LOOPS; ++$index) {
            $this->questions["more{$index}"] = $this->makeQuestion("more{$index}");
        }

        foreach ($this->questions as $question) {
            $this->entityManager->persist($question);
        }

        $this->entityManager->flush();
    }
}
