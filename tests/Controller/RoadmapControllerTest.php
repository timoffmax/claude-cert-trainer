<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\RoadmapController;
use App\Doctrine\DbValue;
use App\Enum\Certification;
use App\Enum\ExamTopic;
use App\Enum\ReadinessState;
use App\Roadmap\Roadmap;
use App\Roadmap\RoadmapLoader;
use App\Roadmap\RoadmapRules;
use App\Roadmap\RoadmapStage;
use App\Roadmap\RoadmapTicker;
use App\Stats\ReadinessRules;
use App\Support\CertificationField;
use App\Tests\Doctrine\QueryLog;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\QuizBrowserTrait;
use App\Tests\TwoCertificationsTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;

/**
 * The roadmap page and its marks. The tests read the stage and item keys from the committed roadmap files, so they
 * pin no key, title or link of the content.
 */
final class RoadmapControllerTest extends WebTestCase
{
    use CertificationPagesTrait;
    use ClockSensitiveTrait;
    use MigratedDatabaseTrait;
    use QuizBrowserTrait;
    use TwoCertificationsTrait;

    private const string NOW = '2026-12-10 12:00:00';

    private const string TOKEN_SELECTOR = 'form.roadmap-tick input[name="_token"]';

    private const string OTHER_USERNAME = 'other';

    private const string WRITE_PATTERN = '/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i';

    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::mockTime(self::NOW);
        $this->client = self::createClient();
        $this->connection = $this->resetDatabase($this->client->getKernel());
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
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

    public function testPageNeedsTheLogin(): void
    {
        $this->client->request('GET', '/roadmap');

        self::assertResponseRedirects('/login');
    }

    #[DataProvider('everyCertification')]
    public function testPageOfANewUserWithAnEmptyDatabaseShowsEveryStageOfTheSelectedCertification(Certification $certification): void
    {
        $this->logInFor($certification);
        $roadmap = $this->roadmapOf($certification);
        $stageIds = array_map(static fn (RoadmapStage $stage): string => "stage-{$stage->key}", $roadmap->stages);
        $itemIds = array_map(static fn (string $key): string => "item-{$key}", $roadmap->itemKeys());
        $topics = ExamTopic::of($certification);
        $domainCount = count($topics);

        $crawler = $this->client->request('GET', '/roadmap');

        self::assertResponseIsSuccessful();
        self::assertSame('Roadmap', $crawler->filter('h1')->text());
        self::assertStringContainsString("{$certification->examName()} ({$certification->code()})", $crawler->filter('.roadmap-exam')->text());
        self::assertSame($stageIds, $crawler->filter('.roadmap-stage')->extract(['id']));
        self::assertSame($itemIds, $crawler->filter('.roadmap-item')->extract(['id']));
        self::assertSame("0 of {$roadmap->requiredCount()} steps done", $crawler->filter('.roadmap-progress-steps')->text());
        self::assertSame("0 of {$domainCount} domains ready", $crawler->filter('.roadmap-progress-domains')->text());
        self::assertSame(array_map(static fn (ExamTopic $topic): string => $topic->label(), $topics), $this->texts($crawler, '.practice-row th'));
        self::assertSame(array_map(static fn (ExamTopic $topic): string => "{$topic->weight()}%", $topics), $this->texts($crawler, '.practice-row .weight'));
        self::assertSame(array_fill(0, $domainCount, ReadinessState::NotEnoughData->label()), $this->texts($crawler, '.practice-row .readiness'));
        self::assertSame(array_fill(0, $domainCount, '0/0'), $this->texts($crawler, '.practice-row .coverage'));
        self::assertCount(0, $crawler->filter('.start-warning'));
    }

    #[DataProvider('everyCertification')]
    public function testEveryStageShowsItsDoneCountAndItsStatedMinutes(Certification $certification): void
    {
        $this->logInFor($certification);
        $roadmap = $this->roadmapOf($certification);
        $expected = [];

        foreach ($roadmap->stages as $stage) {
            $itemCount = count($stage->items);
            $expected[] = $stage->isPractice() ? [] : ["0 of {$itemCount} done"];
        }

        $crawler = $this->client->request('GET', '/roadmap');

        self::assertSame($expected, $crawler->filter('.roadmap-stage')->each(fn (Crawler $stage): array => $this->texts($stage, '.stage-done')));
        self::assertSame($this->expectedDurations($roadmap), $this->texts($crawler, '.stage-minutes'));
        self::assertCount(count(array_filter($roadmap->stages, static fn (RoadmapStage $stage): bool => $stage->isOptional)), $crawler->filter('.stage-optional'));
    }

