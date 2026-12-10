<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Attempt;
use App\Entity\Question;
use App\Enum\Certification;
use App\Enum\ExamTopic;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\QuizBrowserTrait;
use App\Tests\TwoCertificationsTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Proves the switch in the header across the areas: in one session, every page shows the selected certification
 * before the switch and only the other one after it. The seed has one question per domain of both certifications
 * and one finished run of each.
 */
final class CertificationSwitchTest extends WebTestCase
{
    use CertificationPagesTrait;
    use ClockSensitiveTrait;
    use MigratedDatabaseTrait;
    use QuizBrowserTrait;
    use TwoCertificationsTrait;

    /** Long after the seeded answers of 7 December 2026, so that every answered question is due. */
    private const string NOW = '2027-03-01 12:00:00';

    private const string MENU_FORM = 'header details.certification-menu form.certification-form';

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
     * @return iterable<string, array{Certification, Certification}> the certification before the switch and after it
     */
    public static function switches(): iterable
    {
        $cases = Certification::cases();

        foreach ($cases as $index => $from) {
            $to = $cases[($index + 1) % count($cases)];

            yield "{$from->value} to {$to->value}" => [$from, $to];
        }
    }

    #[DataProvider('switches')]
    public function testEveryPageShowsOnlyTheOtherCertificationAfterTheSwitchInTheHeader(Certification $from, Certification $to): void
    {
        $this->logInFor($from);
        $this->assertEveryPageShowsOnly($from);
        $crawler = $this->client->request('GET', '/');

        $this->client->submit($crawler->filter(self::MENU_FORM . " button[value=\"{$to->value}\"]")->form());

        self::assertResponseRedirects('/');
        $this->assertEveryPageShowsOnly($to);
        self::assertSame($to->value, $this->fetchNullableString($this->connection, 'SELECT certification FROM app_user WHERE username = ?', [self::TEST_USERNAME]));
    }

    public function testMainNavigationLinksToTheRoadmapAndMarksItAsTheCurrentPage(): void
    {
        $this->logIn();

        $crawler = $this->client->request('GET', '/roadmap');

        self::assertResponseIsSuccessful();
        self::assertSame(['Roadmap'], $this->texts($crawler, '.site-nav a[aria-current="page"]'));
        self::assertSame(['/roadmap'], $crawler->filter('.mobile-nav a[aria-current="page"]')->extract(['href']));
    }

    private function assertEveryPageShowsOnly(Certification $certification): void
    {
        $topics = ExamTopic::of($certification);
        $topicValues = array_column($topics, 'value');
        $labels = array_map(static fn (ExamTopic $topic): string => $topic->label(), $topics);
        $questionIds = array_map(static fn (Question $question): string => (string)$question->getId(), $this->seeded[$certification->value]['questions']);
        $attemptId = $this->seeded[$certification->value]['attempt']->getId();
        $count = count($topics);
        $name = "{$certification->label()} ({$certification->code()})";

        $dashboard = $this->page('/');
        self::assertSame($certification->code(), $dashboard->filter('header details.certification-menu summary span')->first()->text());
        self::assertSame([$certification->value], $dashboard->filter(self::MENU_FORM . ' button[aria-current="true"]')->extract(['value']));
        self::assertSame("{$count}/{$count}", $dashboard->filter('.progress-seen dd')->first()->text());
        self::assertStringContainsString("{$certification->examLength()} questions against the clock", $dashboard->filter('.start-cards')->text());

        $wizard = $this->page('/quiz/new');
        self::assertSame($certification->value, $wizard->filter('.setup-certification')->attr('data-certification'));
        self::assertSame($topicValues, $wizard->filter('form.setup-form input[name="topics[]"]')->extract(['value']));

        $stats = $this->page('/stats');
        self::assertSame($labels, $this->texts($stats, '.stats-topics .topic-row th'));
        self::assertSame(["▾{$certification->pack()->bank()->label()}"], $this->texts($stats, '.bank-name'));

        $weak = $this->page('/weak');
        self::assertSame(['', ...$topicValues], $weak->filter('form.question-filter select[name="topic"] option')->extract(['value']));

        $review = $this->page('/review');
        self::assertSame((string)$count, $review->filter('.review-due')->text());

        $attempts = $this->page('/attempts');
        self::assertSame($name, $attempts->filter('.attempts-certification')->text());
        self::assertSame(["/attempts/{$attemptId}"], $attempts->filter('.attempt-row a.row-link')->extract(['href']));

        $questions = $this->page('/questions');
        self::assertStringContainsString($name, $questions->filter('.certification-note')->text());
        self::assertEqualsCanonicalizing($questionIds, array_map(trim(...), $this->texts($questions, 'table.questions tbody tr td:first-child')));

        $roadmap = $this->page('/roadmap');
        self::assertStringContainsString($certification->examName(), $roadmap->filter('.roadmap-exam')->text());
        self::assertSame("0 of {$count} domains ready", $roadmap->filter('.roadmap-progress-domains')->text());
        $posted = $roadmap->filter('main input[name="certification"]')->each(static fn (Crawler $input): string => (string)$input->attr('value'));
        self::assertSame([$certification->value], array_values(array_unique($posted)));
    }

    private function page(string $path): Crawler
    {
        $result = $this->client->request('GET', $path);
        self::assertResponseIsSuccessful($path);

        return $result;
    }
}
