<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Tests\MigratedDatabaseTrait;
use App\Tests\QuestionFactoryTrait;
use App\Tests\QuizBrowserTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Response;

/**
 * The question grid of an exam run, whose cells save the open page, and the step before the finish.
 */
final class ExamFinishStepTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use ExamSeedTrait;
    use MigratedDatabaseTrait;
    use QuestionFactoryTrait;
    use QuizBrowserTrait;

    private const string STARTED_AT = '2026-12-07 10:00:00';

    private const string DEADLINE = '2026-12-07 12:00:00';

    private const string LAST_GRACE_SECOND = '2026-12-07 12:00:05';

    private const string AFTER_GRACE = '2026-12-07 12:00:06';

    private const array EXAM = ['mode' => 'exam', 'length' => '5'];

    private const array TRAINING = ['mode' => 'training', 'length' => '5'];

    private const array TIMED_EXAM = ['mode' => 'timed_exam'];

    /** The length of EXAM and TRAINING, one less than the seeded bank. */
    private const int RUN_LENGTH = 5;

    private const int TIMED_EXAM_LENGTH = 6;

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

    public function testGridCellsAreSubmitButtonsOfTheAnswerFormAfterItsOwnButtons(): void
    {
        $this->startQuiz(self::EXAM);
        $this->answer(1, $this->correctKeys(1), ['go' => 'next', 'flagged' => '1']);

        $page = $this->client->request('GET', '/quiz/q/2');

        $cells = $page->filter('.position-grid button.grid-cell');
        self::assertCount(self::RUN_LENGTH, $cells);
        self::assertCount(0, $page->filter('.position-grid a'));
        self::assertSame('question-form', $page->filter('form.question-form')->attr('id'));
        self::assertCount(self::RUN_LENGTH, $page->filter('.position-grid button[type="submit"][form="question-form"][name="go"]'));
        self::assertSame(['goto-1', 'goto-2', 'goto-3', 'goto-4', 'goto-5'], $cells->extract(['value']));
        self::assertSame('1⚑, answered, flagged', $cells->eq(0)->text());
        self::assertSame('2', $page->filter('.position-grid button[aria-current="page"]')->text());
        self::assertSame('next', $page->filter('button[name="go"]')->first()->attr('value'));
        self::assertStringNotContainsString('do not save', $page->filter('.question-grid')->text());
    }

    public function testGridJumpSavesTheOpenAnswerAndTheFlagThenOpensTheCell(): void
    {
        $attemptId = $this->startQuiz(self::EXAM);

        $this->answer(2, $this->correctKeys(2), ['go' => 'goto-4', 'flagged' => '1']);

        self::assertResponseRedirects('/quiz/q/4');
        $item = $this->itemRow(2);
        self::assertNotNull($item['selected_keys']);
        self::assertSame(1, $this->intCell($item, 'flagged'));
        self::assertSame('active', $this->attemptRow($attemptId)['status']);
    }

    public function testGridJumpWithNoTickedBoxClearsTheAnswerAndTheFlag(): void
    {
        $this->startQuiz(self::EXAM);
        $this->answer(2, $this->correctKeys(2), ['go' => 'stay', 'flagged' => '1']);

        $this->answer(2, [], ['go' => 'goto-1']);

        self::assertResponseRedirects('/quiz/q/1');
        $item = $this->itemRow(2);
        self::assertNull($item['selected_keys']);
        self::assertSame(0, $this->intCell($item, 'flagged'));
    }

    /**
     * @param array<string, string> $setup
     */
    #[DataProvider('provideSetupsAndWhetherTheBrowserMayStoreTheQuestionPage')]
    public function testOnlyAnExamRunsQuestionPageForbidsTheBrowserToStoreIt(array $setup, bool $isStorable): void
    {
        $this->startQuiz($setup);

        $this->client->request('GET', '/quiz/q/1');

        self::assertResponseIsSuccessful();
        $cacheControl = (string)$this->client->getResponse()->headers->get('Cache-Control');
        self::assertSame($isStorable, false === str_contains($cacheControl, 'no-store'), $cacheControl);
    }

    /**
     * @return iterable<string, array{array<string, string>, bool}>
     */
    public static function provideSetupsAndWhetherTheBrowserMayStoreTheQuestionPage(): iterable
    {
        yield 'exam' => [self::EXAM, false];
        yield 'timed exam' => [self::TIMED_EXAM, false];
        yield 'training' => [self::TRAINING, true];
    }

    #[DataProvider('provideCellValuesThatNameNoQuestion')]
    public function testGridJumpToAPositionOutsideTheAttemptSavesAndStaysOnThePage(string $go): void
    {
        $this->startQuiz(self::EXAM);

        $this->answer(2, $this->correctKeys(2), ['go' => $go]);

        self::assertResponseRedirects('/quiz/q/2');
        self::assertNotNull($this->itemRow(2)['selected_keys']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideCellValuesThatNameNoQuestion(): iterable
    {
        yield 'zero' => ['goto-0'];
        yield 'past the last question' => ['goto-6'];
        yield 'no number' => ['goto-'];
        yield 'text' => ['goto-abc'];
        yield 'negative' => ['goto--1'];
        yield 'signed' => ['goto-+3'];
        yield 'a number with a tail' => ['goto-3x'];
        yield 'a decimal' => ['goto-3.0'];
        yield 'too long for an int' => ['goto-99999999999999999999999'];
    }

    public function testTrainingIgnoresAGridValue(): void
    {
        $this->startQuiz(self::TRAINING);

        $this->answer(1, $this->correctKeys(1), ['go' => 'goto-3']);

        self::assertResponseRedirects('/quiz/q/1/feedback');
    }

    public function testFinishButtonOfAnExamSavesThePageAndOpensTheStepBeforeTheFinish(): void
    {
        $attemptId = $this->startQuiz(self::EXAM);
        $page = $this->client->request('GET', '/quiz/q/3');
        self::assertCount(1, $page->filter('form.question-form button[name="go"][value="review"]'));
        self::assertCount(0, $page->filter('form.question-form button[name="go"][value="finish"]'));

        $this->answer(3, $this->correctKeys(3), ['go' => 'review', 'flagged' => '1']);

        self::assertResponseRedirects('/quiz/review');
        self::assertNotNull($this->itemRow(3)['selected_keys']);
        $attempt = $this->attemptRow($attemptId);
        self::assertSame('active', $attempt['status']);
        self::assertNull($attempt['finished_at']);
    }

    public function testStepBeforeTheFinishCountsTheAnswersAndLinksToTheOpenAndFlaggedQuestions(): void
    {
        $attemptId = $this->startQuiz(self::EXAM);
        $this->answer(1, $this->correctKeys(1), ['go' => 'next']);
        $this->answer(2, [], ['go' => 'next', 'flagged' => '1']);
        $this->answer(4, $this->wrongKeys(4), ['go' => 'review', 'flagged' => '1']);

        $page = $this->client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertSame('2', $page->filter('.count-answered')->text());
        self::assertSame('3', $page->filter('.count-unanswered')->text());
        self::assertSame('2', $page->filter('.count-flagged')->text());
        self::assertSame(['/quiz/q/2', '/quiz/q/3', '/quiz/q/5'], $page->filter('.summary-unanswered a')->extract(['href']));
        self::assertSame(['/quiz/q/2', '/quiz/q/4'], $page->filter('.summary-flagged a')->extract(['href']));
        self::assertSame('/quiz/q/2', $page->filter('a.back-to-questions')->attr('href'));
        self::assertCount(0, $page->filter('.verdict, .verdict-banner, .answer-mark, .exam-timer, script[src^="/assets/js/timer-"]'));
        $form = $page->filter('form.finish-form');
        self::assertSame('/quiz/finish', $form->attr('action'));
        self::assertSame('post', $form->attr('method'));
        self::assertSame('Finish and see the result', $form->filter('button[type="submit"]')->text());
        self::assertSame("{$attemptId}", $form->filter('input[name="active_attempt_id"]')->attr('value'));
        self::assertCount(1, $form->filter('input[name="_token"]'));
        self::assertCount(1, $page->filter('form[action="/quiz/abandon"]'));
    }

    public function testStepBeforeTheFinishMarksTheNewQuizLinkOfTheHeader(): void
    {
        $this->startQuiz(self::EXAM);

        $page = $this->client->request('GET', '/quiz/review');

        self::assertSame(['New quiz'], $page->filter('.site-nav a[aria-current="true"]')->extract(['_text']));
    }

    public function testStepBeforeTheFinishSaysSoWhenNothingIsOpenOrFlagged(): void
    {
        $this->startQuiz(self::EXAM);

        for ($position = 1; self::RUN_LENGTH >= $position; ++$position) {
            $this->answer($position, $this->correctKeys($position), ['go' => 'next']);
        }

        $page = $this->client->request('GET', '/quiz/review');

        self::assertSame('5', $page->filter('.count-answered')->text());
        self::assertSame('0', $page->filter('.count-unanswered')->text());
        self::assertCount(1, $page->filter('.summary-all-answered'));
        self::assertCount(1, $page->filter('.summary-none-flagged'));
        self::assertCount(0, $page->filter('.summary-unanswered, .summary-flagged'));
        self::assertSame('/quiz/q/5', $page->filter('a.back-to-questions')->attr('href'));
    }

    public function testStepBeforeTheFinishWritesNothing(): void
    {
        $this->startQuiz(self::EXAM);
        $this->answer(1, $this->correctKeys(1), ['go' => 'review', 'flagged' => '1']);
        $before = $this->snapshot();

        $this->client->request('GET', '/quiz/review');
        $this->client->request('GET', '/quiz/review');

        self::assertResponseIsSuccessful();
        self::assertSame($before, $this->snapshot());
    }

    public function testFinishFormOfTheStepClosesTheExamAndCountsUnansweredAsWrong(): void
    {
        $attemptId = $this->startQuiz(self::EXAM);
        $this->answer(1, $this->correctKeys(1), ['go' => 'review']);
        $page = $this->client->followRedirect();

        $this->client->request('POST', '/quiz/finish', $this->hiddenFields($page, 'form.finish-form'));

        self::assertResponseRedirects("/attempts/{$attemptId}");
        $attempt = $this->attemptRow($attemptId);
        self::assertSame('finished', $attempt['status']);
        self::assertSame(self::RUN_LENGTH, $attempt['scored_count']);
        self::assertSame(1, $attempt['correct_count']);
        $this->client->request('GET', '/quiz/review');
        self::assertResponseRedirects('/quiz/new');
    }

    public function testStepBeforeTheFinishNeedsAnActiveExamOfTheSignedInUser(): void
    {
        $this->client->request('GET', '/quiz/review');
        self::assertResponseRedirects('/quiz/new');

        $this->startQuiz(self::EXAM);
        $this->logIn('other-user');
        $this->client->request('GET', '/quiz/review');
        self::assertResponseRedirects('/quiz/new');
    }

    public function testStepBeforeTheFinishSendsATrainingBackToItsFirstOpenQuestion(): void
    {
        $this->startQuiz(self::TRAINING);
        $this->answer(1, $this->correctKeys(1));

        $this->client->request('GET', '/quiz/review');

        self::assertResponseRedirects('/quiz/q/2');
    }

    public function testStepBeforeTheFinishRefusesAPost(): void
    {
        $this->startQuiz(self::EXAM);

        $this->client->request('POST', '/quiz/review');

        self::assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED);
    }

    public function testTimedExamKeepsAHiddenFinishButtonForTheTimerAndShowsTheTimeOnTheStep(): void
    {
        $this->startQuiz(self::TIMED_EXAM);

        $question = $this->client->request('GET', '/quiz/q/1');
        $timerButton = $question->filter('form.question-form button[data-timer-finish]');
        self::assertCount(1, $timerButton);
        self::assertSame('finish', $timerButton->attr('value'));
        self::assertNotNull($timerButton->attr('hidden'));
        self::assertCount(1, $question->filter('form.question-form button[name="go"][value="review"]'));
        self::assertCount(1, $question->filter('button[data-timer-finish]'));

        $this->clock->modify('2026-12-07 11:30:00');
        $step = $this->client->request('GET', '/quiz/review');
        self::assertSame('1800', $step->filter('.exam-timer')->attr('data-seconds-left'));
        self::assertSame('30:00', $step->filter('.exam-timer-value')->text());
        self::assertCount(1, $step->filter('script[src^="/assets/js/timer-"]'));
        self::assertCount(1, $step->filter('button[data-timer-finish]'));
        self::assertCount(1, $step->filter('form.finish-form button[data-timer-finish]'));
    }

    public function testStepBeforeTheFinishShowsTimeIsUpAfterTheDeadlineAndWritesNothing(): void
    {
        $attemptId = $this->startQuiz(self::TIMED_EXAM);
        $this->answer(1, $this->correctKeys(1), ['go' => 'review']);
        $before = $this->snapshot();
        $this->clock->modify(self::DEADLINE);

        $page = $this->client->request('GET', '/quiz/review');

        self::assertResponseIsSuccessful();
        self::assertSame('Time is up', $page->filter('h1')->text());
        self::assertCount(1, $page->filter('form[action="/quiz/expired"]'));
        self::assertCount(0, $page->filter('form.finish-form'));
        self::assertSame($before, $this->snapshot());
        self::assertSame('active', $this->attemptRow($attemptId)['status']);
    }

    public function testFinishFormOfTheStepAtTheDeadlineClosesTheTimedExamAsExpired(): void
    {
        $attemptId = $this->startQuiz(self::TIMED_EXAM);
        $this->answer(1, $this->correctKeys(1), ['go' => 'review']);
        $page = $this->client->followRedirect();
        $this->clock->modify(self::DEADLINE);

        $this->client->request('POST', '/quiz/finish', $this->hiddenFields($page, 'form.finish-form'));

        self::assertResponseRedirects("/attempts/{$attemptId}");
        $attempt = $this->attemptRow($attemptId);
        self::assertSame('expired', $attempt['status']);
        self::assertSame(self::DEADLINE, $attempt['finished_at']);
        self::assertSame(self::TIMED_EXAM_LENGTH, $attempt['scored_count']);
        self::assertSame(1, $attempt['correct_count']);
    }

    #[DataProvider('provideGridAndStepButtons')]
    public function testAGridJumpOrTheStepButtonInTheGraceIsSavedAndClosesTheTimedExam(string $go): void
    {
        $attemptId = $this->startQuiz(self::TIMED_EXAM);
        $fields = $this->questionFields(2);
        $this->clock->modify(self::LAST_GRACE_SECOND);

        $this->client->request('POST', '/quiz/q/2', $fields + ['answers' => $this->correctKeys(2), 'go' => $go]);

        self::assertResponseRedirects("/attempts/{$attemptId}");
        self::assertSame('expired', $this->attemptRow($attemptId)['status']);
        self::assertNotNull($this->itemRow(2)['selected_keys']);
    }

    #[DataProvider('provideGridAndStepButtons')]
    public function testAGridJumpOrTheStepButtonAfterTheGraceSavesNothingAndClosesTheTimedExam(string $go): void
    {
        $attemptId = $this->startQuiz(self::TIMED_EXAM);
        $fields = $this->questionFields(2);
        $this->clock->modify(self::AFTER_GRACE);

        $this->client->request('POST', '/quiz/q/2', $fields + ['answers' => $this->correctKeys(2), 'go' => $go, 'flagged' => '1']);

        self::assertResponseRedirects("/attempts/{$attemptId}");
        $attempt = $this->attemptRow($attemptId);
        self::assertSame('expired', $attempt['status']);
        self::assertSame(self::DEADLINE, $attempt['finished_at']);
        $item = $this->itemRow(2);
        self::assertNull($item['selected_keys']);
        self::assertSame(0, $this->intCell($item, 'flagged'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideGridAndStepButtons(): iterable
    {
        yield 'a grid cell' => ['goto-4'];
        yield 'the step before the finish' => ['review'];
    }

    public function testAGridJumpNeedsTheCsrfTokenAndTheSessionsAttempt(): void
    {
        $this->startQuiz(self::EXAM);
        $fields = $this->questionFields(2);
        $before = $this->snapshot();

        $this->client->request('POST', '/quiz/q/2', ['_token' => 'not-the-token'] + $fields + ['answers' => $this->correctKeys(2), 'go' => 'goto-4']);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', '/quiz/q/2', ['active_attempt_id' => '999999'] + $fields + ['answers' => $this->correctKeys(2), 'go' => 'goto-4']);
        self::assertResponseRedirects('/');
        self::assertSame($before, $this->snapshot());
    }

    /**
     * @return array<string, string>
     */
    private function questionFields(int $position): array
    {
        $page = $this->client->request('GET', "/quiz/q/{$position}");

        return $this->hiddenFields($page, 'form.question-form');
    }
}
