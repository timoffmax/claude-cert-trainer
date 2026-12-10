<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Doctrine\DbValue;
use App\Entity\Question;
use App\Entity\QuestionFix;
use App\Enum\CheckVerdict;
use App\Enum\FixStatus;
use App\Tests\CheckFactoryTrait;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\QuestionFactoryTrait;
use App\Tests\QuizBrowserTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;

/**
 * The "skip questions the answer check doubts" rule of a quiz: the pool, the defaults by mode and the pages that show it.
 */
final class SkipDoubtedTest extends WebTestCase
{
    use CheckFactoryTrait;
    use MigratedDatabaseTrait;
    use QuestionFactoryTrait;
    use QuizBrowserTrait;

    private const array TRAINING = ['mode' => 'training', 'length' => '20'];

    private const array EXAM = ['mode' => 'exam', 'length' => '20'];

    /** The questions no check doubts, or whose doubt a current override settles. */
    private const array KEPT = ['boundary', 'no-check', 'outdated-check', 'overridden', 'trusted'];

    private const array DOUBTED = ['disputed', 'medium-trust', 'stale-override', 'unsure', 'wrong'];

    /** The start of a seeded question's stable key, before its text key. */
    private const string KEY_PREFIX = 'claude-architect:';

    private const string RULE_TEXT = '· doubted questions skipped';

    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->connection = $this->resetDatabase($this->client->getKernel());
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->seedQuestions();
        $this->logIn();
    }

    public function testAnExamLeavesOutTheDoubtedQuestionsByDefault(): void
    {
        $attemptId = $this->startQuiz(self::EXAM);

        self::assertSame(self::KEPT, $this->pickedKeys($attemptId));
        self::assertSame(1, DbValue::toInt($this->attemptRow($attemptId)['skips_doubted']));
    }

    public function testATrainingKeepsTheDoubtedQuestionsByDefault(): void
    {
        $attemptId = $this->startQuiz(self::TRAINING);
        $all = [...self::KEPT, ...self::DOUBTED];
        sort($all);

        self::assertSame($all, $this->pickedKeys($attemptId));
        self::assertSame(0, DbValue::toInt($this->attemptRow($attemptId)['skips_doubted']));
    }

    public function testTheTickedBoxMakesATrainingSkipAndTheUntickedBoxMakesAnExamKeep(): void
    {
        $trainingId = $this->startQuiz(self::TRAINING + ['skip_doubted' => '1']);
        $examId = $this->startQuiz(self::EXAM + ['skip_doubted' => '0']);

        self::assertSame(self::KEPT, $this->pickedKeys($trainingId));
        self::assertSame(1, DbValue::toInt($this->attemptRow($trainingId)['skips_doubted']));
        self::assertCount(10, $this->pickedKeys($examId));
        self::assertSame(0, DbValue::toInt($this->attemptRow($examId)['skips_doubted']));
    }

    public function testAnUnknownValueOfTheBoxTakesTheDefaultOfTheMode(): void
    {
        $attemptId = $this->startQuiz(self::EXAM + ['skip_doubted' => 'yes']);

        self::assertSame(self::KEPT, $this->pickedKeys($attemptId));
    }

    public function testTheTimedExamLeavesOutTheDoubtedQuestions(): void
    {
        $attemptId = $this->startQuiz(['mode' => 'timed_exam']);

        self::assertSame(self::KEPT, $this->pickedKeys($attemptId));
        self::assertSame(1, DbValue::toInt($this->attemptRow($attemptId)['skips_doubted']));
    }

    public function testASetupWithOnlyDoubtedQuestionsShowsTheEmptyPoolErrorAndStartsNothing(): void
    {
        $this->doubtEveryQuestion();
        $token = $this->tokenFromPage('/quiz/new', 'form.setup-form input[name="_token"]');

        $crawler = $this->client->request('POST', '/quiz', ['_token' => $token] + self::EXAM);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['No question matches this setup.'], $crawler->filter('#setup-step-3 [data-wizard-server-error]')->each(static fn (Crawler $error): string => $error->text()));
        self::assertStringContainsString('This setup skips the questions the answer check doubts.', $crawler->filter('[data-wizard-setup-hint]')->text());
        self::assertCount(1, $crawler->filter('input[type="checkbox"][name="skip_doubted"][checked]'));
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM attempt'));
    }

    public function testATimedExamWithOnlyDoubtedQuestionsShowsItsOwnError(): void
    {
        $this->doubtEveryQuestion();
        $token = $this->tokenFromPage('/quiz/new', '.timed-offer form.timed-start input[name="_token"]');

        $crawler = $this->client->request('POST', '/quiz', ['_token' => $token, 'mode' => 'timed_exam']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['No question matches this setup.'], $crawler->filter('.timed-offer [data-timed-error]')->extract(['_text']));
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM attempt'));
    }

    public function testTheSetupPageOffersTheBoxUntickedWithItsOffValueAndTheDefaultOfEachMode(): void
    {
        $crawler = $this->client->request('GET', '/quiz/new');
        $step = $crawler->filter('form.setup-form #setup-step-3');

        self::assertSame(['0'], $step->filter('input[type="hidden"][name="skip_doubted"]')->extract(['value']));
        self::assertSame(['1'], $step->filter('input[type="checkbox"][name="skip_doubted"][data-wizard-skip-doubted]')->extract(['value']));
        self::assertCount(0, $step->filter('input[name="skip_doubted"][checked]'));
        self::assertCount(0, $step->filter('fieldset[data-wizard-required] input[name="skip_doubted"]'));
        self::assertSame('Skip questions the answer check doubts', $step->filter('label.choice')->text());
        self::assertStringContainsString('a trust below 80%', $step->filter('#skip-doubted-hint')->text());
        self::assertSame('The default: on for an exam, off for training.', $step->filter('#skip-doubted-hint .wizard-only')->text());
        self::assertSame(['false', 'true'], $crawler->filter('form.setup-form input[name="mode"]')->extract(['data-skips-doubted']));
        self::assertStringContainsString('It skips the questions the answer check doubts.', $crawler->filter('.timed-offer .hint')->text());
    }

    /**
     * @param array<string, string> $fields
     */
    #[DataProvider('lastSetups')]
    public function testTheSetupPageOpensWithTheRuleOfTheLastSetup(array $fields, int $expectedTicked): void
    {
        $this->startQuiz($fields);

        $crawler = $this->client->request('GET', '/quiz/new');

        self::assertCount(1, $crawler->filter('[data-wizard-last-setup]'));
        self::assertCount($expectedTicked, $crawler->filter('input[type="checkbox"][name="skip_doubted"][checked]'));
    }

    /**
     * @return iterable<string, array{array<string, string>, int}>
     */
    public static function lastSetups(): iterable
    {
        yield 'an exam with its default' => [self::EXAM, 1];
        yield 'an exam that kept the doubted questions' => [self::EXAM + ['skip_doubted' => '0'], 0];
        yield 'a training with its default' => [self::TRAINING, 0];
        yield 'a training that skipped the doubted questions' => [self::TRAINING + ['skip_doubted' => '1'], 1];
    }

    /**
     * @param array<string, string> $fields
     */
    #[DataProvider('setupsStoredBeforeTheRule')]
    public function testALastSetupStoredBeforeTheRuleOpensWithTheDefaultOfItsMode(array $fields, int $expectedTicked): void
    {
        $attemptId = $this->startQuiz($fields);
        $this->connection->executeStatement('UPDATE attempt SET skips_doubted = NULL WHERE id = ?', [$attemptId]);

        $crawler = $this->client->request('GET', '/quiz/new');
        $list = $this->client->request('GET', '/attempts');

        self::assertCount(1, $crawler->filter('[data-wizard-last-setup]'));
        self::assertCount($expectedTicked, $crawler->filter('input[type="checkbox"][name="skip_doubted"][checked]'));
        self::assertCount(0, $list->filter('.doubt-rule'));
    }

    /**
     * @return iterable<string, array{array<string, string>, int}>
     */
    public static function setupsStoredBeforeTheRule(): iterable
    {
        yield 'an exam' => [self::EXAM, 1];
        yield 'a training' => [self::TRAINING, 0];
    }

    /**
     * @param array<string, string> $fields
     */
    #[DataProvider('refusedSetups')]
    public function testARefusedSetupShowsTheBoxAsPostedOrAsTheDefaultOfItsMode(array $fields, int $expectedTicked): void
    {
        $token = $this->tokenFromPage('/quiz/new', 'form.setup-form input[name="_token"]');

        $crawler = $this->client->request('POST', '/quiz', ['_token' => $token, 'length' => '17'] + $fields);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertCount($expectedTicked, $crawler->filter('input[type="checkbox"][name="skip_doubted"][checked]'));
    }

    /**
     * @return iterable<string, array{array<string, string>, int}>
     */
    public static function refusedSetups(): iterable
    {
        yield 'an exam without the field' => [['mode' => 'exam'], 1];
        yield 'an exam with the box unticked' => [['mode' => 'exam', 'skip_doubted' => '0'], 0];
        yield 'a training without the field' => [['mode' => 'training'], 0];
        yield 'a training with the box ticked' => [['mode' => 'training', 'skip_doubted' => '1'], 1];
        yield 'no mode' => [[], 0];
    }

    public function testTheAttemptPagesShowTheRuleOnlyForAnAttemptThatSkipped(): void
    {
        $skippedId = $this->startQuiz(self::TRAINING + ['skip_doubted' => '1']);
        $this->answer(1, $this->correctKeys(1));
        $keptId = $this->startQuiz(self::TRAINING);
        $this->answer(1, $this->correctKeys(1));
        $this->startQuiz(self::EXAM);

        $list = $this->client->request('GET', '/attempts');
        $rules = $list->filter('tr.attempt-row')->each(static fn (Crawler $row): int => $row->filter('.doubt-rule')->count());
        $skipped = $this->client->request('GET', "/attempts/{$skippedId}");
        $skippedRules = $skipped->filter('.attempt-summary .doubt-rule')->extract(['_text']);
        $kept = $this->client->request('GET', "/attempts/{$keptId}");

        self::assertSame([1, 0, 1], $rules);
        self::assertSame(self::RULE_TEXT, $list->filter('tr.attempt-row .doubt-rule')->first()->text());
        self::assertSame([self::RULE_TEXT], $skippedRules);
        self::assertCount(0, $kept->filter('.doubt-rule'));
    }

    public function testADrillKeepsTheDoubtedQuestions(): void
    {
        $this->startQuiz(self::TRAINING);
        $position = $this->positionOf('wrong');
        $this->answer($position, $this->wrongKeys($position));
        $this->startQuiz(self::TRAINING);
        $token = $this->tokenFromPage('/weak', 'form.drill-form input[name="_token"]');

        $this->client->request('POST', '/drill', ['_token' => $token, 'topic' => '', 'length' => '']);

        self::assertResponseRedirects('/quiz/q/1');
        $drillId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        self::assertSame(['wrong'], $this->pickedKeys($drillId));
        self::assertSame(0, DbValue::toInt($this->attemptRow($drillId)['skips_doubted']));
    }

    private function seedQuestions(): void
    {
        $keys = [...self::KEPT, ...self::DOUBTED];
        $questions = [];

        foreach ($keys as $key) {
            $questions[$key] = $this->makeQuestion($key);
            $this->entityManager->persist($questions[$key]);
        }

        $this->entityManager->flush();
        $this->storeCheck($questions['trusted'], CheckVerdict::Correct, 95);
        $this->storeCheck($questions['boundary'], CheckVerdict::Correct, 80);
        $this->storeCheck($questions['outdated-check'], CheckVerdict::Wrong, 10, contentHash: 'an-older-hash');
        $this->storeCheck($questions['overridden'], CheckVerdict::Wrong, 10);
        $this->storeCheck($questions['wrong'], CheckVerdict::Wrong, 95);
        $this->storeCheck($questions['unsure'], CheckVerdict::Unsure, 95);
        $this->storeCheck($questions['medium-trust'], CheckVerdict::Correct, 79);
        $this->storeCheck($questions['stale-override'], CheckVerdict::Wrong, 10);
        $this->storeCheck($questions['disputed'], CheckVerdict::Wrong, 10);
        $this->storeFix($questions['overridden'], FixStatus::Overridden, isStale: false);
        $this->storeFix($questions['stale-override'], FixStatus::Overridden, isStale: true);
        $this->storeFix($questions['disputed'], FixStatus::Disputed, isStale: false);
    }

    private function storeFix(Question $question, FixStatus $status, bool $isStale): void
    {
        $keys = (FixStatus::Overridden === $status) ? ["{$this->textKeyOf($question)}-b"] : [];
        $now = new DateTimeImmutable();
        $fix = new QuestionFix($question, $status, $keys, note: null, docUrl: null, now: $now);

        if ($isStale) {
            $fix->restore($status, $keys, note: null, docUrl: null, basedOnHash: 'an-older-hash', updatedAt: $now);
        }

        $this->entityManager->persist($fix);
        $this->entityManager->flush();
    }

    private function doubtEveryQuestion(): void
    {
        $this->connection->executeStatement('DELETE FROM question_fix');
        $this->connection->executeStatement('DELETE FROM question_check');
        $questions = $this->entityManager->getRepository(Question::class)->findAll();

        foreach ($questions as $question) {
            $this->storeCheck($question, CheckVerdict::Unsure, 50);
        }
    }

    private function textKeyOf(Question $question): string
    {
        $parts = explode(':', $question->getStableKey());

        return end($parts);
    }

    /**
     * @return list<string> the text keys of the attempt's questions, sorted
     */
    private function pickedKeys(int $attemptId): array
    {
        $stableKeys = $this->connection->fetchFirstColumn('SELECT q.stable_key FROM attempt_item i JOIN question q ON q.id = i.question_id WHERE i.attempt_id = ? ORDER BY q.stable_key', [$attemptId]);

        return array_map(static fn (mixed $stableKey): string => substr(DbValue::toString($stableKey), strlen(self::KEY_PREFIX)), $stableKeys);
    }

    private function positionOf(string $textKey): int
    {
        return $this->fetchInt($this->connection, 'SELECT i.position FROM attempt_item i JOIN question q ON q.id = i.question_id WHERE i.attempt_id = ? AND q.stable_key = ?', [$this->attemptId, self::KEY_PREFIX . $textKey]);
    }
}
