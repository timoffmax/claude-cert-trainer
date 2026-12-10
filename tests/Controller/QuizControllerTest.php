<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Attempt;
use App\Entity\AttemptItem;
use App\Entity\Question;
use App\Entity\QuestionFix;
use App\Enum\AttemptMode;
use App\Enum\AttemptStatus;
use App\Enum\Bank;
use App\Enum\Certification;
use App\Enum\ExamTopic;
use App\Enum\FixStatus;
use App\Enum\Relevance;
use App\Quiz\QuizSetupOptions;
use App\Repository\AttemptItemRepository;
use App\Repository\StatsRepository;
use App\Stats\AnswerEvent;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\QuestionFactoryTrait;
use App\Tests\QuizBrowserTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;

final class QuizControllerTest extends WebTestCase
{
    use DomainSeedTrait;
    use MigratedDatabaseTrait;
    use QuestionFactoryTrait;
    use QuizBrowserTrait;

    private const string DOC_URL = 'https://platform.claude.com/docs/en/agents-and-tools/tool-use/overview';

    private const string SHARED_TEXT = 'Which setting forces a tool call?';

    private const string EXPLANATION = "Use `<b>tool_choice</b>` here.\n\nThe <i>old</i> way is gone.";

    /** The marks test needs a question with this many correct and this many wrong answers. */
    private const int MARKS_TEST_KEYS = 2;

    /** The questions of the first domain that a run asks: twelve current and two legacy ones (the private copy is left out). */
    private const int FIRST_DOMAIN_POOL = 14;

    /** The questions of every domain that a run asks. */
    private const int WHOLE_POOL = 21;

    private const int PRIVATE_POOL = 2;

    private const int UNSEEN_TEST_FIRST_LENGTH = 20;

    private const int UNSEEN_TEST_ANSWERED = 10;

    private const int UNSEEN_TEST_NEXT_LENGTH = 5;

    private const string FIRST_DOMAIN = 'agentic_architecture';

    private const string SECOND_DOMAIN = 'tool_design_mcp';

    /** The domain the seed gives no question. */
    private const string EMPTY_DOMAIN = 'prompt_engineering';

    private const array TRAINING_FIRST_DOMAIN = ['mode' => 'training', 'topics' => [self::FIRST_DOMAIN]];

    private const array EXAM_FIRST_DOMAIN = ['mode' => 'exam', 'topics' => [self::FIRST_DOMAIN]];

    /** More questions per domain than the longest run takes from one. */
    private const int LARGE_DOMAIN_COUNT = 20;

    /** The places of each domain in a run of 60 over every domain, by the exam weights 27, 18, 20, 20 and 15. */
    private const array SPLIT_OF_60 = [
        'agentic_architecture' => 16,
        'claude_code' => 12,
        'context_management' => 9,
        'prompt_engineering' => 12,
        'tool_design_mcp' => 11,
    ];

    private const array SPLIT_OF_10 = [
        'agentic_architecture' => 3,
        'claude_code' => 2,
        'context_management' => 1,
        'prompt_engineering' => 2,
        'tool_design_mcp' => 2,
    ];

