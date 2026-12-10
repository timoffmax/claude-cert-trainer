<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Enum\Certification;
use App\Enum\ExamTopic;
use App\Quiz\QuestionPicker;
use App\Quiz\QuizSetup;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\QuizBrowserTrait;
use App\Tests\TwoCertificationsTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;

/**
 * Proves that the wizard, the runs and the attempt pages follow one certification: a new run takes the signed-in
 * user's, a page of a stored attempt takes the attempt's, and no request field picks it.
 */
final class QuizCertificationTest extends WebTestCase
{
    use CertificationPagesTrait;
    use ClockSensitiveTrait;
    use MigratedDatabaseTrait;
    use QuizBrowserTrait;
    use TwoCertificationsTrait;

    private const string STARTED_AT = '2026-12-07 10:00:00';

    private const string DEADLINE = '2026-12-07 12:00:00';

    /** More questions per domain than the largest quota of a timed exam of either certification. */
    private const int PER_DOMAIN = 15;

    /** The finished attempts the seed stores: one per certification. */
    private const int SEEDED_ATTEMPT_COUNT = 2;

    private const string STALE_ERROR = 'The certification changed. Check the page and start again.';

    private MockClock $clock;

    /** @var array<string, int> the id of the seeded finished attempt, by certification value */
    private array $seededAttemptIds = [];

    protected function setUp(): void
    {
        $clock = self::mockTime(self::STARTED_AT);
        self::assertInstanceOf(MockClock::class, $clock);
        $this->clock = $clock;
        $this->client = self::createClient();
        $this->connection = $this->resetDatabase($this->client->getKernel());
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $seeded = $this->seedTwoCertifications($entityManager, self::PER_DOMAIN);

        foreach ($seeded as $code => $row) {
            $this->seededAttemptIds[$code] = (int)$row['attempt']->getId();
        }

        $this->logIn();
    }

