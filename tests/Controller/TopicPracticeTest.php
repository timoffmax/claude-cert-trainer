<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Enum\Bank;
use App\Enum\Certification;
use App\Enum\ExamTopic;
use App\Quiz\QuizSetup;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\QuestionFactoryTrait;
use App\Tests\QuizBrowserTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;

/** The exam domains of the setup form, the "?topic=" link of the setup page and the "Practise" button of the stats page. */
final class TopicPracticeTest extends WebTestCase
{
    use MigratedDatabaseTrait;
    use QuestionFactoryTrait;
    use QuizBrowserTrait;

    private const array TRAINING = ['mode' => 'training'];

    private const string KEYS_SQL = 'SELECT q.stable_key FROM attempt_item i JOIN question q ON q.id = i.question_id WHERE i.attempt_id = ? ORDER BY q.stable_key';

    private const string AGENTIC = 'agentic_architecture';

    private const string TOOLS = 'tool_design_mcp';

    private const string CODE = 'claude_code';

    /** The domain the seed gives no question. */
    private const string EMPTY_DOMAIN = 'context_management';

    private const string AGENTIC_LABEL = 'Agentic Architecture & Orchestration';

    private const string TOOLS_LABEL = 'Tool Design & MCP Integration';

    private const string CODE_LABEL = 'Claude Code Configuration & Workflows';

    private const array TOOLS_KEYS = ['claude-architect:tools1', 'claude-architect:tools2', 'private:mine:own-tools'];

    private const array CODE_KEYS = ['claude-architect:code1', 'claude-architect:code2'];

    private const array AGENTIC_KEYS = ['claude-architect:agentic1', 'claude-architect:agentic2', 'claude-architect:agentic3', 'private:mine:own-agentic'];

    /** More questions of the first domain, so that the domain holds more than a practice asks. */
    private const int EXTRA_AGENTIC = 8;