    private const array SETUP_FIELD_NAMES = ['_token', 'certification', 'length', 'mode', 'skip_doubted', 'topics[]'];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->connection = $this->resetDatabase($this->client->getKernel());
        $this->seedQuestions();
        $this->logIn();
    }

    public function testSetupPageOffersTheModesTheDomainsAndTheLengthsWithTheDefaultsPicked(): void
    {
        $crawler = $this->client->request('GET', '/quiz/new');

        self::assertResponseIsSuccessful();
        self::assertSame(['training', 'exam'], $crawler->filter('input[type="radio"][name="mode"]')->extract(['value']));
        self::assertCount(1, $crawler->filter('input[name="mode"][value="training"][checked]'));
        self::assertSame(array_column(ExamTopic::of(Certification::ClaudeArchitect), 'value'), $crawler->filter('input[type="checkbox"][name="topics[]"]')->extract(['value']));
        self::assertCount(0, $crawler->filter('input[name="topics[]"][checked]'));
        self::assertSame(['5', '10', '20', '40', '60'], $crawler->filter('input[type="radio"][name="length"]')->extract(['value']));
        self::assertSame('10', $this->checkedLength($crawler));
        self::assertSame('false', $crawler->filter('[data-wizard-length]')->attr('data-length-picked'));
    }

    public function testSetupPageIsOneFormOfThreeWizardStepsThatWorksWithoutTheScript(): void
    {
        $crawler = $this->client->request('GET', '/quiz/new');
        $form = $crawler->filter('form.setup-form');

        self::assertCount(1, $form);
        self::assertSame('post', $form->attr('method'));
        self::assertSame('/quiz', $form->attr('action'));
        self::assertNotNull($form->attr('data-wizard'));
        self::assertStringNotContainsString('is-wizard', (string)$form->attr('class'));
        self::assertCount(1, $crawler->filter('script[src*="quiz-wizard"][defer]'));
        self::assertSame(['setup-step-1', 'setup-step-2', 'setup-step-3'], $form->filter('section[data-wizard-step]')->extract(['id']));
        self::assertSame(['Mode', 'Domains', 'Start'], $form->filter('[data-wizard-indicator-item] [data-wizard-indicator-link]')->extract(['_text']));
        self::assertCount(0, $form->filter('[data-wizard-indicator-link][href]'));
        self::assertCount(2, $form->filter('#setup-step-1 input[type="radio"][name="mode"]'));
        self::assertCount(5, $form->filter('#setup-step-2 fieldset[data-wizard-topics] input[type="checkbox"][name="topics[]"]'));
        self::assertCount(5, $form->filter('#setup-step-3 fieldset[data-wizard-length] label.option.length-preset input[type="radio"][name="length"]'));
        self::assertSame('10', $form->filter('[data-wizard-length]')->attr('data-default-length'));
        self::assertSame('60', $form->filter('[data-wizard-length]')->attr('data-long-default-length'));
        self::assertCount(0, $form->filter('input[type="number"]'));
        self::assertSame(['mode', 'topics', 'length', 'doubted'], $form->filter('#setup-step-3 [data-wizard-summary] [data-wizard-summary-row]')->extract(['data-wizard-summary-row']));
        self::assertSame(['1', '2'], $form->filter('[data-wizard-summary] [data-wizard-goto][data-wizard-return]')->extract(['data-wizard-goto']));
        self::assertSame(['setup-mode-error', 'setup-length-error length-hint'], $form->filter('fieldset[data-wizard-required]')->extract(['aria-describedby']));
        self::assertSame('Choose training or exam.', $form->filter('#setup-step-1 fieldset[data-wizard-required]')->attr('data-wizard-required'));
        self::assertSame('Choose one of the offered lengths.', $form->filter('#setup-step-3 fieldset[data-wizard-required]')->attr('data-wizard-required'));
        self::assertSame(['Step 1 of 3: How do you want to practise?', 'Step 2 of 3: Which domains?', 'Step 3 of 3: Length and start'], $form->filter('[data-wizard-heading][tabindex="-1"]')->extract(['_text']));
        self::assertSame('1', $form->attr('data-wizard-first-step'));
        self::assertSame(['setup-step-1'], $form->filter('section.wizard-step.is-current-step')->extract(['id']));
        self::assertSame(['false', 'true'], $form->filter('input[name="mode"]')->extract(['data-long-length']));
        self::assertSame(['button', 'button'], $form->filter('[data-wizard-back], [data-wizard-next]')->extract(['type']));
        self::assertSame('Back to summary', $form->filter('[data-wizard-next]')->attr('data-return-label'));
        self::assertCount(2, $form->filter('[data-wizard-back][hidden], [data-wizard-next][hidden]'));
        self::assertCount(1, $form->filter('button[type="submit"][data-wizard-start]:not([hidden])'));
        self::assertCount(0, $form->filter('[data-wizard-server-error]'));
    }

    public function testTheSetupFormHasNoSourceScopeOrCategoryField(): void
    {
        $crawler = $this->client->request('GET', '/quiz/new');
        $fields = $crawler->filter('form.setup-form input, form.setup-form select, form.setup-form textarea');
        $names = array_values(array_unique($fields->each(static fn (Crawler $field): string => (string)$field->attr('name'))));
        sort($names);

        self::assertSame(self::SETUP_FIELD_NAMES, $names);
        self::assertCount(0, $crawler->filter('[data-wizard-categories], [data-wizard-needs-simulator], [data-requires-categories], [data-track]'));
    }

    public function testASetupPostedWithoutSourceAndScopeStartsAndStoresNeither(): void
    {
        $crawler = $this->client->request('GET', '/quiz/new');
        $form = $crawler->filter('form.setup-form')->form();
        $posted = $form->getPhpValues();

        $this->client->submit($form);

        self::assertResponseRedirects('/quiz/q/1');
        self::assertSame([], array_intersect(['source', 'scope', 'categories'], array_keys($posted)));
        $row = $this->attemptRow($this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt'));
        self::assertSame(['training', '[]', 10], [$row['mode'], $row['topics'], $row['length']]);
        self::assertArrayNotHasKey('source', $row);
        self::assertArrayNotHasKey('scope', $row);
        self::assertArrayNotHasKey('category_keys', $row);
    }

    public function testOldSourceScopeAndCategoryFieldsInAPostAreIgnored(): void
    {
        $attemptId = $this->startQuiz(['source' => 'certificationy', 'scope' => 'php', 'categories' => ['symfony:Forms'], 'mode' => 'exam', 'length' => '5']);

        $row = $this->attemptRow($attemptId);
        self::assertSame(['exam', '[]', 5], [$row['mode'], $row['topics'], $row['length']]);
    }

    public function testTimedExamButtonSitsBelowTheWizardInItsOwnForm(): void
    {
        $crawler = $this->client->request('GET', '/quiz/new');
        $button = $crawler->filter('form.setup-form ~ .timed-offer form.timed-start button[type="submit"]');

        self::assertCount(1, $button);
        self::assertCount(0, $crawler->filter('form.setup-form button[form]'));
        self::assertSame(['_token', 'mode', 'certification'], $crawler->filter('.timed-offer form.timed-start input')->extract(['name']));

        $this->client->submit($button->form());

        self::assertResponseRedirects('/quiz/q/1');
        $attemptId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        self::assertSame(AttemptMode::TimedExam->value, $this->attemptRow($attemptId)['mode']);
    }

    /**
     * @param list<string> $topics
     */
    #[DataProvider('validSetups')]
    public function testTheSetupFormStartsEveryValidCombination(string $mode, array $topics, string $expectedTopics): void
    {
        $crawler = $this->client->request('GET', '/quiz/new');
        $form = $crawler->filter('form.setup-form')->form();
        $values = ['mode' => $mode, 'topics' => $topics] + $form->getPhpValues();

        $this->client->request('POST', $form->getUri(), $values);

        self::assertResponseRedirects('/quiz/q/1');
        $row = $this->attemptRow($this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt'));
        self::assertSame([$mode, $expectedTopics], [$row['mode'], $row['topics']]);
    }

    /**
     * @return iterable<string, array{string, list<string>, string}>
     */
    public static function validSetups(): iterable
    {
        foreach (['training', 'exam'] as $mode) {
            yield "{$mode}, every domain" => [$mode, [], '[]'];
            yield "{$mode}, one domain" => [$mode, [self::SECOND_DOMAIN], '["tool_design_mcp"]'];
            yield "{$mode}, two domains" => [$mode, [self::FIRST_DOMAIN, 'claude_code'], '["agentic_architecture","claude_code"]'];
        }
    }

    public function testErrorsShowInsideTheStepOfTheirField(): void
    {
        $token = $this->tokenFromPage('/quiz/new', 'form.setup-form input[name="_token"]');

        $crawler = $this->client->request('POST', '/quiz', ['_token' => $token, 'mode' => 'drill', 'topics' => [self::SECOND_DOMAIN, 'nope'], 'length' => 'ten']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['Choose training or exam.'], $crawler->filter('#setup-step-1 fieldset[data-wizard-required] [data-wizard-server-error]')->extract(['_text']));
        self::assertSame(['A ticked domain does not exist.'], $crawler->filter('#setup-step-2 fieldset[data-wizard-topics] [data-wizard-server-error]')->extract(['_text']));
        self::assertSame(['Choose one of the offered lengths.'], $crawler->filter('#setup-step-3 [data-wizard-server-error]')->extract(['_text']));
        self::assertCount(3, $crawler->filter('[data-wizard-server-error][tabindex="-1"]'));
        self::assertCount(5, $crawler->filter('input[name="length"][aria-invalid="true"]'));
        self::assertNull($this->checkedLength($crawler));
        self::assertSame('true', $crawler->filter('[data-wizard-length]')->attr('data-length-picked'));
        self::assertSame([self::SECOND_DOMAIN], $crawler->filter('input[name="topics[]"][checked]')->extract(['value']));
        self::assertCount(0, $crawler->filter('input[name="mode"][checked]'));
        self::assertStringNotContainsString('is-wizard', (string)$crawler->filter('form.setup-form')->attr('class'));
    }

    public function testAnEmptyPoolShowsInTheLastStep(): void
    {
        $token = $this->tokenFromPage('/quiz/new', 'form.setup-form input[name="_token"]');

        $crawler = $this->client->request('POST', '/quiz', ['_token' => $token, 'mode' => 'exam', 'topics' => [self::EMPTY_DOMAIN]]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['No question matches this setup.'], $crawler->filter('[data-wizard-server-error]')->extract(['_text']));
        self::assertCount(1, $crawler->filter('#setup-step-3 [data-wizard-server-error]'));
        self::assertSame('This setup skips the questions the answer check doubts. The ticked domains limit the questions. Change the mode or the domains.', $crawler->filter('[data-wizard-setup-hint]')->text());
        self::assertSame(['1', '2'], $crawler->filter('[data-wizard-setup-hint] a[data-wizard-return]')->extract(['data-wizard-goto']));
        self::assertSame('3', $crawler->filter('form.setup-form')->attr('data-wizard-first-step'));
        self::assertCount(0, $crawler->filter('[data-timed-error]'));
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM attempt'));
    }

    public function testTheSetupPageOpensWithTheLastTrainingOrExamSetup(): void
    {
        $this->startQuiz(['mode' => 'exam', 'topics' => [self::SECOND_DOMAIN], 'length' => '5']);
        $this->startQuiz(['mode' => 'timed_exam']);

        $crawler = $this->client->request('GET', '/quiz/new');
        $form = $crawler->filter('form.setup-form');

        self::assertSame('3', $form->attr('data-wizard-first-step'));
        self::assertSame(['setup-step-3'], $form->filter('section.wizard-step.is-current-step')->extract(['id']));
        self::assertCount(1, $form->filter('[data-wizard-summary] [data-wizard-last-setup]'));
        self::assertSame('exam', $form->filter('input[name="mode"][checked]')->attr('value'));
        self::assertSame([self::SECOND_DOMAIN], $form->filter('input[name="topics[]"][checked]')->extract(['value']));
        self::assertSame('60', $this->checkedLength($form));
        self::assertSame('false', $form->filter('[data-wizard-length]')->attr('data-length-picked'));
    }

    public function testTheLastSetupLetsADefaultLengthFollowTheSetup(): void
    {
        $attemptId = $this->startQuiz(['mode' => 'training', 'length' => '10']);

        $crawler = $this->client->request('GET', '/quiz/new');

        self::assertSame(10, $this->attemptRow($attemptId)['length']);
        self::assertSame('training', $crawler->filter('input[name="mode"][checked]')->attr('value'));
        self::assertSame('10', $this->checkedLength($crawler));
        self::assertSame('false', $crawler->filter('[data-wizard-length]')->attr('data-length-picked'));
    }

    public function testATimedExamThatCannotStartShowsItsErrorAtTheTimedExamWithTheDefaultSetup(): void
    {
        $token = $this->tokenFromPage('/quiz/new', '.timed-offer form.timed-start input[name="_token"]');
        $this->connection->executeStatement("UPDATE question SET retired_at = '2026-01-01 00:00:00'");

        $crawler = $this->client->request('POST', '/quiz', ['_token' => $token, 'mode' => 'timed_exam']);
        $form = $crawler->filter('form.setup-form');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['No question matches this setup.'], $crawler->filter('.timed-offer [data-timed-error]')->extract(['_text']));
        self::assertSame(['-1'], $crawler->filter('.timed-offer [data-timed-error]')->extract(['tabindex']));
        self::assertCount(0, $form->filter('[data-wizard-server-error]'));
        self::assertCount(0, $form->filter('[data-wizard-setup-hint]'));
        self::assertSame('1', $form->attr('data-wizard-first-step'));
        self::assertSame('training', $form->filter('input[name="mode"][checked]')->attr('value'));
        self::assertCount(0, $form->filter('input[name="topics[]"][checked]'));
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM attempt'));
    }

    public function testATimedExamThatCannotStartKeepsTheLastSetupInTheWizard(): void
    {
        $this->startQuiz(self::EXAM_FIRST_DOMAIN + ['length' => '5']);
        $token = $this->tokenFromPage('/quiz/new', '.timed-offer form.timed-start input[name="_token"]');
        $this->connection->executeStatement("UPDATE question SET retired_at = '2026-01-01 00:00:00'");

        $crawler = $this->client->request('POST', '/quiz', ['_token' => $token, 'mode' => 'timed_exam']);
        $form = $crawler->filter('form.setup-form');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertCount(1, $crawler->filter('.timed-offer [data-timed-error]'));
        self::assertSame('3', $form->attr('data-wizard-first-step'));
        self::assertCount(1, $form->filter('[data-wizard-last-setup]'));
        self::assertSame('exam', $form->filter('input[name="mode"][checked]')->attr('value'));
        self::assertSame([self::FIRST_DOMAIN], $form->filter('input[name="topics[]"][checked]')->extract(['value']));
    }

    /**
     * @param array<string, string|list<string>> $fields
     */
    #[DataProvider('firstStepsOfErrors')]
    public function testTheWizardOpensAtTheFirstStepWithAnError(array $fields, string $expected): void
    {
        $token = $this->tokenFromPage('/quiz/new', 'form.setup-form input[name="_token"]');

        $crawler = $this->client->request('POST', '/quiz', ['_token' => $token] + $fields);
        $form = $crawler->filter('form.setup-form');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame($expected, $form->attr('data-wizard-first-step'));
        self::assertSame(["setup-step-{$expected}"], $form->filter('section.wizard-step.is-current-step')->extract(['id']));
    }

    /**
     * @return iterable<string, array{array<string, string|list<string>>, string}>
     */
    public static function firstStepsOfErrors(): iterable
    {
        $firstStep = (string)QuizSetupOptions::FIRST_STEP;
        $topicsStep = (string)QuizSetupOptions::TOPICS_STEP;
        $summaryStep = (string)QuizSetupOptions::SUMMARY_STEP;

        yield 'mode and length' => [['length' => 'ten'], $firstStep];
        yield 'mode and domains' => [['topics' => ['nope']], $firstStep];
        yield 'domains' => [['mode' => 'training', 'topics' => ['nope']], $topicsStep];
        yield 'domains and length' => [['mode' => 'training', 'topics' => ['nope'], 'length' => '500'], $topicsStep];
        yield 'length' => [['mode' => 'training', 'length' => '500'], $summaryStep];
        yield 'an empty pool' => [['mode' => 'training', 'topics' => [self::EMPTY_DOMAIN]], $summaryStep];
    }

    public function testTheLastSetupPrefillsTheDefaultLength(): void
    {
        $this->seedEveryDomain(self::LARGE_DOMAIN_COUNT);
        $attemptId = $this->startQuiz(['mode' => 'training', 'length' => '40']);

        $crawler = $this->client->request('GET', '/quiz/new');

        self::assertSame(40, $this->attemptRow($attemptId)['length']);
        self::assertSame('training', $crawler->filter('input[name="mode"][checked]')->attr('value'));
        self::assertSame('10', $this->checkedLength($crawler));
        self::assertSame('false', $crawler->filter('[data-wizard-length]')->attr('data-length-picked'));
    }

    #[DataProvider('lengthsOfRefusedSetups')]
    public function testARefusedSetupKeepsOnlyAPresetOtherThanItsDefault(string $length, string $expected, string $isPicked): void
    {
        $token = $this->tokenFromPage('/quiz/new', 'form.setup-form input[name="_token"]');
        $fields = ['_token' => $token, 'mode' => 'exam', 'topics' => ['nope'], 'length' => $length];

        $crawler = $this->client->request('POST', '/quiz', $fields);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['A ticked domain does not exist.'], $crawler->filter('[data-wizard-server-error]')->extract(['_text']));
        self::assertSame($expected, $this->checkedLength($crawler));
        self::assertSame($isPicked, $crawler->filter('[data-wizard-length]')->attr('data-length-picked'));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function lengthsOfRefusedSetups(): iterable
    {
        yield 'another preset' => ['40', '40', 'true'];
        yield 'the training default' => ['10', '10', 'true'];
        yield 'the exam default' => ['60', '60', 'false'];
        yield 'none' => ['', '60', 'false'];
    }

    public function testTheLastSetupIgnoresAnotherUsersNewerAttempt(): void
    {
        $this->startQuiz(['mode' => 'exam', 'topics' => [self::SECOND_DOMAIN]]);
        $this->logIn('other');
        $this->startQuiz(self::TRAINING_FIRST_DOMAIN);
        $this->logIn();

        $crawler = $this->client->request('GET', '/quiz/new');

        self::assertSame('exam', $crawler->filter('input[name="mode"][checked]')->attr('value'));
        self::assertSame([self::SECOND_DOMAIN], $crawler->filter('input[name="topics[]"][checked]')->extract(['value']));
    }

    public function testQuestionShowsCheckboxesWithNoAnswerCountAndNoVerdict(): void
    {
        $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '5']);

        $crawler = $this->client->request('GET', '/quiz/q/1');

        self::assertResponseIsSuccessful();
        self::assertCount(4, $crawler->filter('form.question-form input[type="checkbox"][name="answers[]"]'));
        self::assertCount(0, $crawler->filter('input[type="radio"]'));
        $html = (string)$this->client->getResponse()->getContent();
        self::assertStringNotContainsString('correct', strtolower($crawler->filter('form.question-form')->text()));
        self::assertStringNotContainsString('is-correct', $html);
        self::assertDoesNotMatchRegularExpression('/\b(choose|select|pick) (\d|one|two|three)\b/i', $html);
    }

    public function testTrainingShowsFeedbackWithTheDocLinkAfterACorrectAnswer(): void
    {
        $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '5']);

        $this->answer(1, $this->correctKeys(1));

        self::assertResponseRedirects('/quiz/q/1/feedback');
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.verdict', 'Correct');
        self::assertSame(self::DOC_URL, $crawler->filter('.doc-link a')->attr('href'));
        self::assertCount(count($this->correctKeys(1)), $crawler->filter('.mark-picked-correct'));
        self::assertCount(0, $crawler->filter('.mark-picked-wrong, .mark-missed'));
        self::assertSame('✓', $crawler->filter('.verdict-banner .verdict-symbol[aria-hidden="true"]')->text());
        self::assertSame('Your answer, correct', $crawler->filter('.mark-picked-correct .mark-label')->first()->text());
        self::assertSame(1, $this->itemRow(1)['is_correct']);
        self::assertSame(1, $this->itemRow(1)['was_scored']);
    }

    public function testTrainingFeedbackMarksTheWrongPickTheMissedAnswerAndTheRightPick(): void
    {
        $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '5']);
        $position = $this->firstPositionWithTwoCorrectAnswers(3);

        for ($earlier = 1; $earlier < $position; ++$earlier) {
            $this->answer($earlier, $this->correctKeys($earlier));
        }

        [$picked, $missed] = $this->correctKeys($position);
        [$wrong, $neutral] = $this->wrongKeys($position);

        $this->answer($position, [$picked, $wrong]);

        $crawler = $this->client->followRedirect();
        self::assertSame('Wrong', $crawler->filter('.verdict-banner .verdict')->text());
        self::assertSame('✗', $crawler->filter('.verdict-banner .verdict-symbol[aria-hidden="true"]')->text());
        self::assertCount(1, $crawler->filter('article.verdict-wrong'));
        $expected = [
            $this->answerText($picked) => 'picked-correct: Your answer, correct',
            $this->answerText($missed) => 'missed: Correct answer, you missed it',
            $this->answerText($wrong) => 'picked-wrong: Your answer, wrong',
            $this->answerText($neutral) => 'not-picked: ',
        ];
        $marks = $this->answerMarks($crawler);
        ksort($expected);
        ksort($marks);
        self::assertSame($expected, $marks);
        self::assertSame('✗', $crawler->filter('.mark-picked-wrong .mark-symbol[aria-hidden="true"]')->text());
        self::assertSame('✓', $crawler->filter('.mark-missed .mark-symbol[aria-hidden="true"]')->text());
        self::assertSame('', $crawler->filter('.mark-not-picked .mark-symbol')->text());
    }

    public function testFeedbackShowsTheExplanationAsEscapedParagraphsWithCode(): void
    {
        $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '5']);
        $this->answer(1, $this->wrongKeys(1));

        $crawler = $this->client->followRedirect();

        self::assertCount(2, $crawler->filter('.explanation p'));
        self::assertSame('<b>tool_choice</b>', $crawler->filter('.explanation code')->text());
        $html = (string)$this->client->getResponse()->getContent();
        self::assertStringContainsString('<code>&lt;b&gt;tool_choice&lt;/b&gt;</code>', $html);
        self::assertStringContainsString('The &lt;i&gt;old&lt;/i&gt; way is gone.', $html);
        self::assertStringNotContainsString('<i>old</i>', $html);
    }

    public function testFeedbackLabelsTheBanksOriginalExplanationUnderAnOverride(): void
    {
        $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '5']);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $questionId = $this->fetchInt($this->connection, 'SELECT question_id FROM attempt_item WHERE position = 1');
        $question = $entityManager->find(Question::class, $questionId);
        self::assertInstanceOf(Question::class, $question);
        $entityManager->persist(new QuestionFix($question, FixStatus::Overridden, $this->wrongKeys(1), null, null, new DateTimeImmutable()));
        $entityManager->flush();
        $this->answer(1, $this->wrongKeys(1));

        $crawler = $this->client->followRedirect();

        self::assertSame("The bank's original explanation", $crawler->filter('.explanation-title')->text());
        self::assertSelectorTextContains('.explanation-original', 'may not match your correction');
        self::assertCount(2, $crawler->filter('.explanation > p:not(.explanation-original)'));
    }

    public function testFeedbackShowsThePlainExplanationUnderAStaleOverride(): void
    {
        $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '5']);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $questionId = $this->fetchInt($this->connection, 'SELECT question_id FROM attempt_item WHERE position = 1');
        $question = $entityManager->find(Question::class, $questionId);
        self::assertInstanceOf(Question::class, $question);
        $entityManager->persist(new QuestionFix($question, FixStatus::Overridden, $this->wrongKeys(1), null, null, new DateTimeImmutable()));
        $entityManager->flush();
        $this->connection->executeStatement("UPDATE question_fix SET based_on_hash = 'old' WHERE question_id = ?", [$questionId]);
        $this->answer(1, $this->wrongKeys(1));

        $crawler = $this->client->followRedirect();

        self::assertSame('Explanation', $crawler->filter('.explanation-title')->text());
        self::assertSelectorNotExists('.explanation-original');
    }

    public function testQuestionPageHidesTheExplanationUntilTheAnswer(): void
    {
        $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '5']);

        $crawler = $this->client->request('GET', '/quiz/q/1');

        self::assertCount(0, $crawler->filter('.explanation'));
    }

    public function testARunOverEveryDomainDrawsFromThePublicBankAndThePrivatePacks(): void
    {
        $attemptId = $this->startQuiz(['mode' => 'training', 'length' => '60']);
        $banks = $this->connection->fetchFirstColumn('SELECT q.bank FROM attempt_item i JOIN question q ON q.id = i.question_id WHERE i.attempt_id = ?', [$attemptId]);

        self::assertCount(self::WHOLE_POOL, $banks);
        self::assertCount(self::PRIVATE_POOL, array_keys($banks, Bank::Private->value, strict: true));
        self::assertCount(self::WHOLE_POOL - self::PRIVATE_POOL, array_keys($banks, Bank::ClaudeArchitect->value, strict: true));
    }

    public function testTrainingAnswerCannotBeChangedOnceGiven(): void
    {
        $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '5']);
        $this->answer(1, $this->wrongKeys(1));
        $this->client->followRedirect();
        self::assertSelectorTextContains('.verdict', 'Wrong');

        $this->answer(1, $this->correctKeys(1), tokenPosition: 2);

        self::assertResponseRedirects('/quiz/q/1/feedback');
        self::assertSame(0, $this->itemRow(1)['is_correct']);
        $this->client->request('GET', '/quiz/q/1');
        self::assertResponseRedirects('/quiz/q/1/feedback');
    }

    public function testTrainingRefusesAnEmptyAnswer(): void
    {
        $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '5']);

        $this->answer(1, []);

        self::assertResponseRedirects('/quiz/q/1');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-error', 'Tick at least one answer, or select "I don\'t know, show the answer".');
        self::assertNull($this->itemRow(1)['selected_keys']);
    }

    public function testTrainingOffersIDontKnowInTheAnswerFormAfterCheckAnswer(): void
    {
        $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '5']);

        $crawler = $this->client->request('GET', '/quiz/q/1');

        $buttons = $crawler->filter('form.question-form button[type="submit"]');
        self::assertSame(['Check answer', "I don't know, show the answer"], $buttons->extract(['_text']));
        self::assertSame(['', 'unknown'], $buttons->extract(['value']));
        self::assertSame('go', $buttons->eq(1)->attr('name'));
    }

    public function testIDontKnowStoresAnAnswerWithNoKeyAndShowsItAsNotKnown(): void
    {
        $attemptId = $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '5']);

        $this->answer(1, $this->correctKeys(1), ['go' => 'unknown']);

        self::assertResponseRedirects('/quiz/q/1/feedback');
        $row = $this->itemRow(1);
        self::assertSame(['[]', 0, 1], [$row['selected_keys'], $row['is_correct'], $row['was_scored']]);
        $crawler = $this->client->followRedirect();
        self::assertSame('Not known', $crawler->filter('.verdict-banner .verdict')->text());
        self::assertSame('?', $crawler->filter('.verdict-banner .verdict-symbol[aria-hidden="true"]')->text());
        self::assertSelectorTextContains('title', 'Not known');
        self::assertCount(1, $crawler->filter('article.verdict-not_known'));
        self::assertCount(count($this->correctKeys(1)), $crawler->filter('.mark-missed'));
        self::assertCount(0, $crawler->filter('.mark-picked-correct, .mark-picked-wrong'));
        $attempt = $this->attemptRow($attemptId);
        self::assertSame([1, 0], [$attempt['scored_count'], $attempt['correct_count']]);
    }

    public function testIDontKnowPutsTheQuestionOnTheWeakList(): void
    {
        $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '5']);
        $this->answer(1, [], ['go' => 'unknown']);
        $crawler = $this->client->followRedirect();
        self::assertCount(0, $this->client->request('GET', '/weak')->filter('.weak-row'));

        $this->client->submit($crawler->filter('.quiz-controls form')->first()->form());

        self::assertCount(1, $this->client->request('GET', '/weak')->filter('.weak-row'));
    }

    public function testIDontKnowCannotBeChangedOnceGiven(): void
    {
        $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '5']);
        $this->answer(1, [], ['go' => 'unknown']);

        $this->answer(1, $this->correctKeys(1), tokenPosition: 2);

        self::assertResponseRedirects('/quiz/q/1/feedback');
        self::assertSame('[]', $this->itemRow(1)['selected_keys']);
    }

    public function testIDontKnowStillRefusesAnAnswerKeyOfAnotherQuestion(): void
    {
        $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '5']);

        $this->answer(1, $this->correctKeys(2), ['go' => 'unknown']);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        self::assertNull($this->itemRow(1)['selected_keys']);
    }

    public function testExamHasNoIDontKnowAndIgnoresItsValue(): void
    {
        $this->startQuiz(self::EXAM_FIRST_DOMAIN + ['length' => '5']);
        $crawler = $this->client->request('GET', '/quiz/q/1');
        self::assertCount(0, $crawler->filter('button[value="unknown"]'));

        $this->answer(1, [], ['go' => 'unknown']);

        self::assertResponseRedirects('/quiz/q/1');
        self::assertNull($this->itemRow(1)['selected_keys']);
    }

    public function testAnswerKeyOfAnotherQuestionIsRefused(): void
    {
        $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '5']);

        $this->answer(1, $this->correctKeys(2));

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        self::assertNull($this->itemRow(1)['selected_keys']);
    }

    public function testTrainingFinishCountsOnlyTheAnsweredItemsAndOpensTheReview(): void
    {
        $attemptId = $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '5']);
        $this->answer(1, $this->correctKeys(1));
        $crawler = $this->client->followRedirect();

        $this->client->submit($crawler->filter('.quiz-controls form')->first()->form());

        self::assertResponseRedirects("/attempts/{$attemptId}");
        $attempt = $this->attemptRow($attemptId);
        self::assertSame(AttemptStatus::Finished->value, $attempt['status']);
        self::assertSame(1, $attempt['scored_count']);
        self::assertSame(1, $attempt['correct_count']);
        $review = $this->client->followRedirect();
        self::assertCount(5, $review->filter('.item-review'));
        self::assertSame(0, $this->countActive());
        $this->client->request('GET', '/quiz/q/1');
        self::assertResponseRedirects('/quiz/new');
    }

    public function testExamHidesVerdictsKeepsFlagsAndCountsUnansweredAsWrong(): void
    {
        $attemptId = $this->startQuiz(self::EXAM_FIRST_DOMAIN + ['length' => '5']);

        $this->client->request('GET', '/quiz/q/1/feedback');
        self::assertResponseRedirects('/quiz/q/1');

        $this->answer(1, $this->correctKeys(1), ['go' => 'next', 'flagged' => '1']);
        self::assertResponseRedirects('/quiz/q/2');
        $page = $this->client->followRedirect();
        self::assertCount(0, $page->filter('.verdict'));
        self::assertCount(0, $page->filter('.verdict-banner, .answer-mark, .mark-label, .mark-symbol'));
        self::assertCount(1, $page->filter('.position-grid button.is-flagged'));
        self::assertSame('1⚑, answered, flagged', $page->filter('.position-grid button')->eq(0)->text());
        self::assertSame('2', $page->filter('.position-grid button[aria-current="page"]')->text());

        $this->answer(2, $this->wrongKeys(2), ['go' => 'previous']);
        self::assertResponseRedirects('/quiz/q/1');
        $back = $this->client->followRedirect();
        self::assertCount(count($this->correctKeys(1)), $back->filter('input[name="answers[]"][checked]'));
        self::assertCount(1, $back->filter('input[name="flagged"][checked]'));

        $this->answer(3, [], ['go' => 'finish']);

        self::assertResponseRedirects("/attempts/{$attemptId}");
        $attempt = $this->attemptRow($attemptId);
        self::assertSame(AttemptStatus::Finished->value, $attempt['status']);
        self::assertSame(5, $attempt['scored_count']);
        self::assertSame(1, $attempt['correct_count']);
        $review = $this->client->followRedirect();
        self::assertSelectorTextContains('.pass-line', "Pass line 72% (an estimate of the real exam's 720 of 1000): below the line.");
        self::assertSame(['Correct', 'Wrong', 'Not answered', 'Not answered', 'Not answered'], $review->filter('.verdict')->each(static fn (Crawler $node): string => $node->text()));
        self::assertCount(count($this->correctKeys(3)), $review->filter('article.verdict-unanswered')->eq(0)->filter('.mark-missed'));
        self::assertCount(1, $review->filter('.flag-mark'));
    }

    public function testExamClearsAnAnswerWhenNoBoxIsTicked(): void
    {
        $this->startQuiz(self::EXAM_FIRST_DOMAIN + ['length' => '5']);
        $this->answer(1, $this->correctKeys(1), ['go' => 'stay']);
        self::assertNotNull($this->itemRow(1)['selected_keys']);

        $this->answer(1, [], ['go' => 'stay']);

        self::assertResponseRedirects('/quiz/q/1');
        self::assertNull($this->itemRow(1)['selected_keys']);
    }

    public function testAnExamAsksTheLegacyAndOutdatedQuestionsAsATrainingDoes(): void
    {
        $examId = $this->startQuiz(['mode' => 'exam', 'length' => '60']);
        $trainingId = $this->startQuiz(['mode' => 'training', 'length' => '60']);

        $relevances = $this->connection->fetchFirstColumn('SELECT DISTINCT q.relevance FROM attempt_item i JOIN question q ON q.id = i.question_id WHERE i.attempt_id = ? ORDER BY q.relevance', [$examId]);
        self::assertSame([Relevance::Current->value, Relevance::Legacy->value, Relevance::Outdated->value], $relevances);
        self::assertSame(self::WHOLE_POOL, $this->attemptRow($examId)['length']);
        self::assertSame($this->pickedQuestionIds($examId), $this->pickedQuestionIds($trainingId));
        self::assertSame(AttemptStatus::Abandoned->value, $this->attemptRow($examId)['status']);
    }

    public function testExamPrefersQuestionsNoAttemptHasAnswered(): void
    {
        $firstId = $this->startQuiz(self::EXAM_FIRST_DOMAIN + ['length' => (string)self::UNSEEN_TEST_FIRST_LENGTH]);

        for ($position = 1; self::UNSEEN_TEST_ANSWERED >= $position; ++$position) {
            $this->answer($position, $this->wrongKeys($position), ['go' => 'next']);
        }

        $unanswered = $this->connection->fetchFirstColumn('SELECT question_id FROM attempt_item WHERE attempt_id = ? AND answered_at IS NULL ORDER BY question_id', [$firstId]);
        $secondId = $this->startQuiz(self::EXAM_FIRST_DOMAIN + ['length' => (string)self::UNSEEN_TEST_NEXT_LENGTH]);
        $picked = $this->connection->fetchFirstColumn('SELECT question_id FROM attempt_item WHERE attempt_id = ? ORDER BY question_id', [$secondId]);

        self::assertSame(AttemptStatus::Abandoned->value, $this->attemptRow($firstId)['status']);
        self::assertCount(self::FIRST_DOMAIN_POOL - self::UNSEEN_TEST_ANSWERED, $unanswered);
        self::assertCount(self::UNSEEN_TEST_NEXT_LENGTH, $picked);

        foreach ($unanswered as $questionId) {
            self::assertContains($questionId, $picked);
        }
    }

    public function testTrainingPrefersQuestionsNoAttemptHasAnswered(): void
    {
        $firstId = $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => (string)self::UNSEEN_TEST_FIRST_LENGTH]);

        for ($position = 1; self::UNSEEN_TEST_ANSWERED >= $position; ++$position) {
            $this->answer($position, $this->wrongKeys($position));
        }

        $unanswered = $this->connection->fetchFirstColumn('SELECT question_id FROM attempt_item WHERE attempt_id = ? AND answered_at IS NULL ORDER BY question_id', [$firstId]);
        $secondId = $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => (string)self::UNSEEN_TEST_NEXT_LENGTH]);
        $picked = $this->connection->fetchFirstColumn('SELECT question_id FROM attempt_item WHERE attempt_id = ? ORDER BY question_id', [$secondId]);

        self::assertCount(self::FIRST_DOMAIN_POOL - self::UNSEEN_TEST_ANSWERED, $unanswered);
        self::assertCount(self::UNSEEN_TEST_NEXT_LENGTH, $picked);

        foreach ($unanswered as $questionId) {
            self::assertContains($questionId, $picked);
        }
    }

    public function testAttemptListHidesTheScoreOfAnOpenExam(): void
    {
        $examId = $this->startQuiz(self::EXAM_FIRST_DOMAIN + ['length' => '5']);
        $this->answer(1, $this->correctKeys(1), ['go' => 'next']);
        self::assertSame(1, $this->attemptRow($examId)['correct_count']);

        $crawler = $this->client->request('GET', '/attempts');

        self::assertResponseIsSuccessful();
        self::assertSame('–', $crawler->filter('tr.attempt-row .attempt-score')->text());
    }

    public function testFormsOfAReplacedAttemptChangeNothing(): void
    {
        $oldId = $this->startQuiz(self::EXAM_FIRST_DOMAIN + ['length' => '5']);
        $oldPage = $this->client->request('GET', '/quiz/q/1');
        $answerFields = $this->hiddenFields($oldPage, 'form.question-form');
        $abandonFields = $this->hiddenFields($oldPage, 'form[action="/quiz/abandon"]');
        $newId = $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '5']);
        $this->answer(1, $this->correctKeys(1));
        $feedback = $this->client->followRedirect();
        $finishFields = $this->hiddenFields($feedback, 'form[action="/quiz/finish"]');
        self::assertSame((string)$newId, $finishFields['active_attempt_id']);
        $newFinishFields = ['_token' => $finishFields['_token'], 'active_attempt_id' => (string)$oldId];
        $before = $this->snapshot();

        $this->client->request('POST', '/quiz/q/2', $answerFields + ['go' => 'finish']);
        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-error', 'no longer active');
        $this->client->request('POST', '/quiz/finish', $newFinishFields);
        self::assertResponseRedirects('/');
        $this->client->request('POST', '/quiz/abandon', $abandonFields);
        self::assertResponseRedirects('/');
        $this->client->request('POST', '/quiz/abandon', ['_token' => $abandonFields['_token']]);
        self::assertResponseRedirects('/');

        self::assertSame($before, $this->snapshot());
        self::assertSame(AttemptStatus::Active->value, $this->attemptRow($newId)['status']);
        $this->client->request('GET', '/quiz/q/2');
        self::assertResponseIsSuccessful();
    }

    #[DataProvider('weightedModes')]
    public function testARunOverEveryDomainSplitsItsLengthByTheExamWeights(string $mode): void
    {
        $this->seedEveryDomain(self::LARGE_DOMAIN_COUNT);

        $attemptId = $this->startQuiz(['mode' => $mode, 'length' => '10']);

        self::assertSame(self::SPLIT_OF_10, $this->domainCounts($attemptId));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function weightedModes(): iterable
    {
        yield 'training' => ['training'];
        yield 'exam' => ['exam'];
    }

    public function testAnExamWithoutALengthHasTheLengthAndTheDomainSplitOfTheRealExam(): void
    {
        $this->seedEveryDomain(self::LARGE_DOMAIN_COUNT);

        $attemptId = $this->startQuiz(['mode' => 'exam', 'length' => '']);

        self::assertSame(Certification::ClaudeArchitect->examLength(), $this->attemptRow($attemptId)['length']);
        self::assertSame(self::SPLIT_OF_60, $this->domainCounts($attemptId));
        self::assertNull($this->attemptRow($attemptId)['deadline_at']);
    }

    public function testARunWithTickedDomainsIsNotWeighted(): void
    {
        $this->seedEveryDomain(self::LARGE_DOMAIN_COUNT);

        $attemptId = $this->startQuiz(['mode' => 'exam', 'topics' => ['context_management'], 'length' => '20']);

        self::assertSame(['context_management' => 20], $this->domainCounts($attemptId));
    }

    public function testAPrivateCopyOfAPublicTextIsLeftOut(): void
    {
        $attemptId = $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '60']);

        $keys = $this->connection->fetchFirstColumn('SELECT q.stable_key FROM attempt_item i JOIN question q ON q.id = i.question_id WHERE i.attempt_id = ?', [$attemptId]);

        self::assertCount(self::FIRST_DOMAIN_POOL, $keys);
        self::assertContains('claude-architect:agentic1', $keys);
        self::assertNotContains('private:mine:shared', $keys);
    }

    public function testInvalidSetupShowsTheFormAgainAndStartsNothing(): void
    {
        $crawler = $this->client->request('GET', '/quiz/new');
        $token = $crawler->filter('form.setup-form input[name="_token"]')->attr('value');

        $this->client->request('POST', '/quiz', ['_token' => $token, 'mode' => 'training', 'topics' => ['nope'], 'length' => '500']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('#setup-step-2 .alert-error', 'A ticked domain does not exist.');
        self::assertSelectorTextContains('#setup-step-3 .alert-error', 'Choose one of the offered lengths.');
        self::assertNull($this->checkedLength($this->client->getCrawler()));
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM attempt'));
    }

    #[DataProvider('lengthsThatAreNoPreset')]
    public function testTheSetupFormRefusesALengthThatIsNoPreset(string $length): void
    {
        $token = $this->tokenFromPage('/quiz/new', 'form.setup-form input[name="_token"]');

        $crawler = $this->client->request('POST', '/quiz', ['_token' => $token] + self::TRAINING_FIRST_DOMAIN + ['length' => $length]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['Choose one of the offered lengths.'], $crawler->filter('#setup-step-3 fieldset[data-wizard-length] [data-wizard-server-error]')->extract(['_text']));
        self::assertCount(1, $crawler->filter('[data-wizard-server-error]'));
        self::assertSame('3', $crawler->filter('form.setup-form')->attr('data-wizard-first-step'));
        self::assertSame('training', $crawler->filter('input[name="mode"][checked]')->attr('value'));
        self::assertNull($this->checkedLength($crawler));
        self::assertSame('true', $crawler->filter('[data-wizard-length]')->attr('data-length-picked'));
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM attempt'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function lengthsThatAreNoPreset(): iterable
    {
        yield 'between two presets' => ['17'];
        yield 'above every preset' => ['500'];
        yield 'below every preset' => ['1'];
        yield 'a number with a sign' => ['+10'];
    }

    /**
     * @param array<string, string> $fields
     */
    #[DataProvider('defaultPresetsOfRefusedSetups')]
    public function testARefusedSetupWithNoLengthChecksItsDefaultPreset(array $fields, string $expected): void
    {
        $token = $this->tokenFromPage('/quiz/new', 'form.setup-form input[name="_token"]');

        $crawler = $this->client->request('POST', '/quiz', ['_token' => $token, 'length' => '', 'topics' => ['nope']] + $fields);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame($expected, $this->checkedLength($crawler));
        self::assertSame('false', $crawler->filter('[data-wizard-length]')->attr('data-length-picked'));
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function defaultPresetsOfRefusedSetups(): iterable
    {
        yield 'training' => [['mode' => 'training'], '10'];
        yield 'exam' => [['mode' => 'exam'], '60'];
        yield 'no mode' => [[], '10'];
        yield 'a mode the form does not offer' => [['mode' => 'drill'], '10'];
    }

    public function testAnEmptyLengthStartsTheDefault(): void
    {
        $attemptId = $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '']);

        self::assertSame(10, $this->attemptRow($attemptId)['length']);
    }

    public function testAbandonClosesTheAttemptAndForgetsIt(): void
    {
        $attemptId = $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '5']);
        $crawler = $this->client->request('GET', '/quiz/q/1');

        $this->client->submit($crawler->selectButton('Abandon')->form());

        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-notice', 'abandoned');
        self::assertSame(AttemptStatus::Abandoned->value, $this->attemptRow($attemptId)['status']);
        $this->client->request('GET', '/quiz/q/1');
        self::assertResponseRedirects('/quiz/new');
    }

    public function testAbandonDiscardsTheAnswersOfATrainingAndLeavesItsQuestionsUnseen(): void
    {
        $attemptId = $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '5']);
        $this->answer(1, $this->correctKeys(1));
        $crawler = $this->client->request('GET', '/quiz/q/2');

        $this->client->submit($crawler->selectButton('Abandon')->form());
        $this->client->followRedirect();

        self::assertSelectorTextContains('.alert-notice', 'its answers do not count in the stats');
        self::assertSame(AttemptStatus::Abandoned->value, $this->attemptRow($attemptId)['status']);
        self::assertSame([], $this->scoredQuestionIds());
        self::assertSame([], $this->seenQuestionIds());
    }

    public function testNewStartFinishesAnOpenTrainingThatHasAnAnswer(): void
    {
        $firstId = $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '5']);
        $this->answer(1, $this->correctKeys(1));
        $this->answer(2, $this->wrongKeys(2));
        $answered = $this->connection->fetchFirstColumn('SELECT question_id FROM attempt_item WHERE attempt_id = ? AND answered_at IS NOT NULL ORDER BY question_id', [$firstId]);

        $secondId = $this->startQuiz(self::EXAM_FIRST_DOMAIN + ['length' => '5']);

        $first = $this->attemptRow($firstId);
        self::assertSame([AttemptStatus::Finished->value, 2, 1], [$first['status'], $first['scored_count'], $first['correct_count']]);
        self::assertNotNull($first['finished_at']);
        self::assertSame(2, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM attempt_item WHERE attempt_id = ? AND was_scored = 1', [$firstId]));
        self::assertSame(AttemptStatus::Active->value, $this->attemptRow($secondId)['status']);
        self::assertSame(1, $this->countActive());
        self::assertCount(2, $answered);
        self::assertSame($answered, $this->scoredQuestionIds());
        self::assertSame($answered, $this->seenQuestionIds());
        $this->client->request('GET', "/attempts/{$firstId}");
        self::assertResponseIsSuccessful();
    }

    public function testNewStartAbandonsAnOpenTrainingWithoutAnAnswer(): void
    {
        $firstId = $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '5']);
        $this->client->request('GET', '/quiz/q/1');

        $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '5']);

        self::assertSame(AttemptStatus::Abandoned->value, $this->attemptRow($firstId)['status']);
        self::assertSame([], $this->scoredQuestionIds());
        self::assertSame([], $this->seenQuestionIds());
    }

    public function testNewStartAbandonsAnOpenExamThatHasAnAnswerAndLeavesItsQuestionsUnseen(): void
    {
        $firstId = $this->startQuiz(self::EXAM_FIRST_DOMAIN + ['length' => '5']);
        $this->answer(1, $this->correctKeys(1), ['go' => 'next']);

        $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '5']);

        self::assertSame(AttemptStatus::Abandoned->value, $this->attemptRow($firstId)['status']);
        self::assertSame([], $this->scoredQuestionIds());
        self::assertSame([], $this->seenQuestionIds());
    }

    public function testStartHintsTellWhatANewStartDoesToTheOpenQuiz(): void
    {
        $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '5']);
        $abandons = 'Starting a new one abandons it.';
        $finishes = 'Starting a new one finishes it and keeps your answers.';

        self::assertStringContainsString($abandons, $this->client->request('GET', '/')->filter('.start-warning')->text());
        self::assertStringContainsString($abandons, $this->client->request('GET', '/quiz/new')->filter('.alert-notice')->text());
        $this->answer(1, $this->correctKeys(1));

        self::assertStringContainsString($finishes, $this->client->request('GET', '/')->filter('.start-warning')->text());
        self::assertStringContainsString($finishes, $this->client->request('GET', '/quiz/new')->filter('.alert-notice')->text());
        $this->client->restart();
        $this->logIn();
        self::assertStringContainsString($finishes, $this->client->request('GET', '/')->filter('.start-warning')->text());
        $this->startQuiz(self::EXAM_FIRST_DOMAIN + ['length' => '5']);
        $this->answer(1, $this->correctKeys(1), ['go' => 'next']);

        self::assertStringContainsString($abandons, $this->client->request('GET', '/')->filter('.start-warning')->text());
    }

    public function testResumeBringsTheOpenAttemptIntoANewSession(): void
    {
        $attemptId = $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '5']);
        $this->answer(1, $this->correctKeys(1));
        $this->client->restart();
        $this->logIn();

        $this->client->request('GET', '/quiz/q/2');
        self::assertResponseRedirects('/quiz/new');
        $dashboard = $this->client->request('GET', '/');
        $this->client->submit($dashboard->selectButton('Resume')->form());

        self::assertResponseRedirects('/quiz/q/2');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSame(AttemptStatus::Active->value, $this->attemptRow($attemptId)['status']);
    }

    public function testRequestNeverChoosesTheAttempt(): void
    {
        $ownId = $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '5']);
        $otherId = $this->createOtherActiveAttempt();
        $otherBefore = $this->connection->fetchAllAssociative('SELECT * FROM attempt_item WHERE attempt_id = ? ORDER BY id', [$otherId]);

        $crawler = $this->client->request('GET', "/quiz/q/1?attempt={$otherId}&id={$otherId}");
        $fields = $this->hiddenFields($crawler, 'form.question-form');
        self::assertSame((string)$ownId, $fields['active_attempt_id']);
        $this->client->request('POST', "/quiz/q/1?attempt={$otherId}", $fields + ['attempt' => $otherId, 'id' => $otherId, 'answers' => $this->correctKeys(1)]);

        self::assertResponseRedirects('/quiz/q/1/feedback');
        self::assertNotNull($this->itemRow(1)['selected_keys']);
        self::assertSame($otherBefore, $this->connection->fetchAllAssociative('SELECT * FROM attempt_item WHERE attempt_id = ? ORDER BY id', [$otherId]));
        $this->client->request('GET', "/attempts/{$otherId}");
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->client->request('GET', "/attempts/{$ownId}");
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testEveryPostNeedsItsCsrfToken(): void
    {
        $this->client->request('POST', '/quiz', self::TRAINING_FIRST_DOMAIN + ['length' => '5']);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM attempt'));

        $attemptId = $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '5']);
        $before = $this->snapshot();

        foreach (['/quiz/q/1', '/quiz/finish', '/quiz/abandon', '/quiz/resume'] as $path) {
            $this->client->request('POST', $path, ['_token' => 'not-the-token', 'answers' => $this->correctKeys(1)]);
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, $path);
        }

        self::assertSame($before, $this->snapshot());
        self::assertSame(AttemptStatus::Active->value, $this->attemptRow($attemptId)['status']);
    }

    public function testStateChangesRefuseGet(): void
    {
        $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '5']);

        foreach (['/quiz', '/quiz/finish', '/quiz/abandon', '/quiz/resume'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED, $path);
        }
    }

    public function testGetNeverWrites(): void
    {
        $finishedId = $this->startQuiz(self::EXAM_FIRST_DOMAIN + ['length' => '5']);
        $this->answer(1, $this->correctKeys(1), ['go' => 'finish']);
        $activeId = $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '5']);
        $this->answer(1, $this->wrongKeys(1));
        $before = $this->snapshot();
        $paths = ['/', '/quiz/new', '/quiz/q/1', '/quiz/q/1/feedback', '/quiz/q/2', '/quiz/q/2/feedback', '/quiz/q/3', '/quiz/q/99', '/quiz/review', '/attempts', "/attempts/{$finishedId}", "/attempts/{$activeId}"];

        foreach ($paths as $path) {
            $this->client->request('GET', $path);
            self::assertLessThan(Response::HTTP_INTERNAL_SERVER_ERROR, $this->client->getResponse()->getStatusCode(), $path);
        }

        self::assertSame($before, $this->snapshot());
    }

    public function testAttemptListLinksOnlyClosedAttempts(): void
    {
        $finishedId = $this->startQuiz(self::TRAINING_FIRST_DOMAIN + ['length' => '5']);
        $controls = $this->client->request('GET', '/quiz/q/1');
        $this->client->request('POST', '/quiz/finish', $this->hiddenFields($controls, 'form[action="/quiz/finish"]'));
        $activeId = $this->startQuiz(self::EXAM_FIRST_DOMAIN + ['length' => '5']);

        $crawler = $this->client->request('GET', '/attempts');

        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('tr.attempt-row'));
        self::assertCount(1, $crawler->filter("a[href=\"/attempts/{$finishedId}\"]"));
        self::assertCount(0, $crawler->filter("a[href=\"/attempts/{$activeId}\"]"));
        $this->client->request('GET', "/attempts/{$finishedId}");
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/attempts/999999');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    private function seedQuestions(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $questions = [];

        for ($index = 1; $index <= 12; ++$index) {
            $text = (1 === $index) ? self::SHARED_TEXT : null;
            $questions[] = $this->makeQuestion("agentic{$index}", [true, false, true, false], docUrl: self::DOC_URL, text: $text, explanation: self::EXPLANATION);
        }

        for ($index = 1; $index <= 2; ++$index) {
            $questions[] = $this->makeQuestion("legacy{$index}", category: '1.2 Multi-agent systems', relevance: Relevance::Legacy, docUrl: self::DOC_URL, explanation: self::EXPLANATION);
        }

        for ($index = 1; $index <= 3; ++$index) {
            $questions[] = $this->makeQuestion("tools{$index}", category: '2.1 Tool interfaces', examTopic: ExamTopic::ToolDesignMcp);
        }

        $questions[] = $this->makeQuestion('mine:shared', bank: Bank::Private, text: '  which setting forces a TOOL call? ');

        for ($index = 1; $index <= self::PRIVATE_POOL; ++$index) {
            $questions[] = $this->makeQuestion("mine:own{$index}", bank: Bank::Private, category: '2.1 Tool interfaces', examTopic: ExamTopic::ToolDesignMcp);
        }

        for ($index = 1; $index <= 2; ++$index) {
            $questions[] = $this->makeQuestion("outdated{$index}", category: '3.1 CLAUDE.md files', relevance: Relevance::Outdated, examTopic: ExamTopic::ClaudeCode);
        }

        foreach ($questions as $question) {
            $entityManager->persist($question);
        }

        $entityManager->flush();
    }

    // The pool also holds legacy questions with one correct answer.
    private function firstPositionWithTwoCorrectAnswers(int $length): int
    {
        $result = 0;

        for ($position = $length; 1 <= $position; --$position) {
            if ((self::MARKS_TEST_KEYS === count($this->correctKeys($position))) && (self::MARKS_TEST_KEYS === count($this->wrongKeys($position)))) {
                $result = $position;
            }
        }

        self::assertNotSame(0, $result);

        return $result;
    }

    private function answerText(string $key): string
    {
        $separator = (int)strrpos($key, '-');
        $name = substr($key, 0, $separator);
        $letter = substr($key, $separator + 1);

        return "Answer {$letter} of {$name}";
    }

    private function checkedLength(Crawler $crawler): ?string
    {
        $checked = $crawler->filter('input[name="length"][checked]');

        return (0 === $checked->count()) ? null : $checked->attr('value');
    }

    /**
     * @return list<int>
     */
    private function scoredQuestionIds(): array
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $events = self::getContainer()->get(StatsRepository::class)->answerEvents($this->testUser($entityManager), Certification::ClaudeArchitect);
        $ids = array_map(static fn (AnswerEvent $event): int => $event->questionId, $events);
        sort($ids);

        return $ids;
    }

    /**
     * @return list<int>
     */
    private function seenQuestionIds(): array
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        return self::getContainer()->get(AttemptItemRepository::class)->findSeenQuestionIds($this->testUser($entityManager));
    }

    private function countActive(): int
    {
        return $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM attempt WHERE status = ?', [AttemptStatus::Active->value]);
    }

    private function createOtherActiveAttempt(): int
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $question = $entityManager->getRepository(Question::class)->findOneBy(['stableKey' => 'claude-architect:agentic5']);
        self::assertNotNull($question);
        $attempt = new Attempt($this->testUser($entityManager), AttemptMode::Training, Certification::ClaudeArchitect, [(int)$question->getId()], 7, new DateTimeImmutable(), null);
        new AttemptItem($attempt, 1, $question, array_column($question->getAnswers(), 'key'));
        $entityManager->persist($attempt);
        $entityManager->flush();

        return (int)$attempt->getId();
    }
}
