<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Attempt;
use App\Entity\Question;
use App\Enum\AttemptMode;
use App\Enum\AttemptStatus;
use App\Enum\Certification;
use App\Enum\ExamTopic;
use App\Support\CertificationField;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\QuizBrowserTrait;
use App\Tests\TwoCertificationsTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Response;

/**
 * Proves that the stats page, the weak list, the review page, the dashboard and the runs they start use only the
 * certification the signed-in user selected. The seed answers every architect question right and every developer
 * question wrong, one question per domain.
 */
final class CertificationStatsPagesTest extends WebTestCase
{
    use CertificationPagesTrait;
    use ClockSensitiveTrait;
    use MigratedDatabaseTrait;
    use QuizBrowserTrait;
    use TwoCertificationsTrait;

    /** Long after the seeded answers of 7 December 2026, so that every answered question is due. */
    private const string NOW = '2027-03-01 12:00:00';

    private EntityManagerInterface $entityManager;

    /** @var array<string, array{questions: list<Question>, attempt: Attempt}> */
    private array $seeded = [];

    protected function setUp(): void
    {
        self::mockTime(self::NOW);
        $this->client = self::createClient();
        $this->connection = $this->resetDatabase($this->client->getKernel());
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->seeded = $this->seedTwoCertifications($this->entityManager);
    }

    /**
     * @return iterable<string, array{Certification, Certification}> the selected certification and the other one
     */
    public static function certifications(): iterable
    {
        yield 'architect' => [Certification::ClaudeArchitect, Certification::ClaudeDeveloper];
        yield 'developer' => [Certification::ClaudeDeveloper, Certification::ClaudeArchitect];
    }

    /**
     * @return iterable<string, array{Certification}>
     */
    public static function everyCertification(): iterable
    {
        foreach (Certification::cases() as $certification) {
            yield $certification->value => [$certification];
        }
    }

    #[DataProvider('everyCertification')]
    public function testStatsPageShowsTheDomainsTheBankAndThePassLineOfTheSelectedCertification(Certification $certification): void
    {
        $this->logInFor($certification);
        $labels = array_map(static fn (ExamTopic $topic): string => $topic->label(), ExamTopic::of($certification));

        $crawler = $this->client->request('GET', '/stats');

        self::assertResponseIsSuccessful();
        self::assertSame($labels, $this->texts($crawler, '.stats-topics .topic-row th'));
        self::assertSame($labels, $this->texts($crawler, '.stats-coverage .coverage-row th'));
        self::assertSame(["▾{$certification->pack()->bank()->label()}"], $this->texts($crawler, '.bank-name'));
        self::assertSame(
            "The line is {$certification->passMarkPercent()}% of right answers: an estimate of the pass mark. The real exam passes at {$certification->passScore()} of {$certification->scoreScale()} on a scaled score and publishes no percent.",
            $crawler->filter('.stats-exams .hint')->text(),
        );
        self::assertStringContainsString("against the {$certification->passMarkPercent()}% pass line", $crawler->filter('.readiness-hint')->text());
        self::assertSame(array_fill(0, 2 * count($labels), $certification->value), $crawler->filter('form.topic-practise input[name="certification"]')->extract(['value']));
    }

    #[DataProvider('certifications')]
    public function testWeakListShowsTheWeakQuestionsAndTheDomainsOfTheSelectedCertification(Certification $certification, Certification $other): void
    {
        $this->logInFor($certification);
        $isWeak = (Certification::ClaudeDeveloper === $certification);
        $topicValues = array_column(ExamTopic::of($certification), 'value');
        $weakCount = $isWeak ? count($topicValues) : 0;
        $foreignTopic = ExamTopic::of($other)[0]->value;

        $crawler = $this->client->request('GET', '/weak');
        $foreign = $this->client->request('GET', "/weak?topic={$foreignTopic}");

        self::assertCount($weakCount, $crawler->filter('.weak-row'));
        self::assertSame(['', ...$topicValues], $crawler->filter('form.question-filter select[name="topic"] option')->extract(['value']));
        self::assertSame($certification->value, $crawler->filter('form.drill-form input[name="certification"]')->attr('value'));
        self::assertCount($weakCount, $foreign->filter('.weak-row'));
        self::assertCount(0, $foreign->filter('form.question-filter option[selected]'));
        self::assertSame('', $foreign->filter('form.drill-form input[name="topic"]')->attr('value'));
    }