    /**
     * @return iterable<string, array{Certification, Certification}>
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
    public function testTheSetupPageShowsTheSelectedCertificationWithItsDomainsLengthsAndTimedExam(Certification $certification): void
    {
        $this->select($certification);
        $examLength = (string)$certification->examLength();

        $crawler = $this->client->request('GET', '/quiz/new');

        self::assertResponseIsSuccessful();
        self::assertSame("Certification: {$certification->label()} ({$certification->code()})", $crawler->filter('#setup-certification-title')->text());
        self::assertSame(array_column(ExamTopic::of($certification), 'value'), $crawler->filter('form.setup-form input[name="topics[]"]')->extract(['value']));
        self::assertSame(array_map('strval', QuizSetup::lengthPresets($certification)), $crawler->filter('form.setup-form input[name="length"]')->extract(['value']));
        self::assertSame($examLength, $crawler->filter('form.setup-form [data-wizard-length]')->attr('data-long-default-length'));
        self::assertStringStartsWith("The default: {$examLength} for an exam", $crawler->filter('#length-hint')->text());
        self::assertStringStartsWith("{$examLength} questions in {$certification->examMinutes()} minutes,", $crawler->filter('.timed-offer .hint')->text());
        self::assertSame("Start the timed exam ({$examLength} questions, {$certification->examMinutes()} min)", $crawler->filter('form.timed-start button')->text());
        self::assertSame([$certification->value, $certification->value], $crawler->filter('form.setup-form input[name="certification"], form.timed-start input[name="certification"]')->extract(['value']));
    }

    public function testTheSetupPageOffersTheSwitchInItsOwnFormThatComesBackToThePage(): void
    {
        $crawler = $this->client->request('GET', '/quiz/new');
        $switch = $crawler->filter('.setup-certification form.certification-form');

        self::assertCount(1, $switch);
        self::assertSame('app_quiz_new', $switch->filter('input[name="return_to"]')->attr('value'));
        self::assertSame(['ccar-f', 'ccdv-f'], $switch->filter('button[name="certification"]')->extract(['value']));
        self::assertCount(0, $crawler->filter('form form'));
        self::assertCount(0, $crawler->filter('form.setup-form form.certification-form, form.setup-form .setup-certification'));
        self::assertCount(0, $crawler->filter('.certification-error'));
    }

    #[DataProvider('certifications')]
    public function testEveryRunAsksOnlyQuestionsOfTheSelectedCertification(Certification $certification, Certification $other): void
    {
        $this->select($certification);
        $ownTopics = array_column(ExamTopic::of($certification), 'value');
        $otherTopic = ExamTopic::of($other)[0]->value;

        $setups = [
            ['mode' => 'training', 'length' => '40'],
            ['mode' => 'exam'],
            ['mode' => 'timed_exam'],
            ['mode' => 'exam', 'certification' => $certification->value, 'topics' => [$ownTopics[0]]],
        ];

        foreach ($setups as $setup) {
            $attemptId = $this->startQuiz($setup);

            $row = $this->attemptRow($attemptId);
            self::assertSame($certification->value, $row['certification']);
            self::assertSame([], array_diff(array_keys($this->domainCounts($attemptId)), $ownTopics));
            self::assertArrayNotHasKey($otherTopic, $this->domainCounts($attemptId));
        }
    }

    public function testTheTimedExamTakesTheLengthTheQuotasAndTheMinutesOfTheDeveloperExam(): void
    {
        $this->select(Certification::ClaudeDeveloper);
        $quotas = new QuestionPicker()->domainQuotas(70, Certification::ClaudeDeveloper);
        ksort($quotas);

        $attemptId = $this->startQuiz(['mode' => 'timed_exam']);

        $row = $this->attemptRow($attemptId);
        self::assertSame(70, $row['length']);
        self::assertSame('ccdv-f', $row['certification']);
        self::assertSame(self::DEADLINE, $row['deadline_at']);
        self::assertSame($quotas, $this->domainCounts($attemptId));
        self::assertSame(12, $quotas[ExamTopic::DevAgentsWorkflows->value]);
        self::assertSame(14, $quotas[ExamTopic::DevApplicationsIntegration->value]);
    }

    public function testAnExamRunOfTheDeveloperExamDefaultsToItsLength(): void
    {
        $this->select(Certification::ClaudeDeveloper);

        $attemptId = $this->startQuiz(['mode' => 'exam']);

        self::assertSame(70, $this->attemptRow($attemptId)['length']);
    }

    public function testAStartFormMadeBeforeASwitchIsRefusedAndStartsNothing(): void
    {
        $page = $this->client->request('GET', '/quiz/new');
        $setupFields = $this->hiddenFields($page, 'form.setup-form');
        $timedFields = $this->hiddenFields($page, 'form.timed-start');
        self::assertSame('ccar-f', $setupFields['certification']);
        $this->select(Certification::ClaudeDeveloper);

        $setupPage = $this->client->request('POST', '/quiz', ['mode' => 'training', 'length' => '5', 'topics' => ['claude_code']] + $setupFields);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([self::STALE_ERROR], $setupPage->filter('.certification-error')->extract(['_text']));
        self::assertCount(0, $setupPage->filter('.setup-error'));
        self::assertSame('1', $setupPage->filter('form.setup-form')->attr('data-wizard-first-step'));
        self::assertSame('ccdv-f', $setupPage->filter('form.setup-form input[name="certification"]')->attr('value'));
        self::assertCount(0, $setupPage->filter('form.setup-form input[name="topics[]"][checked]'));

        $timedPage = $this->client->request('POST', '/quiz', $timedFields);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([self::STALE_ERROR], $timedPage->filter('.timed-offer [data-timed-error]')->extract(['_text']));
        self::assertCount(0, $timedPage->filter('.certification-error'));
        self::assertSame(self::SEEDED_ATTEMPT_COUNT, $this->attemptCount());
    }

    public function testAPostedCertificationNeverPicksTheCertificationOfTheRun(): void
    {
        $token = $this->tokenFromPage('/quiz/new', 'form.setup-form input[name="_token"]');

        $this->client->request('POST', '/quiz', ['_token' => $token, 'mode' => 'timed_exam', 'certification' => 'ccdv-f']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(self::SEEDED_ATTEMPT_COUNT, $this->attemptCount());

        $attemptId = $this->startQuiz(['mode' => 'timed_exam']);

        self::assertSame('ccar-f', $this->attemptRow($attemptId)['certification']);
        self::assertSame(60, $this->attemptRow($attemptId)['length']);
    }

    public function testADomainOfAnotherCertificationInAStartFormIsRefusedAsUnknown(): void
    {
        $token = $this->tokenFromPage('/quiz/new', 'form.setup-form input[name="_token"]');

        $page = $this->client->request('POST', '/quiz', ['_token' => $token, 'mode' => 'training', 'topics' => ['dev_claude_code']]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['A ticked domain does not exist.'], $page->filter('#setup-step-2 .setup-error')->extract(['_text']));
        self::assertSame(self::SEEDED_ATTEMPT_COUNT, $this->attemptCount());
    }

    public function testATopicLinkOfAnotherCertificationGoesToTheStatsAndOneOfTheSelectedIsTicked(): void
    {
        $own = $this->client->request('GET', '/quiz/new?topic=claude_code');

        self::assertResponseIsSuccessful();
        self::assertSame(['claude_code'], $own->filter('form.setup-form input[name="topics[]"][checked]')->extract(['value']));

        $this->client->request('GET', '/quiz/new?topic=dev_claude_code');

        self::assertResponseRedirects('/stats');
        self::assertSame(['Pick an exam domain from the list.'], $this->flashes('error'));

        $this->client->request('GET', '/quiz/new?topic=nope');

        self::assertResponseIsSuccessful();
        self::assertSame(self::SEEDED_ATTEMPT_COUNT, $this->attemptCount());
    }

    public function testATopicPracticeOfAnotherCertificationOrFromAStalePageStartsNothing(): void
    {
        $page = $this->client->request('GET', "/attempts/{$this->seededAttemptIds['ccdv-f']}");
        self::assertCount(0, $page->filter('form.topic-practise'));
        $token = $this->practiseToken();

        $this->client->request('POST', '/quiz/practise', ['_token' => $token, 'topic' => 'dev_claude_code']);

        self::assertResponseRedirects('/stats');
        self::assertSame(['Pick an exam domain from the list.'], $this->flashes('error'));

        $this->client->request('POST', '/quiz/practise', ['_token' => $token, 'topic' => 'claude_code', 'certification' => 'ccdv-f']);

        self::assertResponseRedirects('/stats');
        self::assertSame([self::STALE_ERROR], $this->flashes('error'));
        self::assertSame(self::SEEDED_ATTEMPT_COUNT, $this->attemptCount());

        $this->client->request('POST', '/quiz/practise', ['_token' => $token, 'topic' => 'claude_code', 'certification' => 'ccar-f']);

        self::assertResponseRedirects('/quiz/q/1');
        $row = $this->attemptRow($this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt'));
        self::assertSame(['ccar-f', '["claude_code"]'], [$row['certification'], $row['topics']]);
    }

    #[DataProvider('certifications')]
    public function testTheAttemptListShowsOnlyTheAttemptsOfTheSelectedCertification(Certification $certification, Certification $other): void
    {
        $this->select($certification);

        $crawler = $this->client->request('GET', '/attempts');

        self::assertResponseIsSuccessful();
        self::assertSame("{$certification->label()} ({$certification->code()})", $crawler->filter('.attempts-certification')->text());
        self::assertSame(["/attempts/{$this->seededAttemptIds[$certification->value]}"], $crawler->filter('tr.attempt-row a.row-link')->extract(['href']));
        self::assertStringNotContainsString("/attempts/{$this->seededAttemptIds[$other->value]}", (string)$this->client->getResponse()->getContent());
    }

    public function testAnAttemptListWithoutAnAttemptOfTheSelectedCertificationSaysSo(): void
    {
        $this->connection->executeStatement('DELETE FROM attempt_item WHERE attempt_id = ?', [$this->seededAttemptIds['ccar-f']]);
        $this->connection->executeStatement('DELETE FROM attempt WHERE id = ?', [$this->seededAttemptIds['ccar-f']]);

        $crawler = $this->client->request('GET', '/attempts');

        self::assertSame('No attempts of this certification yet. Start a quiz.', $crawler->filter('.placeholder')->text());
        self::assertCount(0, $crawler->filter('tr.attempt-row'));
    }

    public function testAnAttemptPageOfAnotherCertificationKeepsItsOwnPassLineAndOffersNoNewRun(): void
    {
        $attemptId = $this->seededAttemptIds['ccdv-f'];

        $foreign = $this->client->request('GET', "/attempts/{$attemptId}");

        self::assertResponseIsSuccessful();
        self::assertSame('Developer - Foundations (CCDV-F)', $foreign->filter('.attempt-certification')->text());
        self::assertStringContainsString("Pass line 72% (an estimate of the real exam's 720 of 1000): below the line.", $foreign->filter('.pass-line')->text());
        self::assertSame('This attempt belongs to Developer - Foundations (CCDV-F). Switch to it to retry its mistakes or to practise its domains.', $foreign->filter('.other-certification')->text());
        self::assertCount(0, $foreign->filter('form.retry-form, form.topic-practise'));
        self::assertCount(self::PER_DOMAIN * count(ExamTopic::of(Certification::ClaudeDeveloper)), $foreign->filter('.jump-grid .jump-cell'));

        $this->select(Certification::ClaudeDeveloper);
        $own = $this->client->request('GET', "/attempts/{$attemptId}");

        self::assertCount(0, $own->filter('.other-certification'));
        self::assertCount(1, $own->filter('form.retry-form'));
        self::assertSame(['ccdv-f'], $own->filter('form.topic-practise input[name="certification"]')->extract(['value']));
    }

    public function testARetryOfAnAttemptOfAnotherCertificationIsRefusedAndStartsNothing(): void
    {
        $attemptId = $this->seededAttemptIds['ccdv-f'];
        $this->select(Certification::ClaudeDeveloper);
        $token = $this->tokenFromPage("/attempts/{$attemptId}", 'form.retry-form input[name="_token"]');
        $this->select(Certification::ClaudeArchitect);

        $this->client->request('POST', "/attempts/{$attemptId}/retry", ['_token' => $token]);

        self::assertResponseRedirects("/attempts/{$attemptId}");
        $page = $this->client->followRedirect();
        self::assertSame('Switch to Developer - Foundations to repeat this attempt.', $page->filter('.alert-error')->text());
        self::assertSame(self::SEEDED_ATTEMPT_COUNT, $this->attemptCount());

        $this->select(Certification::ClaudeDeveloper);
        $this->client->request('POST', "/attempts/{$attemptId}/retry", ['_token' => $token]);

        self::assertResponseRedirects('/quiz/q/1');
        $row = $this->attemptRow($this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt'));
        self::assertSame(['drill', 'ccdv-f'], [$row['mode'], $row['certification']]);
    }

    public function testAnOpenTimedExamKeepsItsCertificationItsTimeLimitAndItsPassLineAfterASwitch(): void
    {
        $this->select(Certification::ClaudeDeveloper);
        $attemptId = $this->startQuiz(['mode' => 'timed_exam']);
        $this->answer(1, $this->correctKeys(1), ['go' => 'next']);
        $this->select(Certification::ClaudeArchitect);

        $question = $this->client->request('GET', '/quiz/q/70');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $question->filter('form.question-form'));
        $this->answer(2, $this->correctKeys(2), ['go' => 'next']);
        self::assertResponseRedirects('/quiz/q/3');
        $open = $this->attemptRow($attemptId);
        self::assertSame(['active', 'ccdv-f', self::DEADLINE, 70], [$open['status'], $open['certification'], $open['deadline_at'], $open['length']]);

        $this->clock->modify(self::DEADLINE);
        $expired = $this->client->request('GET', '/quiz/q/1');
        $this->client->request('POST', '/quiz/expired', $this->hiddenFields($expired, 'form[action="/quiz/expired"]'));

        self::assertResponseRedirects("/attempts/{$attemptId}");
        $review = $this->client->followRedirect();
        self::assertSame('Developer - Foundations (CCDV-F)', $review->filter('.attempt-certification')->text());
        self::assertSame('120 min 0 s of 120 min', $review->filter('.attempt-time')->text());
        self::assertSame('2/70 (2%)', $review->filter('.attempt-summary .attempt-score')->text());
        self::assertStringContainsString("Pass line 72% (an estimate of the real exam's 720 of 1000): below the line.", $review->filter('.pass-line')->text());
        $closed = $this->attemptRow($attemptId);
        self::assertSame(['expired', 'ccdv-f', 70], [$closed['status'], $closed['certification'], $closed['scored_count']]);
        $list = $this->client->request('GET', '/attempts');
        self::assertCount(0, $list->filter(sprintf('a[href="/attempts/%d"]', $attemptId)));
    }

    public function testANewRunAfterASwitchClosesTheOpenRunOfTheOtherCertification(): void
    {
        $firstId = $this->startQuiz(['mode' => 'exam', 'length' => '5']);
        $this->select(Certification::ClaudeDeveloper);

        $secondId = $this->startQuiz(['mode' => 'exam', 'length' => '5']);

        self::assertSame(['abandoned', 'ccar-f'], [$this->attemptRow($firstId)['status'], $this->attemptRow($firstId)['certification']]);
        self::assertSame(['active', 'ccdv-f'], [$this->attemptRow($secondId)['status'], $this->attemptRow($secondId)['certification']]);
        self::assertSame(1, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM attempt WHERE status = ?', ['active']));
    }

    private function attemptCount(): int
    {
        return $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM attempt');
    }

    /**
     * Returns a token of the practise form, read from the review page of the seeded developer attempt of a developer.
     */
    private function practiseToken(): string
    {
        $this->select(Certification::ClaudeDeveloper);
        $result = $this->tokenFromPage("/attempts/{$this->seededAttemptIds['ccdv-f']}", 'form.topic-practise input[name="_token"]');
        $this->select(Certification::ClaudeArchitect);

        return $result;
    }

    /**
     * Reads and empties the flash messages of the type in the browser's session.
     *
     * @return list<string>
     */
    private function flashes(string $type): array
    {
        $crawler = $this->client->request('GET', '/attempts');

        return $crawler->filter(".alert-{$type}")->each(static fn (Crawler $alert): string => $alert->text());
    }
}