    public function testPageSaysOnceThatTheMaterialIsAnthropicsAndThatTheAppIsUnofficial(): void
    {
        $this->logIn();

        $crawler = $this->client->request('GET', '/roadmap');

        self::assertCount(1, $crawler->filter('.roadmap-notice'));
        $notice = $crawler->filter('.roadmap-notice')->text();
        self::assertStringContainsString("Anthropic's own material on Anthropic's sites", $notice);
        self::assertStringContainsString('This app is unofficial', $notice);
        self::assertStringContainsString('Items marked "Partner" and the exam itself need an account of a Claude Partner Network organisation.', $notice);
        self::assertGreaterThan(0, $crawler->filter('.roadmap-access.is-partner')->count());
        self::assertGreaterThan(0, $crawler->filter('.roadmap-access.is-public')->count());
    }

    #[DataProvider('everyCertification')]
    public function testEveryItemLinkIsAnAllowedHttpsLinkThatOpensWithoutOpenerAndReferrer(Certification $certification): void
    {
        $this->logInFor($certification);
        $roadmap = $this->roadmapOf($certification);
        $urls = [];

        foreach ($roadmap->stages as $stage) {
            $urls = [...$urls, ...array_column($stage->items, 'url')];
        }

        $crawler = $this->client->request('GET', '/roadmap');
        $links = $crawler->filter('a.roadmap-link');

        self::assertSame($urls, $links->extract(['href']));
        self::assertSame([['_blank', 'noopener noreferrer']], array_values(array_unique($links->extract(['target', 'rel']), SORT_REGULAR)));
        self::assertSame($urls, $crawler->filter('.site-main a[href^="http"]')->extract(['href']));

        foreach ($urls as $url) {
            self::assertContains(parse_url($url, PHP_URL_HOST), RoadmapRules::LINK_HOSTS);
        }
    }

    public function testPageWritesNothing(): void
    {
        $this->logIn();
        $this->seedTwoCertifications($this->entityManager);
        $this->storeTick(self::TEST_USERNAME, Certification::ClaudeArchitect, $this->firstItemKey(Certification::ClaudeArchitect));
        $before = $this->snapshot();
        $queryLog = self::getContainer()->get(QueryLog::class);
        $queryLog->start();

        $this->client->request('GET', '/roadmap');

        $statements = $queryLog->stop();
        self::assertResponseIsSuccessful();
        self::assertNotSame([], $statements);
        self::assertSame([], preg_grep(self::WRITE_PATTERN, $statements));
        self::assertSame($before, $this->snapshot());
        self::assertCount(1, $before['roadmap_tick']);
    }

    public function testTickMarksTheItemAsDoneAndReturnsToItsStage(): void
    {
        $this->logIn();
        $roadmap = $this->roadmapOf(Certification::ClaudeArchitect);
        $stage = $roadmap->requiredStages()[0];
        $itemKey = $stage->items[0]->key;
        $itemCount = count($stage->items);

        $this->tick($itemKey);

        self::assertResponseStatusCodeSame(Response::HTTP_SEE_OTHER);
        self::assertResponseRedirects("/roadmap#stage-{$stage->key}");
        self::assertSame([['ccar-f', $itemKey, self::NOW]], $this->tickRows(self::TEST_USERNAME));
        $crawler = $this->client->request('GET', '/roadmap');
        self::assertSame("1 of {$roadmap->requiredCount()} steps done", $crawler->filter('.roadmap-progress-steps')->text());
        self::assertSame("1 of {$itemCount} done", $crawler->filter("#stage-{$stage->key} .stage-done")->text());
        self::assertSame(["item-{$itemKey}"], $crawler->filter('.roadmap-item.is-done')->extract(['id']));
        $form = $crawler->filter("#item-{$itemKey} form.roadmap-tick");
        self::assertStringStartsWith('Done - undo', $form->filter('button')->text());
        self::assertSame(['true', RoadmapController::VALUE_NOT_DONE], [$form->filter('button')->attr('aria-pressed'), $form->filter('input[name="done"]')->attr('value')]);
    }

