<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Check\Evidence;
use App\Controller\QuestionController;
use App\Entity\Question;
use App\Entity\QuestionFix;
use App\Entity\User;
use App\Enum\Bank;
use App\Enum\Certification;
use App\Enum\CheckVerdict;
use App\Enum\EvidenceKind;
use App\Enum\ExamTopic;
use App\Enum\FixStatus;
use App\Enum\Relevance;
use App\Tests\AttemptFactoryTrait;
use App\Tests\CheckFactoryTrait;
use App\Tests\DatabaseReadTrait;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\QuestionFactoryTrait;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;

final class QuestionControllerTest extends WebTestCase
{
    use AttemptFactoryTrait;
    use CheckFactoryTrait;
    use DatabaseReadTrait;
    use MigratedDatabaseTrait;
    use QuestionFactoryTrait;

    private const string OTHER_HOST_URL = 'https://github.com/modelcontextprotocol/servers/blob/main/README.md#L1-L3';

    private const string QUERY_URL = 'https://platform.claude.com/docs/en/build-with-claude/prompt-caching?x=1';

    private KernelBrowser $client;

    private Connection $connection;

    private EntityManagerInterface $entityManager;

    /** @var array<string, Question> */
    private array $questions = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->connection = $this->resetDatabase($this->client->getKernel());
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->questions = [
            'form' => $this->makeQuestion('form', text: 'Which class builds a form?'),
            'percent' => $this->makeQuestion('percent', text: 'What does 100% coverage mean?'),
            'cache' => $this->makeQuestion('cache', bank: Bank::Private, category: '4.2 Prompt caching', relevance: Relevance::Legacy, text: 'Which block caches?', examTopic: ExamTopic::PromptEngineering),
            'explained' => $this->makeQuestion('explained', text: 'What ends a tool call?', explanation: 'A `tool_result` block <b>returns</b> the output.'),
        ];

        foreach ($this->questions as $question) {
            $this->entityManager->persist($question);
        }