    public function testDrillAsksOnlyTheWeakQuestionsOfTheSelectedCertification(): void
    {
        $this->logInFor(Certification::ClaudeDeveloper);
        $crawler = $this->client->request('GET', '/weak');

        $this->client->submit($crawler->filter('form.drill-form')->form());

        self::assertResponseRedirects('/quiz/q/1');
        $attemptId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        self::assertSame([AttemptMode::Drill->value, Certification::ClaudeDeveloper->value], [$this->attemptRow($attemptId)['mode'], $this->attemptRow($attemptId)['certification']]);
        self::assertSame($this->seededIds(Certification::ClaudeDeveloper), $this->pickedQuestionIds($attemptId));
    }

    public function testDrillIsRefusedWithoutWeakQuestionsOfTheSelectedCertification(): void
    {
        $this->logInFor(Certification::ClaudeArchitect);
        $token = $this->tokenFromPage('/weak', 'form.drill-form input[name="_token"]');

        $this->client->request('POST', '/drill', ['_token' => $token]);

        self::assertResponseRedirects('/weak');
        self::assertSame(count($this->seeded), $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM attempt'));
    }

    public function testDrillOverADomainOfAnotherCertificationIsRefused(): void
    {
        $this->logInFor(Certification::ClaudeArchitect);
        $token = $this->tokenFromPage('/weak', 'form.drill-form input[name="_token"]');

        $this->client->request('POST', '/drill', ['_token' => $token, 'topic' => ExamTopic::DevClaudeCode->value]);

        self::assertResponseRedirects('/weak');
        self::assertSame(ExamTopic::MESSAGE_UNKNOWN, $this->client->followRedirect()->filter('.alert-error')->text());
        self::assertSame(count($this->seeded), $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM attempt'));
    }

    /**
     * @return iterable<string, array{string, string, string}> the page, its form and the POST path
     */
    public static function startForms(): iterable
    {
        yield 'drill' => ['/weak', 'form.drill-form', '/drill'];
        yield 'review' => ['/review', 'form.review-form', '/review'];
    }

    #[DataProvider('startForms')]
    public function testStartFromAPageOfTheCertificationBeforeASwitchIsRefusedAndKeepsTheOpenAttempt(string $page, string $form, string $path): void
    {
        $this->logInFor(Certification::ClaudeDeveloper);
        $open = $this->storeAttempt($this->entityManager, [[$this->seeded[Certification::ClaudeDeveloper->value]['questions'][0], null]], AttemptMode::Training, AttemptStatus::Active);
        $fields = $this->hiddenFields($this->client->request('GET', $page), $form);
        self::assertSame(Certification::ClaudeDeveloper->value, $fields[Certification::FIELD]);
        $this->select(Certification::ClaudeArchitect);

        $this->client->request('POST', $path, $fields);

        self::assertResponseRedirects($page);
        self::assertSame(CertificationField::MESSAGE_STALE, $this->client->followRedirect()->filter('.alert-error')->text());
        self::assertSame(count($this->seeded) + 1, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM attempt'));
        self::assertSame(AttemptStatus::Active->value, $this->attemptRow((int)$open->getId())['status']);
    }

    public function testPostedCertificationNeverChoosesTheCertificationOfTheRun(): void
    {
        $this->logInFor(Certification::ClaudeDeveloper);
        $fields = $this->hiddenFields($this->client->request('GET', '/review'), 'form.review-form');
        unset($fields[Certification::FIELD]);

        $this->client->request('POST', '/review', $fields);

        self::assertResponseRedirects('/quiz/q/1');
        $attemptId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        self::assertSame(Certification::ClaudeDeveloper->value, $this->attemptRow($attemptId)['certification']);
    }

    #[DataProvider('everyCertification')]
    public function testReviewPageCountsAndStartsTheDueQuestionsOfTheSelectedCertification(Certification $certification): void
    {
        $this->logInFor($certification);
        $questionIds = $this->seededIds($certification);
        $dueCount = count($questionIds);

        $crawler = $this->client->request('GET', '/review');
        self::assertSame((string)$dueCount, $crawler->filter('.review-due')->text());
        self::assertSame("Review ({$dueCount} due)", $crawler->filter('form.review-form button')->text());

        $this->client->submit($crawler->filter('form.review-form')->form());

        self::assertResponseRedirects('/quiz/q/1');
        $attemptId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        self::assertSame([AttemptMode::Review->value, $certification->value], [$this->attemptRow($attemptId)['mode'], $this->attemptRow($attemptId)['certification']]);
        self::assertSame($questionIds, $this->pickedQuestionIds($attemptId));
    }

    #[DataProvider('everyCertification')]
    public function testDashboardShowsTheNumbersAndPostsTheCodeOfTheSelectedCertification(Certification $certification): void
    {
        $this->logInFor($certification);
        $questionCount = count(ExamTopic::of($certification));

        $crawler = $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSame("{$questionCount}/{$questionCount}", $crawler->filter('.progress-seen dd')->first()->text());
        self::assertSame((string)$questionCount, $crawler->filter('.progress-due dd')->first()->text());
        self::assertSame("pass line {$certification->passMarkPercent()}% (an estimate)", $crawler->filter('.progress-exam dd.hint')->text());
        self::assertStringContainsString("the real exam passes at {$certification->passScore()} of {$certification->scoreScale()} on a scaled score", $crawler->filter('.weakest-topics > .hint')->text());
        self::assertStringContainsString("{$certification->examLength()} questions against the clock ({$certification->examMinutes()} minutes)", $crawler->filter('.start-cards')->text());
        self::assertSame([$certification->value], $crawler->filter('.next-step form input[name="certification"]')->extract(['value']));
        self::assertCount(0, $crawler->filter('.attempt-certification'));
    }

    public function testDashboardNextStepStartsARunOfTheSelectedCertification(): void
    {
        $this->logInFor(Certification::ClaudeDeveloper);
        $crawler = $this->client->request('GET', '/');
        self::assertCount(1, $crawler->filter('.next-step.next-step-review'));

        $this->client->submit($crawler->filter('.next-step form')->form());

        self::assertResponseRedirects('/quiz/q/1');
        $attemptId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        self::assertSame(Certification::ClaudeDeveloper->value, $this->attemptRow($attemptId)['certification']);
        self::assertSame($this->seededIds(Certification::ClaudeDeveloper), $this->pickedQuestionIds($attemptId));
    }

    public function testOpenQuizCardNamesTheCertificationOfTheQuizOnlyWhenAnotherOneIsSelected(): void
    {
        $this->logInFor(Certification::ClaudeDeveloper);
        $this->storeAttempt($this->entityManager, [[$this->seeded[Certification::ClaudeDeveloper->value]['questions'][0], null]], AttemptMode::Training, AttemptStatus::Active);

        $same = $this->client->request('GET', '/');
        $this->select(Certification::ClaudeArchitect);
        $other = $this->client->request('GET', '/');

        self::assertSame('Open quiz', $same->filter('.active-attempt h2')->text());
        self::assertCount(0, $same->filter('.attempt-certification'));
        self::assertSame(Certification::ClaudeDeveloper->code(), $other->filter('.active-attempt .attempt-certification')->text());
        self::assertStringContainsString(Certification::ClaudeDeveloper->code() . ' · Training', $other->filter('.active-attempt p')->first()->text());
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
    }

    /**
     * @return list<int> the ids of the seeded questions of the certification, lowest first
     */
    private function seededIds(Certification $certification): array
    {
        $result = array_map(static fn (Question $question): int => (int)$question->getId(), $this->seeded[$certification->value]['questions']);
        sort($result);

        return $result;
    }
}