    public function testUntickDeletesTheMark(): void
    {
        $this->logIn();
        $itemKey = $this->firstItemKey(Certification::ClaudeArchitect);
        $this->tick($itemKey);
        $crawler = $this->client->request('GET', '/roadmap');

        $this->client->submit($crawler->filter("#item-{$itemKey} form.roadmap-tick")->form());

        self::assertResponseStatusCodeSame(Response::HTTP_SEE_OTHER);
        self::assertSame([], $this->tickRows(self::TEST_USERNAME));
        $crawler = $this->client->followRedirect();
        self::assertCount(0, $crawler->filter('.roadmap-item.is-done'));
        self::assertStringStartsWith('Mark as done', $crawler->filter("#item-{$itemKey} form.roadmap-tick button")->text());
    }

    public function testDoubleTickKeepsOneRow(): void
    {
        $this->logIn();
        $itemKey = $this->firstItemKey(Certification::ClaudeArchitect);
        $this->tick($itemKey);
        self::mockTime('2026-12-11 08:00:00');
        $token = $this->tokenFromPage('/roadmap', self::TOKEN_SELECTOR);

        $this->client->request('POST', '/roadmap/tick', ['_token' => $token, 'item' => $itemKey, 'done' => RoadmapController::VALUE_DONE, 'certification' => 'ccar-f']);

        self::assertResponseStatusCodeSame(Response::HTTP_SEE_OTHER);
        self::assertSame([['ccar-f', $itemKey, self::NOW]], $this->tickRows(self::TEST_USERNAME));
    }

    public function testItemOfAnOptionalStageDoesNotCountInTheOverallProgress(): void
    {
        $this->logIn();
        $roadmap = $this->roadmapOf(Certification::ClaudeArchitect);
        $optionalStages = array_values(array_filter($roadmap->stages, static fn (RoadmapStage $stage): bool => $stage->isOptional));
        self::assertNotSame([], $optionalStages);
        $stage = $optionalStages[0];
        $itemCount = count($stage->items);

        $this->tick($stage->items[0]->key);
        $crawler = $this->client->request('GET', '/roadmap');

        self::assertSame("0 of {$roadmap->requiredCount()} steps done", $crawler->filter('.roadmap-progress-steps')->text());
        self::assertSame("1 of {$itemCount} done", $crawler->filter("#stage-{$stage->key} .stage-done")->text());
    }