        $this->entityManager->flush();
        $this->client->loginUser($this->testUser($this->entityManager, roles: [User::ROLE_ADMIN]));
    }

    public function testPagesNeedTheLogin(): void
    {
        $this->client->getCookieJar()->clear();

        $this->client->request('GET', '/questions');
        self::assertResponseRedirects('/login');
        $this->client->request('GET', "/questions/{$this->id('form')}");
        self::assertResponseRedirects('/login');
    }

    public function testListFiltersByBankRelevanceAndSearch(): void
    {
        self::assertSame(['form', 'percent', 'cache', 'explained'], $this->listedKeys('/questions'));
        self::assertSame(['cache'], $this->listedKeys('/questions?bank=private'));
        self::assertSame(['cache'], $this->listedKeys('/questions?relevance=legacy'));
        self::assertSame(['form'], $this->listedKeys('/questions?q=builds'));
        self::assertSame(['percent'], $this->listedKeys('/questions?q=100%25'));
        self::assertSame([], $this->listedKeys('/questions?q=_'));
        self::assertSame(['form', 'percent', 'cache', 'explained'], $this->listedKeys('/questions?bank=nonsense&page=999'));
    }

    public function testListFiltersByDomain(): void
    {
        self::assertSame(['cache'], $this->listedKeys('/questions?topic=prompt_engineering'));
        self::assertSame(['form', 'percent', 'explained'], $this->listedKeys('/questions?topic=agentic_architecture'));
        self::assertSame([], $this->listedKeys('/questions?topic=context_management'));
        self::assertSame(['form', 'percent', 'cache', 'explained'], $this->listedKeys('/questions?topic=routing'));
    }

    public function testListOffersTheBankDomainAndRelevanceFiltersAndPrintsNoTrack(): void
    {
        $crawler = $this->client->request('GET', '/questions');

        self::assertResponseIsSuccessful();
        self::assertSame(['bank', 'topic', 'relevance', 'fix', 'check'], $crawler->filter('form.question-filter select')->extract(['name']));
        self::assertSame(['', 'claude-architect', 'private'], $crawler->filter('select[name="bank"] option')->extract(['value']));
        self::assertSame(['', 'current', 'legacy', 'outdated'], $crawler->filter('select[name="relevance"] option')->extract(['value']));
        $domains = $crawler->filter('select[name="topic"] option')->each(static fn (Crawler $option): string => $option->text());
        self::assertSame(
            [
                'Any',
                'Agentic Architecture & Orchestration',
                'Tool Design & MCP Integration',
                'Claude Code Configuration & Workflows',
                'Prompt Engineering & Structured Output',
                'Context Management & Reliability',
            ],
            $domains,
        );
        $headers = $crawler->filter('table.questions thead th')->each(static fn (Crawler $header): string => $header->text());
        self::assertSame(['#', 'Question', 'Bank', 'Domain', 'Relevance', 'Fix', 'Check'], $headers);
        $cacheRow = $crawler->filter('table.questions tbody tr')->eq(2)->filter('td.meta')->each(static fn (Crawler $cell): string => $cell->text());
        self::assertSame([(string)$this->id('cache'), 'private', 'Prompt Engineering & Structured Output', 'legacy', '–', '–'], $cacheRow);
        self::assertStringNotContainsStringIgnoringCase('track', $crawler->filter('main')->text());
    }

    public function testListShowsOnlyTheQuestionsBanksAndDomainsOfTheUsersCertification(): void
    {
        $this->questions['dev'] = $this->makeQuestion('dev', text: 'Which field holds the parameters of a tool?', examTopic: ExamTopic::DevToolsMcp);
        $this->questions['dev-private'] = $this->makeQuestion('dev-private', bank: Bank::Private, examTopic: ExamTopic::DevClaudeCode);
        $this->entityManager->persist($this->questions['dev']);
        $this->entityManager->persist($this->questions['dev-private']);
        $this->entityManager->flush();

        self::assertSame(['form', 'percent', 'cache', 'explained'], $this->listedKeys('/questions'));
        self::assertSame(['form', 'percent', 'cache', 'explained'], $this->listedKeys('/questions?bank=claude-developer'));
        self::assertSame(['form', 'percent', 'cache', 'explained'], $this->listedKeys('/questions?topic=dev_tools_mcp'));
        self::assertSame([], $this->listedKeys('/questions?q=parameters'));

        $this->client->loginUser($this->testUser($this->entityManager, 'developer', certification: Certification::ClaudeDeveloper));
        $crawler = $this->client->request('GET', '/questions');

        self::assertSame(['', 'claude-developer', 'private'], $crawler->filter('select[name="bank"] option')->extract(['value']));
        $domains = $crawler->filter('select[name="topic"] option')->each(static fn (Crawler $option): string => $option->text());
        self::assertSame(
            [
                'Any',
                'Agents and Workflows',
                'Applications and Integration',
                'Claude Code',
                'Eval, Testing, and Debugging',
                'Model Selection and Optimization',
                'Prompt and Context Engineering',
                'Security and Safety',
                'Tools and MCP',
            ],
            $domains,
        );
        self::assertSelectorTextContains('.certification-note', 'Developer - Foundations (CCDV-F)');
        self::assertSame(['dev', 'dev-private'], $this->listedKeys('/questions'));
        self::assertSame(['dev-private'], $this->listedKeys('/questions?bank=private'));
        self::assertSame(['dev'], $this->listedKeys('/questions?topic=dev_tools_mcp'));
        self::assertSame(['dev', 'dev-private'], $this->listedKeys('/questions?topic=prompt_engineering'));
        self::assertSame(['dev', 'dev-private'], $this->listedKeys('/questions?bank=claude-architect'));
    }

    public function testNeedsReviewListsOnlyTheFixesOfTheUsersCertification(): void
    {
        $this->questions['dev'] = $this->makeQuestion('dev', text: 'Which field holds the parameters of a tool?', examTopic: ExamTopic::DevToolsMcp);
        $this->entityManager->persist($this->questions['dev']);
        $this->entityManager->flush();
        $this->storeFix('form', FixStatus::Disputed, []);
        $this->storeFix('dev', FixStatus::Disputed, []);
        $this->connection->executeStatement("UPDATE question_fix SET based_on_hash = 'old'");

        $crawler = $this->client->request('GET', '/questions');

        self::assertCount(1, $crawler->filter('.needs-review .stale-fixes li'));
        self::assertStringContainsString('Which class builds a form?', $crawler->filter('.needs-review')->text());

        $this->client->loginUser($this->testUser($this->entityManager, 'developer', certification: Certification::ClaudeDeveloper));
        $crawler = $this->client->request('GET', '/questions');

        self::assertCount(1, $crawler->filter('.needs-review .stale-fixes li'));
        self::assertStringContainsString('Which field holds the parameters of a tool?', $crawler->filter('.needs-review')->text());
    }

    public function testQuestionPageOfTheOtherCertificationOpensAndNamesItsCertification(): void
    {
        $this->questions['dev'] = $this->makeQuestion('dev', examTopic: ExamTopic::DevToolsMcp);
        $this->entityManager->persist($this->questions['dev']);
        $this->entityManager->flush();

        $this->client->request('GET', "/questions/{$this->id('dev')}");

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('.question-certification', 'Developer - Foundations (CCDV-F)');
        $this->client->request('GET', "/questions/{$this->id('form')}");
        self::assertSelectorTextSame('.question-certification', 'Architect - Foundations (CCAR-F)');
    }

    public function testQuestionPageShowsTheBankTheTaskStatementAndTheDomainAndPrintsNoTrack(): void
    {
        $crawler = $this->client->request('GET', "/questions/{$this->id('cache')}");

        self::assertResponseIsSuccessful();
        $terms = $crawler->filter('dl.attempt-summary dt')->each(static fn (Crawler $term): string => $term->text());
        self::assertSame(['Certification', 'Bank', 'Category', 'Domain', 'Relevance', 'Stable key', 'Your past answers'], $terms);
        $values = $crawler->filter('dl.attempt-summary dd')->each(static fn (Crawler $value): string => $value->text());
        self::assertSame(['Architect - Foundations (CCAR-F)', 'private', '4.2 Prompt caching', 'Prompt Engineering & Structured Output', 'legacy', 'private:cache', '0'], $values);
        self::assertStringNotContainsStringIgnoringCase('track', $crawler->filter('main')->text());
    }

    public function testListFiltersByFixStatusAndHidesRetiredQuestions(): void
    {
        $this->storeFix('form', FixStatus::Overridden, ['form-b']);
        $this->storeFix('cache', FixStatus::Excluded, []);
        $this->questions['explained']->retire(new DateTimeImmutable());
        $this->entityManager->flush();

        self::assertSame(['percent'], $this->listedKeys('/questions?fix=none'));
        self::assertSame(['form', 'cache'], $this->listedKeys('/questions?fix=any'));
        self::assertSame(['cache'], $this->listedKeys('/questions?fix=excluded'));
        self::assertSame([], $this->listedKeys('/questions?fix=stale'));
        self::assertSame(['form', 'percent', 'cache', 'explained'], $this->listedKeys('/questions?retired=1'));
        self::assertSame(['form', 'percent', 'cache'], $this->listedKeys('/questions?retired=maybe'));
    }

    public function testListFiltersByTheCurrentCheckWithTheLowestTrustFirst(): void
    {
        $this->storeCheck($this->questions['form'], CheckVerdict::Wrong, 30, ['form-b']);
        $this->storeCheck($this->questions['percent'], CheckVerdict::Unsure, 55);
        $this->storeCheck($this->questions['cache'], CheckVerdict::Wrong, 12);
        $this->storeCheck($this->questions['explained'], CheckVerdict::Correct, 40);
        $this->storeFix('cache', FixStatus::Disputed, []);

        self::assertSame(['cache', 'form'], $this->listedKeys('/questions?check=wrong'));
        self::assertSame(['percent'], $this->listedKeys('/questions?check=unsure'));
        self::assertSame(['cache', 'form', 'explained'], $this->listedKeys('/questions?check=low-trust'));
        self::assertSame(['form', 'explained', 'percent'], $this->listedKeys('/questions?check=open'));
        self::assertSame(['form'], $this->listedKeys('/questions?check=open&q=builds'));
        self::assertSame(['form', 'percent', 'cache', 'explained'], $this->listedKeys('/questions?check=correct'));
        self::assertSelectorNotExists('.check-sort');
        $this->client->request('GET', '/questions?check=open');
        self::assertSelectorTextContains('.check-sort', 'lowest trust comes first');
        self::assertSelectorExists('select[name="check"] option[value="open"][selected]');
    }

    public function testACheckFilterCountsAndPagesOnlyItsQuestions(): void
    {
        $this->storeCheck($this->questions['form'], CheckVerdict::Unsure, 70);
        $this->storeCheck($this->questions['percent'], CheckVerdict::Wrong, 99);

        $one = $this->client->request('GET', '/questions?check=unsure');

        self::assertStringStartsWith('1 question.', $one->filter('.result-count')->text());
        self::assertSelectorNotExists('nav.pager');

        for ($number = 0; $number < QuestionController::PAGE_SIZE; ++$number) {
            $question = $this->makeQuestion("extra{$number}");
            $this->entityManager->persist($question);
            $this->storeCheck($question, CheckVerdict::Wrong, 10);
        }

        $first = $this->client->request('GET', '/questions?check=wrong');

        self::assertStringStartsWith('51 questions, page 1 of 2.', $first->filter('.result-count')->text());
        self::assertCount(QuestionController::PAGE_SIZE, $first->filter('table.questions tbody tr'));
        $nextUrl = (string)$first->filter('nav.pager a[rel="next"]')->attr('href');
        parse_str((string)parse_url($nextUrl, PHP_URL_QUERY), $nextQuery);
        self::assertSame(['check' => 'wrong', 'page' => '2'], $nextQuery);

        $second = $this->client->request('GET', $nextUrl);

        self::assertStringStartsWith('51 questions, page 2 of 2.', $second->filter('.result-count')->text());
        self::assertSame([(string)$this->id('percent')], $second->filter('table.questions tbody tr td:first-child')->each(static fn (Crawler $cell): string => trim($cell->text())));
        self::assertSelectorNotExists('nav.pager a[rel="next"]');
    }

    public function testACheckFilterLeavesOutOutdatedChecksAndQuestionsWithoutACheck(): void
    {
        $this->storeCheck($this->questions['form'], CheckVerdict::Wrong, 5, contentHash: 'an-older-hash');
        $this->storeCheck($this->questions['cache'], CheckVerdict::Wrong, 50);

        self::assertSame(['cache'], $this->listedKeys('/questions?check=wrong'));
        self::assertSame([], $this->listedKeys('/questions?check=low-trust'));
        self::assertSame(['cache'], $this->listedKeys('/questions?check=open'));
    }

    public function testListShowsTheVerdictAndTrustOfEachCheck(): void
    {
        $this->storeCheck($this->questions['form'], CheckVerdict::Wrong, 30);
        $this->storeCheck($this->questions['percent'], CheckVerdict::Unsure, 55);
        $this->storeCheck($this->questions['cache'], CheckVerdict::Correct, 96, contentHash: 'an-older-hash');

        $crawler = $this->client->request('GET', '/questions');

        self::assertSame('Check', $crawler->filter('table.questions thead th')->last()->text());
        $cells = $crawler->filter('table.questions tbody td.check-cell')->each(static fn (Crawler $cell): string => $cell->text());
        self::assertSame(['looks wrong trust 30%', 'undecided trust 55%', 'check outdated', '–'], $cells);
        self::assertCount(1, $crawler->filter('td.check-cell .check-verdict.check-wrong'));
        self::assertCount(1, $crawler->filter('td.check-cell .check-verdict.check-unsure'));
    }

    public function testAdminPrefillsTheFixFormFromTheCheckAndTheGetSavesNothing(): void
    {
        $evidence = [
            new Evidence(EvidenceKind::Docs, self::OTHER_HOST_URL, 'Refused: a host outside the list'),
            new Evidence(EvidenceKind::Docs, self::QUERY_URL, 'Refused: a query'),
            new Evidence(EvidenceKind::Docs, self::CHECK_DOCS_URL, 'Tool use'),
            new Evidence(EvidenceKind::Docs, 'https://modelcontextprotocol.io/docs/learn/architecture', 'MCP architecture'),
        ];
        $this->storeCheck($this->questions['form'], CheckVerdict::Wrong, 20, ['form-c', 'form-b'], evidence: $evidence);
        $url = "/questions/{$this->id('form')}";

        $plain = $this->client->request('GET', $url);

        self::assertSame("{$url}?prefill=check#fix", $plain->filter('.fix-panel a.prefill-link')->attr('href'));
        self::assertSame('Prefill from the check', $plain->filter('a.prefill-link')->text());
        self::assertSame(['none', ['form-a'], ''], $this->formValues($plain));
        self::assertSelectorNotExists('.prefill-notice');

        $prefilled = $this->client->request('GET', "{$url}?prefill=check");

        self::assertResponseIsSuccessful();
        self::assertSame(['overridden', ['form-b', 'form-c'], self::CHECK_DOCS_URL], $this->formValues($prefilled));
        self::assertSelectorTextContains('.prefill-notice', 'Nothing is saved yet');
        self::assertSame($url, $prefilled->filter('.prefill-notice a')->attr('href'));
        self::assertSelectorNotExists('a.prefill-link');
        self::assertSame("{$url}/fix", $prefilled->filter('form.fix-form')->attr('action'));
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM question_fix'));
    }

    public function testPrefillWithoutUsableSuggestionsKeepsTheFixStatusOrProposesDisputed(): void
    {
        $this->storeCheck($this->questions['form'], CheckVerdict::Unsure, 60);
        $this->storeCheck($this->questions['percent'], CheckVerdict::Wrong, 10, ['gone-key']);
        $this->storeCheck($this->questions['cache'], CheckVerdict::Correct, 40);
        $this->storeFix('cache', FixStatus::Overridden, ['cache-b']);
        $fix = new QuestionFix($this->questions['form'], FixStatus::Excluded, [], 'Own note', 'https://platform.claude.com/docs/en/build-with-claude/prompt-caching', new DateTimeImmutable());
        $this->entityManager->persist($fix);
        $this->entityManager->flush();

        $form = $this->client->request('GET', "/questions/{$this->id('form')}?prefill=check");
        $percent = $this->client->request('GET', "/questions/{$this->id('percent')}?prefill=check");
        $cache = $this->client->request('GET', "/questions/{$this->id('cache')}?prefill=check");

        self::assertSame(['excluded', ['form-a'], 'https://platform.claude.com/docs/en/build-with-claude/prompt-caching'], $this->formValues($form));
        self::assertSame('Own note', $form->filter('form.fix-form textarea[name="note"]')->text());
        self::assertSame(['disputed', ['percent-a'], self::CHECK_DOCS_URL], $this->formValues($percent));
        self::assertSame(['overridden', ['cache-b'], self::CHECK_DOCS_URL], $this->formValues($cache));
    }

    public function testPrefillLeavesTheDocLinkEmptyWithoutAUsableDocsLink(): void
    {
        $evidence = [
            new Evidence(EvidenceKind::Docs, self::OTHER_HOST_URL, 'Refused: a host outside the list'),
            new Evidence(EvidenceKind::Docs, self::QUERY_URL, 'Refused: a query'),
        ];
        $this->storeCheck($this->questions['form'], CheckVerdict::Wrong, 20, ['form-b'], evidence: $evidence);

        $crawler = $this->client->request('GET', "/questions/{$this->id('form')}?prefill=check");

        self::assertSame(['overridden', ['form-b'], ''], $this->formValues($crawler));
    }

    public function testFailedSaveOfAPrefilledFormKeepsTheNoticeAndTheInput(): void
    {
        $this->storeCheck($this->questions['form'], CheckVerdict::Wrong, 20, ['form-b']);
        $url = "/questions/{$this->id('form')}";
        $prefilled = $this->client->request('GET', "{$url}?prefill=check");
        $form = $prefilled->filter('form.fix-form');
        $fields = [
            '_token' => (string)$form->filter('input[name="_token"]')->attr('value'),
            'prefill' => (string)$form->filter('input[name="prefill"]')->attr('value'),
            'status' => 'overridden',
            'correct_keys' => ['form-c'],
            'doc_url' => 'not a link',
        ];

        $failed = $this->client->request('POST', "{$url}/fix", $fields);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['overridden', ['form-c'], 'not a link'], $this->formValues($failed));
        self::assertSelectorTextContains('.prefill-notice', "The form started from the answer check's proposal. Nothing is saved yet");
        self::assertSelectorNotExists('a.prefill-link');
        self::assertSame('check', $failed->filter('form.fix-form input[name="prefill"]')->attr('value'));
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM question_fix'));

        unset($fields['prefill']);
        $this->client->request('POST', "{$url}/fix", $fields);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorNotExists('.prefill-notice');
        self::assertSelectorExists('a.prefill-link');
        self::assertSelectorNotExists('form.fix-form input[name="prefill"]');
    }

    public function testPrefillLinkIsHiddenOnceTheSavedFixEqualsTheProposal(): void
    {
        $this->storeCheck($this->questions['form'], CheckVerdict::Wrong, 20, ['form-c', 'form-b']);
        $url = "/questions/{$this->id('form')}";
        $this->postFix('form', ['status' => 'overridden', 'correct_keys' => ['form-b', 'form-c'], 'doc_url' => self::CHECK_DOCS_URL]);

        $saved = $this->client->request('GET', "{$url}?prefill=check");

        self::assertResponseIsSuccessful();
        self::assertSame(['overridden', ['form-b', 'form-c'], self::CHECK_DOCS_URL], $this->formValues($saved));
        self::assertSelectorNotExists('a.prefill-link');
        self::assertSelectorNotExists('.prefill-notice');

        $this->postFix('form', ['status' => 'overridden', 'correct_keys' => ['form-b'], 'doc_url' => self::CHECK_DOCS_URL]);
        $this->client->request('GET', $url);

        self::assertSelectorExists('a.prefill-link');
    }

    public function testPrefillFieldSentAsAListAsksForNoPrefill(): void
    {
        $this->storeCheck($this->questions['form'], CheckVerdict::Wrong, 20, ['form-b']);
        $url = "/questions/{$this->id('form')}";

        $crawler = $this->client->request('GET', "{$url}?prefill[]=check");

        self::assertResponseIsSuccessful();
        self::assertSame(['none', ['form-a'], ''], $this->formValues($crawler));
        self::assertSelectorNotExists('.prefill-notice');

        $this->postFix('form', ['status' => 'maybe', 'prefill' => ['check']]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorNotExists('.prefill-notice');
    }

    public function testPostedPrefillMarkerNeedsACheckThatFlagsTheAnswer(): void
    {
        $this->postFix('form', ['status' => 'maybe', 'prefill' => 'check']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorNotExists('.prefill-notice');
        self::assertSelectorNotExists('form.fix-form input[name="prefill"]');
    }

    public function testPrefillNeedsACurrentCheckThatFlagsTheAnswer(): void
    {
        $this->storeCheck($this->questions['form'], CheckVerdict::Correct, 95, ['form-b']);
        $this->storeCheck($this->questions['percent'], CheckVerdict::Wrong, 10, ['percent-b'], contentHash: 'an-older-hash');

        foreach (['form', 'percent', 'cache'] as $name) {
            $crawler = $this->client->request('GET', "/questions/{$this->id($name)}?prefill=check");

            self::assertResponseIsSuccessful();
            self::assertSame(['none', ["{$name}-a"], ''], $this->formValues($crawler));
            self::assertSelectorNotExists('a.prefill-link');
            self::assertSelectorNotExists('.prefill-notice');
        }
    }

    public function testUserWithoutTheAdminRoleGetsNoPrefill(): void
    {
        $this->storeCheck($this->questions['form'], CheckVerdict::Wrong, 20, ['form-b']);
        $this->client->loginUser($this->testUser($this->entityManager, 'stranger'));

        $this->client->request('GET', "/questions/{$this->id('form')}?prefill=check");

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a.prefill-link');
        self::assertSelectorNotExists('.prefill-notice');
        self::assertSelectorNotExists('form.fix-form');
    }

    public function testStaleFixIsListedUnderNeedsReview(): void
    {
        $this->storeFix('form', FixStatus::Disputed, []);
        $this->storeFix('cache', FixStatus::Disputed, []);
        $this->connection->executeStatement("UPDATE question_fix SET based_on_hash = 'old' WHERE question_id = ?", [$this->id('form')]);

        $crawler = $this->client->request('GET', '/questions');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.needs-review .stale-fixes li'));
        self::assertStringContainsString('Which class builds a form?', $crawler->filter('.needs-review')->text());
        self::assertSame(['form'], $this->listedKeys('/questions?fix=stale'));
        $this->client->request('GET', "/questions/{$this->id('form')}");
        self::assertSelectorExists('.stale-warning');
    }

    public function testSavingAnOverrideRegradesPastAnswers(): void
    {
        $attempt = $this->storeAttempt($this->entityManager, [[$this->questions['form'], ['form-b']]]);

        $this->postFix('form', ['status' => 'overridden', 'correct_keys' => ['form-b'], 'note' => ' B is right ', 'doc_url' => 'https://platform.claude.com/docs/en/build-with-claude/prompt-caching']);

        self::assertResponseRedirects("/questions/{$this->id('form')}");
        $fix = $this->connection->fetchAssociative('SELECT status, correct_keys, note, doc_url FROM question_fix');
        self::assertIsArray($fix);
        self::assertSame(['overridden', '["form-b"]', 'B is right', 'https://platform.claude.com/docs/en/build-with-claude/prompt-caching'], array_values($fix));
        self::assertSame(1, $this->fetchInt($this->connection, 'SELECT correct_count FROM attempt WHERE id = ?', [$attempt->getId()]));
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-notice', 'graded again');
        self::assertSelectorExists('input[name="correct_keys[]"][value="form-b"][checked]');
    }

    public function testDisputedStoresNoKeysAndNoFixRemovesTheRow(): void
    {
        $this->postFix('form', ['status' => 'disputed', 'correct_keys' => ['form-b']]);
        self::assertSame('[]', $this->connection->fetchOne('SELECT correct_keys FROM question_fix'));

        $this->postFix('form', ['status' => 'none']);

        self::assertResponseRedirects();
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM question_fix'));
    }

    /**
     * @return iterable<string, array{array<string, string|list<string>>, string}>
     */
    public static function invalidForms(): iterable
    {
        yield 'no status' => [['status' => 'maybe'], 'Choose what the fix does.'];
        yield 'status sent as a list' => [['status' => ['disputed']], 'Choose what the fix does.'];
        yield 'override without keys' => [['status' => 'overridden'], 'Tick at least one correct answer'];
        yield 'key of another question' => [['status' => 'overridden', 'correct_keys' => ['percent-a']], 'does not belong'];
        yield 'javascript link' => [['status' => 'disputed', 'doc_url' => 'javascript:alert(1)'], 'http(s) URL'];
        yield 'relative link' => [['status' => 'disputed', 'doc_url' => '/docs/en/build-with-claude/prompt-caching'], 'http(s) URL'];
        yield 'long note' => [['status' => 'disputed', 'note' => str_repeat('x', 2001)], 'at most 2000'];
    }

    /**
     * @param array<string, string|list<string>> $fields
     */
    #[DataProvider('invalidForms')]
    public function testInvalidFormIsShownAgainAndWritesNothing(array $fields, string $error): void
    {
        $this->postFix('form', $fields);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.fix-panel .alert-error', $error);
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM question_fix'));
    }

    public function testFixPostNeedsItsCsrfToken(): void
    {
        $this->client->request('POST', "/questions/{$this->id('form')}/fix", ['status' => 'excluded']);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM question_fix'));
        $this->client->request('GET', "/questions/{$this->id('form')}/fix");
        self::assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED);
    }

    public function testUserWithoutTheAdminRoleSeesNoFixFormAndCannotSaveAFix(): void
    {
        $attempt = $this->storeAttempt($this->entityManager, [[$this->questions['form'], ['form-a']]]);
        $correctBefore = $this->fetchInt($this->connection, 'SELECT correct_count FROM attempt WHERE id = ?', [$attempt->getId()]);
        $this->client->disableReboot();
        $this->client->loginUser($this->testUser($this->entityManager, 'stranger'));
        $this->client->request('GET', "/questions/{$this->id('form')}");
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('form.fix-form');
        self::assertSelectorExists('.fix-admin-only');
        $token = $this->sessionCsrfToken(QuestionController::CSRF_FIX);

        $this->client->request('POST', "/questions/{$this->id('form')}/fix", ['_token' => $token, 'status' => 'overridden', 'correct_keys' => ['form-b']]);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM question_fix'));
        self::assertSame($correctBefore, $this->fetchInt($this->connection, 'SELECT correct_count FROM attempt WHERE id = ?', [$attempt->getId()]));
    }

    public function testQuestionPageShowsTheEscapedExplanation(): void
    {
        $crawler = $this->client->request('GET', "/questions/{$this->id('explained')}");

        self::assertResponseIsSuccessful();
        self::assertSame('tool_result', $crawler->filter('.explanation code')->text());
        self::assertStringContainsString('&lt;b&gt;returns&lt;/b&gt;', (string)$this->client->getResponse()->getContent());
        $this->client->request('GET', "/questions/{$this->id('form')}");
        self::assertSelectorNotExists('.explanation');
    }

    public function testOverriddenQuestionLabelsTheBanksOriginalExplanationAlsoWhenStale(): void
    {
        $crawler = $this->client->request('GET', "/questions/{$this->id('explained')}");

        self::assertSame('Explanation', $crawler->filter('.explanation-title')->text());
        self::assertSelectorNotExists('.explanation-original');

        $this->storeFix('explained', FixStatus::Overridden, ['explained-b']);
        $crawler = $this->client->request('GET', "/questions/{$this->id('explained')}");

        self::assertSame("The bank's original explanation", $crawler->filter('.explanation-title')->text());
        self::assertSelectorTextContains('.explanation-original', 'may not match your correction');
        self::assertSame('tool_result', $crawler->filter('.explanation code')->text());

        $this->connection->executeStatement("UPDATE question_fix SET based_on_hash = 'old' WHERE question_id = ?", [$this->id('explained')]);
        $crawler = $this->client->request('GET', "/questions/{$this->id('explained')}");

        self::assertSame("The bank's original explanation", $crawler->filter('.explanation-title')->text());
    }

    public function testUnknownQuestionIsNotFound(): void
    {
        $this->client->request('GET', '/questions/99999');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /**
     * @param array<string, string|list<string>> $fields
     */
    private function postFix(string $name, array $fields): void
    {
        $crawler = $this->client->request('GET', "/questions/{$this->id($name)}");
        $token = (string)$crawler->filter('form.fix-form input[name="_token"]')->attr('value');
        $this->client->request('POST', "/questions/{$this->id($name)}/fix", ['_token' => $token] + $fields);
    }

    /**
     * Stores a CSRF token in the session of the browser's last request, as a page with that form would.
     */
    private function sessionCsrfToken(string $tokenId): string
    {
        $request = $this->client->getRequest();
        $requestStack = self::getContainer()->get('request_stack');
        $requestStack->push($request);
        $token = self::getContainer()->get('security.csrf.token_manager')->getToken($tokenId)->getValue();
        $request->getSession()->save();
        $requestStack->pop();

        return $token;
    }

    /**
     * @param list<string> $keys
     */
    private function storeFix(string $name, FixStatus $status, array $keys): void
    {
        $fix = new QuestionFix($this->questions[$name], $status, $keys, null, null, new DateTimeImmutable());
        $this->entityManager->persist($fix);
        $this->entityManager->flush();
    }

    /**
     * @return array{string|null, list<string>, string|null} the ticked status, the ticked answer keys and the doc link
     */
    private function formValues(Crawler $crawler): array
    {
        $form = $crawler->filter('form.fix-form');
        $keys = $form->filter('input[name="correct_keys[]"][checked]')->each(static fn (Crawler $input): string => (string)$input->attr('value'));

        return [$form->filter('input[name="status"][checked]')->attr('value'), $keys, $form->filter('input[name="doc_url"]')->attr('value')];
    }

    /**
     * @return list<string>
     */
    private function listedKeys(string $url): array
    {
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $namesById = [];

        foreach ($this->questions as $name => $question) {
            $namesById[(string)$question->getId()] = $name;
        }

        return $crawler->filter('table.questions tbody tr td:first-child')->each(
            static fn ($cell): string => $namesById[trim($cell->text())],
        );
    }

    private function id(string $name): int
    {
        return (int)$this->questions[$name]->getId();
    }
}