    private const int DOMAIN_COUNT = 5;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->connection = $this->resetDatabase($this->client->getKernel());
        $this->seedQuestions();
        $this->logIn();
    }

    public function testTheDomainsStepOffersEveryDomainWithItsWeightInAnOptionalList(): void
    {
        $crawler = $this->client->request('GET', '/quiz/new');
        $topics = $crawler->filter('#setup-step-2 fieldset[data-wizard-topics]');

        self::assertCount(1, $topics);
        self::assertCount(0, $crawler->filter('form.setup-form details'));
        self::assertSame(array_column(ExamTopic::of(Certification::ClaudeArchitect), 'value'), $topics->filter('input[type="checkbox"][name="topics[]"]')->extract(['value']));
        self::assertSame(self::TOOLS_LABEL, $topics->filter('input[value="tool_design_mcp"]')->attr('data-label'));
        self::assertSame($this->labelsWithWeights(), $topics->filter('label.choice')->each(static fn (Crawler $label): string => $label->text()));
        self::assertStringContainsString('in the proportions of the real exam (27%, 18%, 20%, 20%, 15%)', $topics->filter('#setup-topics-hint')->text());
        self::assertCount(0, $topics->filter('input[checked]'));
        self::assertSame('(optional, all)', $topics->filter('[data-wizard-topic-count]')->text());
        self::assertNull($topics->attr('data-wizard-required'));
        self::assertCount(1, $crawler->filter('[data-wizard-summary-row="topics"] [data-wizard-goto="2"][data-wizard-return]'));
    }

    public function testATickedDomainLimitsThePoolAndIsStoredOnTheAttempt(): void
    {
        $attemptId = $this->startQuiz(self::TRAINING + ['topics' => [self::TOOLS]]);

        self::assertSame(self::TOOLS_KEYS, $this->questionKeys($attemptId));
        self::assertSame('["tool_design_mcp"]', $this->attemptRow($attemptId)['topics']);
    }

    public function testNoTickedDomainTakesEveryDomainByTheExamWeights(): void
    {
        $attemptId = $this->startQuiz(self::TRAINING);

        $counts = $this->domainCounts($attemptId);
        self::assertSame('[]', $this->attemptRow($attemptId)['topics']);
        self::assertSame(QuizSetup::DEFAULT_LENGTH, array_sum($counts));
        self::assertSame([self::AGENTIC, self::CODE, self::TOOLS], array_keys($counts));
        self::assertSame(count(self::CODE_KEYS), $counts[self::CODE]);
        self::assertGreaterThanOrEqual(2, $counts[self::TOOLS]);
        self::assertGreaterThanOrEqual(3, $counts[self::AGENTIC]);
    }

    public function testSeveralTickedDomainsTakeOnlyTheirQuestions(): void
    {
        $attemptId = $this->startQuiz(self::TRAINING + ['topics' => [self::CODE, self::TOOLS]]);

        self::assertSame([...self::CODE_KEYS, ...self::TOOLS_KEYS], $this->questionKeys($attemptId));
        self::assertSame('["tool_design_mcp","claude_code"]', $this->attemptRow($attemptId)['topics']);
    }

    public function testTickedDomainsAreNotWeighted(): void
    {
        $attemptId = $this->startQuiz(self::TRAINING + ['topics' => [self::AGENTIC, self::EMPTY_DOMAIN], 'length' => '10']);

        self::assertSame([self::AGENTIC => QuizSetup::DEFAULT_LENGTH], $this->domainCounts($attemptId));
    }

    public function testTheDefaultLengthOfARefusedSetupFollowsTheModeWhateverTheDomains(): void
    {
        $training = $this->client->request('POST', '/quiz', ['_token' => $this->startToken(), 'mode' => 'training', 'topics' => [self::AGENTIC, 'nope']]);
        $exam = $this->client->request('POST', '/quiz', ['_token' => $this->startToken(), 'mode' => 'exam', 'topics' => [self::AGENTIC, 'nope']]);
        $examOfEveryDomain = $this->client->request('POST', '/quiz', ['_token' => $this->startToken(), 'mode' => 'exam', 'topics' => ['nope']]);

        self::assertSame('10', $training->filter('input[name="length"][checked]')->attr('value'));
        self::assertSame('60', $exam->filter('input[name="length"][checked]')->attr('value'));
        self::assertSame('60', $examOfEveryDomain->filter('input[name="length"][checked]')->attr('value'));
    }

    public function testAnUnknownDomainIsRefusedInTheDomainsStepAndTheKnownOnesStayTicked(): void
    {
        $before = $this->snapshot();

        $crawler = $this->client->request('POST', '/quiz', ['_token' => $this->startToken(), 'topics' => [self::AGENTIC, 'nope']] + self::TRAINING);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame($before, $this->snapshot());
        self::assertSame('2', $crawler->filter('form.setup-form')->attr('data-wizard-first-step'));
        self::assertSame(['A ticked domain does not exist.'], $crawler->filter('#setup-step-2 [data-wizard-topics] [data-wizard-server-error]')->extract(['_text']));
        self::assertCount(1, $crawler->filter('[data-wizard-server-error]'));
        self::assertSame([self::AGENTIC], $crawler->filter('input[name="topics[]"][checked]')->extract(['value']));
        self::assertSame('(1 ticked)', $crawler->filter('[data-wizard-topic-count]')->text());
    }

    public function testOnlyAnUnknownDomainLeavesTheDomainCountAtNone(): void
    {
        $crawler = $this->client->request('POST', '/quiz', ['_token' => $this->startToken(), 'topics' => ['nope']] + self::TRAINING);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertCount(0, $crawler->filter('input[name="topics[]"][checked]'));
        self::assertSame('(optional, all)', $crawler->filter('[data-wizard-topic-count]')->text());
    }

    public function testTheLengthHintNamesTheDefaultOfAnExamAndOfTheOtherRuns(): void
    {
        $crawler = $this->client->request('GET', '/quiz/new');

        self::assertSame('The default: 60 for an exam, the length of the real exam; else 10. It follows the mode until you pick a length.', $crawler->filter('#length-hint')->text());
    }

    public function testADomainWithoutAQuestionShowsTheSetupErrorWithALinkToTheDomains(): void
    {
        $before = $this->snapshot();

        $crawler = $this->client->request('POST', '/quiz', ['_token' => $this->startToken(), 'topics' => [self::EMPTY_DOMAIN]] + self::TRAINING);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame($before, $this->snapshot());
        self::assertSame(['No question matches this setup.'], $crawler->filter('#setup-step-3 [data-wizard-server-error]')->extract(['_text']));
        self::assertSame('The ticked domains limit the questions. Change the mode or the domains.', $crawler->filter('[data-wizard-setup-hint]')->text());
        self::assertSame(['1', '2'], $crawler->filter('[data-wizard-setup-hint] a[data-wizard-return]')->extract(['data-wizard-goto']));
        self::assertSame([self::EMPTY_DOMAIN], $crawler->filter('input[name="topics[]"][checked]')->extract(['value']));
    }

    public function testTheTimedExamIgnoresTheDomains(): void
    {
        $attemptId = $this->startQuiz(['mode' => 'timed_exam', 'topics' => [self::AGENTIC]]);

        self::assertSame('[]', $this->attemptRow($attemptId)['topics']);
        self::assertContains('claude-architect:code1', $this->questionKeys($attemptId));
    }

    public function testTheLastSetupRestoresTheDomainsAndTheAttemptPagesShowThem(): void
    {
        $attemptId = $this->startQuiz(self::TRAINING + ['topics' => [self::CODE, self::AGENTIC]]);
        $labels = implode(', ', [self::AGENTIC_LABEL, self::CODE_LABEL]);

        $setup = $this->client->request('GET', '/quiz/new');

        self::assertSame([self::AGENTIC, self::CODE], $setup->filter('input[name="topics[]"][checked]')->extract(['value']));
        self::assertSame('(2 ticked)', $setup->filter('[data-wizard-topic-count]')->text());
        self::assertSame('3', $setup->filter('form.setup-form')->attr('data-wizard-first-step'));

        $list = $this->client->request('GET', '/attempts');

        self::assertSame($labels, $list->filter('.attempt-row .attempt-topics')->text());
        self::assertSame($labels, $list->filter('.attempt-row [data-label="Domains"]')->text());

        $this->finishActiveQuiz();
        $review = $this->client->request('GET', "/attempts/{$attemptId}");

        self::assertSame($labels, $review->filter('.attempt-summary .attempt-topics')->text());
    }

    public function testAnAttemptOverEveryDomainShowsAllOnTheAttemptPages(): void
    {
        $attemptId = $this->startQuiz(self::TRAINING);

        $list = $this->client->request('GET', '/attempts');

        self::assertSame('All', $list->filter('.attempt-row [data-label="Domains"]')->text());
        self::assertCount(0, $list->filter('.attempt-row .attempt-topics'));

        $this->finishActiveQuiz();
        $review = $this->client->request('GET', "/attempts/{$attemptId}");

        self::assertSame('All', $review->filter('.attempt-summary .attempt-topics')->text());
    }

    public function testAnAttemptStoredBeforeTheDomainsReadsAsEveryDomain(): void
    {
        $this->startQuiz(self::TRAINING + ['topics' => [self::AGENTIC]]);
        $this->connection->executeStatement('UPDATE attempt SET topics = NULL');
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $setup = $this->client->request('GET', '/quiz/new');
        $list = $this->client->request('GET', '/attempts');

        self::assertCount(0, $setup->filter('input[name="topics[]"][checked]'));
        self::assertCount(0, $list->filter('.attempt-topics'));
        self::assertSame('All', $list->filter('.attempt-row [data-label="Domains"]')->text());
    }

    public function testTheDomainLinkTicksOnlyItsDomainOpensTheSummaryAndWritesNothing(): void
    {
        $this->startQuiz(['mode' => 'exam', 'topics' => [self::AGENTIC]]);
        $before = $this->snapshot();

        $crawler = $this->client->request('GET', '/quiz/new?topic=claude_code');

        self::assertResponseIsSuccessful();
        self::assertSame($before, $this->snapshot());
        self::assertSame([self::CODE], $crawler->filter('input[name="topics[]"][checked]')->extract(['value']));
        self::assertCount(1, $crawler->filter('input[name="mode"][value="exam"][checked]'));
        self::assertSame('3', $crawler->filter('form.setup-form')->attr('data-wizard-first-step'));
        self::assertSame('The setup of your last quiz, with the domain Claude Code Configuration & Workflows only. Change any part, or start it as it is.', $crawler->filter('[data-wizard-topic-setup]')->text());
        self::assertCount(0, $crawler->filter('[data-wizard-last-setup]'));
    }

    public function testTheDomainLinkWithoutALastSetupTicksTheDomainOnTheDefaults(): void
    {
        $crawler = $this->client->request('GET', '/quiz/new?topic=tool_design_mcp');

        self::assertSame([self::TOOLS], $crawler->filter('input[name="topics[]"][checked]')->extract(['value']));
        self::assertCount(1, $crawler->filter('input[name="mode"][value="training"][checked]'));
        self::assertSame('3', $crawler->filter('form.setup-form')->attr('data-wizard-first-step'));
        self::assertStringStartsWith('The default setup, with the domain Tool Design & MCP Integration only.', $crawler->filter('[data-wizard-topic-setup]')->text());
        self::assertSame('10', $crawler->filter('input[name="length"][checked]')->attr('value'));
    }

    public function testAnUnknownDomainInTheLinkIsIgnored(): void
    {
        $crawler = $this->client->request('GET', '/quiz/new?topic=nope');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('input[name="topics[]"][checked]'));
        self::assertCount(0, $crawler->filter('[data-wizard-topic-setup]'));
        self::assertSame('1', $crawler->filter('form.setup-form')->attr('data-wizard-first-step'));
    }

    public function testADomainSentAsAListInTheLinkIsIgnored(): void
    {
        $crawler = $this->client->request('GET', '/quiz/new?topic[]=claude_code');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('input[name="topics[]"][checked]'));
        self::assertCount(0, $crawler->filter('[data-wizard-topic-setup]'));
    }

    public function testStatsOffersPractiseAndSetUpPerDomainRow(): void
    {
        $crawler = $this->client->request('GET', '/stats');
        $forms = $crawler->filter('.stats-coverage .coverage-row form.topic-practise');

        self::assertCount(self::DOMAIN_COUNT, $forms);
        self::assertSame(array_column(ExamTopic::of(Certification::ClaudeArchitect), 'value'), $forms->filter('input[name="topic"]')->extract(['value']));
        self::assertCount(self::DOMAIN_COUNT, $crawler->filter('.stats-coverage form.topic-practise[method="post"][action="/quiz/practise"]'));
        self::assertCount(self::DOMAIN_COUNT, $forms->filter('input[name="_token"]'));
        self::assertSame('Practise Claude Code Configuration & Workflows', $crawler->filter('.coverage-claude_code form.topic-practise button')->text());
        self::assertSame('/quiz/new?topic=claude_code', $crawler->filter('.coverage-claude_code a.topic-setup')->attr('href'));
        self::assertCount(0, $crawler->filter('.start-warning'));
        self::assertSame('Practise starts 10 training questions of the domain. Set up opens the quiz setup with the domain ticked.', $crawler->filter('.practise-hint')->text());
    }

    public function testStatsOffersPractiseInTheAccuracyTableOnceThereAreScores(): void
    {
        $this->startQuiz(self::TRAINING + ['topics' => [self::AGENTIC]]);
        $this->answer(1, $this->correctKeys(1));
        $this->finishActiveQuiz(position: 2);

        $crawler = $this->client->request('GET', '/stats');

        self::assertCount(self::DOMAIN_COUNT, $crawler->filter('.stats-topics .topic-row form.topic-practise'));
        self::assertSame('/quiz/new?topic=tool_design_mcp', $crawler->filter('.stats-topics .topic-tool_design_mcp a.topic-setup')->attr('href'));
    }

    public function testStatsWarnsThatAPractiseClosesTheOpenQuiz(): void
    {
        $this->startQuiz(self::TRAINING);

        $crawler = $this->client->request('GET', '/stats');

        self::assertStringContainsString('Starting a domain practice abandons it.', $crawler->filter('.start-warning')->text());
    }

    public function testThePractiseButtonOfTheStatsPageStartsTheDomainsRun(): void
    {
        $crawler = $this->client->request('GET', '/stats');

        $this->client->submit($crawler->filter('.coverage-tool_design_mcp form.topic-practise')->form());

        self::assertResponseRedirects('/quiz/q/1');
        $attemptId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        self::assertSame(self::TOOLS_KEYS, $this->questionKeys($attemptId));
        self::assertSame('["tool_design_mcp"]', $this->attemptRow($attemptId)['topics']);
    }

    public function testAPractiseRunIsTheLastSetupOfTheWizard(): void
    {
        $this->client->request('POST', '/quiz/practise', ['_token' => $this->practiseToken(), 'topic' => self::AGENTIC]);

        $crawler = $this->client->request('GET', '/quiz/new');

        self::assertCount(1, $crawler->filter('[data-wizard-last-setup]'));
        self::assertSame([self::AGENTIC], $crawler->filter('input[name="topics[]"][checked]')->extract(['value']));
        self::assertCount(1, $crawler->filter('input[name="mode"][value="training"][checked]'));
    }

    public function testPractiseStartsATrainingRunOfTenQuestionsOfTheDomainFromEveryBank(): void
    {
        $this->client->request('POST', '/quiz/practise', ['_token' => $this->practiseToken(), 'topic' => self::AGENTIC]);

        self::assertResponseRedirects('/quiz/q/1');

        $attemptId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        $attempt = $this->attemptRow($attemptId);

        self::assertSame('training', $attempt['mode']);
        self::assertSame('["agentic_architecture"]', $attempt['topics']);
        self::assertSame(0, $this->intCell($attempt, 'skips_doubted'));
        self::assertSame('active', $attempt['status']);
        self::assertSame(10, $attempt['length']);
        self::assertSame([], array_diff($this->questionKeys($attemptId), [...self::AGENTIC_KEYS, ...$this->extraAgenticKeys()]));

        $this->client->followRedirect();

        self::assertResponseIsSuccessful();
    }

    public function testPractiseOfADomainWithFewQuestionsTakesThemAll(): void
    {
        $this->client->request('POST', '/quiz/practise', ['_token' => $this->practiseToken(), 'topic' => self::CODE]);

        self::assertResponseRedirects('/quiz/q/1');
        self::assertSame(self::CODE_KEYS, $this->questionKeys($this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt')));
    }

    public function testPractiseClosesTheOpenQuizAsEveryStartDoes(): void
    {
        $openId = $this->startQuiz(self::TRAINING);

        $this->client->request('POST', '/quiz/practise', ['_token' => $this->practiseToken(), 'topic' => self::TOOLS]);

        self::assertResponseRedirects('/quiz/q/1');
        self::assertSame('abandoned', $this->attemptRow($openId)['status']);
        self::assertSame(1, $this->fetchInt($this->connection, "SELECT COUNT(*) FROM attempt WHERE status = 'active'"));
    }

    public function testPractiseRefusesAnUnknownDomainAndADomainWithoutAQuestion(): void
    {
        $token = $this->practiseToken();
        $before = $this->snapshot();

        $this->client->request('POST', '/quiz/practise', ['_token' => $token, 'topic' => 'nope']);

        self::assertResponseRedirects('/stats');
        self::assertSame('Pick an exam domain from the list.', $this->client->followRedirect()->filter('.alert-error')->text());

        $this->client->request('POST', '/quiz/practise', ['_token' => $token, 'topic' => self::EMPTY_DOMAIN]);

        self::assertResponseRedirects('/stats');
        self::assertSame('No question of the domain Context Management & Reliability matches.', $this->client->followRedirect()->filter('.alert-error')->text());

        $this->client->request('POST', '/quiz/practise', ['_token' => $token, 'topic' => [self::AGENTIC]]);

        self::assertResponseRedirects('/stats');
        self::assertSame('Pick an exam domain from the list.', $this->client->followRedirect()->filter('.alert-error')->text());
        self::assertSame($before, $this->snapshot());
    }

    public function testPractiseIsAPostWithItsOwnCsrfToken(): void
    {
        $before = $this->snapshot();

        $this->client->request('GET', '/quiz/practise');
        self::assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED);
        $this->client->request('POST', '/quiz/practise', ['_token' => 'not-the-token', 'topic' => self::AGENTIC]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->client->request('POST', '/quiz/practise', ['_token' => $this->startToken(), 'topic' => self::AGENTIC]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame($before, $this->snapshot());
    }

    private function startToken(): string
    {
        return $this->tokenFromPage('/quiz/new', 'form.setup-form input[name="_token"]');
    }

    private function practiseToken(): string
    {
        return $this->tokenFromPage('/stats', 'form.topic-practise input[name="_token"]');
    }

    private function finishActiveQuiz(int $position = 1): void
    {
        $crawler = $this->client->request('GET', "/quiz/q/{$position}");
        $this->client->request('POST', '/quiz/finish', $this->hiddenFields($crawler, 'form[action="/quiz/finish"]'));
        self::assertResponseRedirects();
    }

    /**
     * @return list<string>
     */
    private function questionKeys(int $attemptId): array
    {
        $keys = $this->connection->fetchFirstColumn(self::KEYS_SQL, [$attemptId]);

        return array_map(static fn (mixed $key): string => is_string($key) ? $key : '', $keys);
    }

    /**
     * @return list<string> each domain as its setup box shows it: the label, then the weight
     */
    private function labelsWithWeights(): array
    {
        return array_map(static fn (ExamTopic $topic): string => "{$topic->label()} ({$topic->weight()}%)", ExamTopic::of(Certification::ClaudeArchitect));
    }

    /**
     * @return list<string>
     */
    private function extraAgenticKeys(): array
    {
        return array_map(static fn (int $index): string => "claude-architect:more{$index}", range(1, self::EXTRA_AGENTIC));
    }

    private function seedQuestions(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $questions = [
            $this->makeQuestion('agentic1'),
            $this->makeQuestion('agentic2'),
            $this->makeQuestion('agentic3'),
            $this->makeQuestion('tools1', category: '2.1 Tool interfaces', examTopic: ExamTopic::ToolDesignMcp),
            $this->makeQuestion('tools2', category: '2.1 Tool interfaces', examTopic: ExamTopic::ToolDesignMcp),
            $this->makeQuestion('code1', category: '3.1 CLAUDE.md files', examTopic: ExamTopic::ClaudeCode),
            $this->makeQuestion('code2', category: '3.1 CLAUDE.md files', examTopic: ExamTopic::ClaudeCode),
            $this->makeQuestion('mine:own-agentic', bank: Bank::Private),
            $this->makeQuestion('mine:own-tools', bank: Bank::Private, category: '2.1 Tool interfaces', examTopic: ExamTopic::ToolDesignMcp),
        ];

        for ($index = 1; $index <= self::EXTRA_AGENTIC; ++$index) {
            $questions[] = $this->makeQuestion("more{$index}");
        }

        foreach ($questions as $question) {
            $entityManager->persist($question);
        }

        $entityManager->flush();
    }
}