    /**
     * @param array<string, string> $fields
     */
    #[DataProvider('refusedTicks')]
    public function testRefusedTickWritesNothingAndSaysWhy(array $fields, string $message): void
    {
        $this->logIn();
        $token = $this->tokenFromPage('/roadmap', self::TOKEN_SELECTOR);
        $posted = ['_token' => $token, 'item' => $this->firstItemKey(Certification::ClaudeArchitect), 'done' => RoadmapController::VALUE_DONE, 'certification' => 'ccar-f'];

        $this->client->request('POST', '/roadmap/tick', array_merge($posted, $fields));

        self::assertResponseStatusCodeSame(Response::HTTP_SEE_OTHER);
        self::assertResponseRedirects('/roadmap');
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM roadmap_tick'));
        $crawler = $this->client->followRedirect();
        self::assertSame($message, $crawler->filter('.alert-error')->text());
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function refusedTicks(): iterable
    {
        yield 'an unknown item' => [['item' => 'no-such-item'], RoadmapController::MESSAGE_UNKNOWN_ITEM];
        yield 'no item' => [['item' => ''], RoadmapController::MESSAGE_UNKNOWN_ITEM];
        yield 'a stage key' => [['item' => 'practice'], RoadmapController::MESSAGE_UNKNOWN_ITEM];
        yield 'another done value' => [['done' => 'yes'], RoadmapController::MESSAGE_UNKNOWN_ITEM];
        yield 'no done value' => [['done' => ''], RoadmapController::MESSAGE_UNKNOWN_ITEM];
        yield 'a stale certification' => [['certification' => 'ccdv-f'], CertificationField::MESSAGE_STALE];
    }

    public function testItemOfTheOtherCertificationIsNotAnItemOfTheSelectedOne(): void
    {
        $this->logIn();
        $architectKeys = $this->roadmapOf(Certification::ClaudeArchitect)->itemKeys();
        $developerKeys = $this->roadmapOf(Certification::ClaudeDeveloper)->itemKeys();
        $foreignKeys = array_values(array_diff($developerKeys, $architectKeys));
        self::assertNotSame([], $foreignKeys);
        $token = $this->tokenFromPage('/roadmap', self::TOKEN_SELECTOR);

        $this->client->request('POST', '/roadmap/tick', ['_token' => $token, 'item' => $foreignKeys[0], 'done' => RoadmapController::VALUE_DONE]);

        self::assertResponseRedirects('/roadmap');
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM roadmap_tick'));
    }

    public function testTickWithoutItsTokenIsRefusedAndWritesNothing(): void
    {
        $this->logIn();
        $fields = ['item' => $this->firstItemKey(Certification::ClaudeArchitect), 'done' => RoadmapController::VALUE_DONE];

        $this->client->request('POST', '/roadmap/tick', $fields);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', '/roadmap/tick', $fields + ['_token' => 'nonsense']);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM roadmap_tick'));
    }

    public function testTickIsNoGetAndNeedsTheLogin(): void
    {
        $itemKey = $this->firstItemKey(Certification::ClaudeArchitect);

        $this->client->request('POST', '/roadmap/tick', ['item' => $itemKey, 'done' => RoadmapController::VALUE_DONE]);
        self::assertResponseRedirects('/login');

        $this->logIn();
        $this->client->request('GET', "/roadmap/tick?item={$itemKey}&done=1");
        self::assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED);

        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM roadmap_tick'));
    }

    public function testMarksOfAnotherUserAndOfTheOtherCertificationDoNotShow(): void
    {
        $sharedKeys = array_values(array_intersect($this->roadmapOf(Certification::ClaudeArchitect)->itemKeys(), $this->roadmapOf(Certification::ClaudeDeveloper)->itemKeys()));
        self::assertNotSame([], $sharedKeys);
        $itemKey = $sharedKeys[0];
        $this->storeTick(self::OTHER_USERNAME, Certification::ClaudeArchitect, $itemKey);
        $this->storeTick(self::TEST_USERNAME, Certification::ClaudeDeveloper, $itemKey);
        $this->logInFor(Certification::ClaudeArchitect);

        $crawler = $this->client->request('GET', '/roadmap');

        self::assertSame([['ccdv-f', $itemKey, self::NOW]], $this->tickRows(self::TEST_USERNAME));
        self::assertSame([['ccar-f', $itemKey, self::NOW]], $this->tickRows(self::OTHER_USERNAME));
        self::assertCount(0, $crawler->filter('.roadmap-item.is-done'));
        self::assertStringStartsWith('0 of ', $crawler->filter('.roadmap-progress-steps')->text());
    }

    #[DataProvider('certifications')]
    public function testPracticeRowsShowTheReadinessAndCoverageOfTheSelectedCertificationAndLinkToItsDomains(Certification $certification, Certification $other): void
    {
        $this->seedTwoCertifications($this->entityManager, ReadinessRules::MIN_QUESTIONS);
        $this->logInFor($certification);
        $topics = ExamTopic::of($certification);
        $domainCount = count($topics);
        $isReady = (Certification::ClaudeArchitect === $certification);
        $state = $isReady ? ReadinessState::Ready : ReadinessState::AtRisk;
        $readyCount = $isReady ? $domainCount : 0;
        $perDomain = ReadinessRules::MIN_QUESTIONS;

        $crawler = $this->client->request('GET', '/roadmap');

        self::assertSame(array_fill(0, $domainCount, $state->label()), $this->texts($crawler, '.practice-row .readiness'));
        self::assertSame(array_fill(0, $domainCount, "{$perDomain}/{$perDomain} (100%)"), $this->texts($crawler, '.practice-row .coverage'));
        self::assertSame("{$readyCount} of {$domainCount} domains ready", $crawler->filter('.roadmap-progress-domains')->text());
        self::assertSame("{$readyCount} of {$domainCount} domains ready", $crawler->filter('#stage-practice .stage-progress')->text());
        self::assertSame(array_map(static fn (ExamTopic $topic): string => "/quiz/new?topic={$topic->value}", $topics), $crawler->filter('.practice-row a.topic-setup')->extract(['href']));
        self::assertSame(array_column($topics, 'value'), $crawler->filter('.practice-row form.topic-practise input[name="topic"]')->extract(['value']));
        self::assertSame(array_fill(0, $domainCount, $certification->value), $crawler->filter('.practice-row form.topic-practise input[name="certification"]')->extract(['value']));
        self::assertCount(0, $crawler->filter('.practice-' . ExamTopic::of($other)[0]->value));
    }

    public function testPractiseFormOfARowStartsATrainingRunOnItsDomain(): void
    {
        $this->seedTwoCertifications($this->entityManager, 2);
        $this->logInFor(Certification::ClaudeDeveloper);
        $topic = ExamTopic::of(Certification::ClaudeDeveloper)[0];
        $crawler = $this->client->request('GET', '/roadmap');

        $this->client->submit($crawler->filter(".practice-{$topic->value} form.topic-practise")->form());

        self::assertResponseRedirects('/quiz/q/1');
        $attemptId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');
        self::assertSame('ccdv-f', $this->attemptRow($attemptId)['certification']);
        self::assertSame([$topic->value], array_keys($this->domainCounts($attemptId)));
        $page = $this->client->request('GET', '/roadmap');
        self::assertCount(1, $page->filter('#stage-practice .start-warning'));
    }

    public function testSwitchInTheHeaderReturnsToTheRoadmapOfTheOtherCertification(): void
    {
        $this->logIn();
        $itemKey = $this->firstItemKey(Certification::ClaudeArchitect);
        $this->tick($itemKey);
        $crawler = $this->client->request('GET', '/roadmap');
        $button = $crawler->filter('.certification-menu form.certification-form button[value="ccdv-f"]');

        $this->client->submit($button->form());

        self::assertResponseRedirects('/roadmap');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString(Certification::ClaudeDeveloper->examName(), $crawler->filter('.roadmap-exam')->text());
        self::assertCount(0, $crawler->filter('.roadmap-item.is-done'));
        self::assertSame(array_fill(0, count($crawler->filter('form.roadmap-tick')), 'ccdv-f'), $crawler->filter('form.roadmap-tick input[name="certification"]')->extract(['value']));
    }

    private function roadmapOf(Certification $certification): Roadmap
    {
        return self::getContainer()->get(RoadmapLoader::class)->load($certification);
    }

    private function firstItemKey(Certification $certification): string
    {
        return $this->roadmapOf($certification)->itemKeys()[0];
    }

    /**
     * Posts the tick form of the item from the page, as the button does.
     */
    private function tick(string $itemKey): void
    {
        $crawler = $this->client->request('GET', '/roadmap');
        $this->client->submit($crawler->filter("#item-{$itemKey} form.roadmap-tick")->form());
    }

    /**
     * Stores a mark without a request, as an earlier visit of that user did.
     */
    private function storeTick(string $username, Certification $certification, string $itemKey): void
    {
        $user = $this->testUser($this->entityManager, $username);
        self::getContainer()->get(RoadmapTicker::class)->tick($user, $certification, $itemKey, isDone: true);
    }

    /**
     * @return list<array{string, string, string}> certification, item key and time of each mark of the user
     */
    private function tickRows(string $username): array
    {
        $rows = $this->connection->fetchAllNumeric('SELECT t.certification, t.item_key, t.done_at FROM roadmap_tick t JOIN app_user u ON u.id = t.user_id WHERE u.username = ? ORDER BY t.id', [$username]);

        return array_map(static fn (array $row): array => [DbValue::toString($row[0]), DbValue::toString($row[1]), DbValue::toString($row[2])], $rows);
    }

    /**
     * Returns the total of each stage that states a duration, as the page writes it.
     *
     * @return list<string>
     */
    private function expectedDurations(Roadmap $roadmap): array
    {
        $result = [];

        foreach ($roadmap->stages as $stage) {
            $minutes = $stage->totalMinutes();
            $hours = intdiv($minutes, 60);
            $rest = $minutes % 60;
            $parts = array_filter([(0 < $hours) ? "{$hours} h" : '', (0 < $rest) ? "{$rest} min" : '']);

            if (0 < $minutes) {
                $result[] = implode(' ', $parts) . ' in total';
            }
        }

        return $result;
    }
}
