<?php

declare(strict_types=1);

namespace App\Tests\Roadmap;

use App\Enum\Certification;
use App\Enum\RoadmapAccess;
use App\Enum\StageKind;
use App\Roadmap\InvalidRoadmapException;
use App\Roadmap\Roadmap;
use App\Roadmap\RoadmapLoader;
use App\Roadmap\RoadmapProgress;
use App\Roadmap\RoadmapRules;
use App\Roadmap\RoadmapStage;
use App\Tests\TempDirectoryTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class RoadmapLoaderTest extends TestCase
{
    use TempDirectoryTrait;

    private const Certification CERTIFICATION = Certification::ClaudeArchitect;

    private const string COURSE_URL = 'https://academy.claude.com/courses/first';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = $this->createTempDirectory('roadmap');
    }

    protected function tearDown(): void
    {
        $this->removeTempDirectory($this->directory);
    }

    public function testLoadReturnsTheStagesAndItemsInFileOrder(): void
    {
        $roadmap = $this->load(self::document());

        self::assertSame(self::CERTIFICATION, $roadmap->certification);
        self::assertSame(['core', 'practice', 'deeper'], array_column($roadmap->stages, 'key'));
        self::assertSame(['Core courses', 'Practise in this app', 'Go deeper'], array_column($roadmap->stages, 'title'));
        self::assertSame([StageKind::Items, StageKind::Practice, StageKind::Items], array_column($roadmap->stages, 'kind'));
        self::assertSame([false, false, true], array_column($roadmap->stages, 'isOptional'));
        self::assertSame(['core-first', 'core-second', 'deeper-third'], $roadmap->itemKeys());
        $first = $roadmap->stages[0]->items[0];
        self::assertSame(['core-first', 'First course', self::COURSE_URL, RoadmapAccess::Public, 90, 'What the course teaches.'], [$first->key, $first->title, $first->url, $first->access, $first->minutes, $first->summary]);
        $second = $roadmap->stages[0]->items[1];
        self::assertSame([RoadmapAccess::Partner, null, null], [$second->access, $second->minutes, $second->summary]);
    }

    public function testStageSumsTheStatedMinutesAndCountsTheItemsWithoutOne(): void
    {
        $roadmap = $this->load(self::document());

        self::assertSame([90, 0, 30], array_map(static fn (RoadmapStage $stage): int => $stage->totalMinutes(), $roadmap->stages));
        self::assertSame([1, 0, 0], array_map(static fn (RoadmapStage $stage): int => $stage->untimedCount(), $roadmap->stages));
        self::assertSame([false, true, false], array_map(static fn (RoadmapStage $stage): bool => $stage->isPractice(), $roadmap->stages));
    }

    public function testRoadmapFindsTheStageOfAnItemAndCountsOnlyTheStagesThatAreNotOptional(): void
    {
        $roadmap = $this->load(self::document());

        self::assertSame('deeper', $roadmap->stageOf('deeper-third')?->key);
        self::assertNull($roadmap->stageOf('core'));
        self::assertSame([true, false], [$roadmap->hasItem('core-second'), $roadmap->hasItem('unknown')]);
        self::assertSame(['core'], array_column($roadmap->requiredStages(), 'key'));
        self::assertSame(2, $roadmap->requiredCount());
    }

    public function testProgressCountsTheDoneItemsPerStageAndIgnoresAKeyTheRoadmapLost(): void
    {
        $roadmap = $this->load(self::document());
        $progress = new RoadmapProgress(['core-second', 'deeper-third', 'renamed-key']);

        self::assertSame([false, true, false], [$progress->isDone('core-first'), $progress->isDone('core-second'), $progress->isDone('practice')]);
        self::assertSame([1, 0, 1], array_map($progress->doneCount(...), $roadmap->stages));
        self::assertSame(1, $progress->requiredDoneCount($roadmap));
    }

    public function testLongestKeyTitleAndSummaryAreAccepted(): void
    {
        $key = str_repeat('k', RoadmapRules::KEY_MAX_LENGTH);
        $title = str_repeat('é', RoadmapRules::TITLE_MAX_LENGTH);
        $summary = str_repeat('é', RoadmapRules::SUMMARY_MAX_LENGTH);
        $longest = ['key' => $key, 'title' => " {$title} ", 'url' => self::COURSE_URL, 'access' => 'public', 'minutes' => RoadmapRules::MAX_MINUTES, 'summary' => $summary];
        $document = self::replaced(self::document(), ['stages', 0, 'items', 0], $longest);

        $item = $this->load($document)->stages[0]->items[0];

        self::assertSame([$key, $title, $summary, RoadmapRules::MAX_MINUTES], [$item->key, $item->title, $item->summary, $item->minutes]);
    }

    public function testMissingFileIsRefusedWithItsName(): void
    {
        $loader = new RoadmapLoader($this->directory);

        $this->expectException(InvalidRoadmapException::class);
        $this->expectExceptionMessageIsOrContains("{$this->directory}/ccar-f.yml is missing.");

        $loader->load(self::CERTIFICATION);
    }

    public function testFileThatIsNoYamlIsRefused(): void
    {
        file_put_contents($this->path(), "stages: [\n");
        $loader = new RoadmapLoader($this->directory);

        $this->expectException(InvalidRoadmapException::class);
        $this->expectExceptionMessageIsOrContains('is no valid YAML');

        $loader->load(self::CERTIFICATION);
    }

    /**
     * @param list<string|int> $path the keys down to the value to replace
     */
    #[DataProvider('brokenDocuments')]
    public function testBrokenRuleIsRefusedWithTheFileAndTheKey(array $path, mixed $value, string $message): void
    {
        $document = self::replaced(self::document(), $path, $value);

        try {
            $this->load($document);
            self::fail('The roadmap loaded.');
        } catch (InvalidRoadmapException $exception) {
            self::assertStringContainsString($this->path(), $exception->getMessage());
            self::assertStringContainsString($message, $exception->getMessage());
        }
    }

    /**
     * @return iterable<string, array{list<string|int>, mixed, string}>
     */
    public static function brokenDocuments(): iterable
    {
        $item = ['stages', 0, 'items', 0];
        $keyMessage = '"key" needs 1-64 lower-case letters, digits or hyphens.';
        $urlMessage = 'stage 0 "core", item 0 "core-first": "url" must be an https link';

        yield 'the code of another certification' => [['certification'], 'ccdv-f', ': "certification" must be "ccar-f".'];
        yield 'no certification' => [['certification'], null, ': "certification" must be "ccar-f".'];
        yield 'an unknown file key' => [['version'], 1, ': unknown key version.'];
        yield 'stages that are no list' => [['stages'], ['core' => []], ': "stages" must be a list with at least one entry.'];
        yield 'no stage' => [['stages'], [], ': "stages" must be a list with at least one entry.'];
        yield 'a stage that is no map' => [['stages', 0], 'core', ', stage 0: "key" needs'];
        yield 'an unknown stage key' => [['stages', 0, 'url'], self::COURSE_URL, ', stage 0 "core": unknown key url.'];
        yield 'a stage key with a capital' => [['stages', 0, 'key'], 'Core', ", stage 0: {$keyMessage}"];
        yield 'an empty stage title' => [['stages', 0, 'title'], ' ', ', stage 0 "core": "title" must be a text of 1-120 characters.'];
        yield 'an unknown kind' => [['stages', 0, 'kind'], 'video', ', stage 0 "core": "kind" is unknown.'];
        yield 'a kind that is no text' => [['stages', 0, 'kind'], 1, ', stage 0 "core": "kind" is unknown.'];
        yield 'an optional flag that is a text' => [['stages', 2, 'optional'], 'yes', ', stage 2 "deeper": "optional" must be true or false.'];
        yield 'a stage without items' => [['stages', 0, 'items'], [], ', stage 0 "core": "items" must be a list with at least one entry.'];
        yield 'a practice stage with items' => [['stages', 1, 'items'], [], ', stage 1 "practice": a practice stage has no "items".'];
        yield 'no practice stage' => [['stages', 1], self::document()['stages'][2], ': stage key deeper is used twice.'];
        yield 'two practice stages' => [['stages', 2], ['key' => 'again', 'title' => 'Again', 'kind' => 'practice'], ': exactly one stage must have the kind "practice".'];
        yield 'a stage key twice' => [['stages', 2, 'key'], 'core', ': stage key core is used twice.'];
        yield 'an item key twice' => [['stages', 2, 'items', 0, 'key'], 'core-first', ': item key core-first is used twice.'];
        yield 'a link twice' => [['stages', 2, 'items', 0, 'url'], self::COURSE_URL, ': item url ' . self::COURSE_URL . ' is used twice.'];
        yield 'an item key that is too long' => [[...$item, 'key'], str_repeat('k', RoadmapRules::KEY_MAX_LENGTH + 1), ", stage 0 \"core\", item 0: {$keyMessage}"];
        yield 'an item key that ends with a line feed' => [[...$item, 'key'], "core-first\n", ", item 0: {$keyMessage}"];
        yield 'an item key that is a number' => [[...$item, 'key'], 7, ", item 0: {$keyMessage}"];
        yield 'an unknown item key' => [[...$item, 'note'], 'x', ', item 0 "core-first": unknown key note.'];
        yield 'a title that is too long' => [[...$item, 'title'], str_repeat('é', RoadmapRules::TITLE_MAX_LENGTH + 1), '"title" must be a text of 1-120 characters.'];
        yield 'a title that is a list' => [[...$item, 'title'], ['First'], '"title" must be a text of 1-120 characters.'];
        yield 'no url' => [[...$item, 'url'], null, $urlMessage];
        yield 'an http link' => [[...$item, 'url'], 'http://academy.claude.com/courses/first', $urlMessage];
        yield 'a link to another host' => [[...$item, 'url'], 'https://example.com/courses/first', $urlMessage];
        yield 'a link to a look-alike host' => [[...$item, 'url'], 'https://academy.claude.com.example.com/first', $urlMessage];
        yield 'a link with credentials' => [[...$item, 'url'], 'https://user:secret@academy.claude.com/courses/first', $urlMessage];
        yield 'a link whose host hides behind credentials' => [[...$item, 'url'], 'https://academy.claude.com@example.com/first', $urlMessage];
        yield 'a link with a port' => [[...$item, 'url'], 'https://academy.claude.com:8443/courses/first', $urlMessage];
        yield 'a link with a query' => [[...$item, 'url'], 'https://academy.claude.com/courses/first?next=x', $urlMessage];
        yield 'a link with an anchor' => [[...$item, 'url'], 'https://academy.claude.com/courses/first#x', $urlMessage];
        yield 'a link with a backslash' => [[...$item, 'url'], 'https://academy.claude.com\\@example.com/first', $urlMessage];
        yield 'a host in capitals' => [[...$item, 'url'], 'https://ACADEMY.claude.com/courses/first', $urlMessage];
        yield 'a script link' => [[...$item, 'url'], 'javascript:alert(1)', $urlMessage];
        yield 'an unknown access' => [[...$item, 'access'], 'paid', '"access" must be "public" or "partner".'];
        yield 'no access' => [[...$item, 'access'], null, '"access" must be "public" or "partner".'];
        yield 'no minutes value' => [[...$item, 'minutes'], null, '"minutes" must be a whole number from 1 to 6000.'];
        yield 'zero minutes' => [[...$item, 'minutes'], 0, '"minutes" must be a whole number from 1 to 6000.'];
        yield 'too many minutes' => [[...$item, 'minutes'], RoadmapRules::MAX_MINUTES + 1, '"minutes" must be a whole number from 1 to 6000.'];
        yield 'minutes as a text' => [[...$item, 'minutes'], '90', '"minutes" must be a whole number from 1 to 6000.'];
        yield 'minutes with a fraction' => [[...$item, 'minutes'], 1.5, '"minutes" must be a whole number from 1 to 6000.'];
        yield 'an empty summary' => [[...$item, 'summary'], '', '"summary" must be a text of 1-200 characters.'];
        yield 'a summary that is too long' => [[...$item, 'summary'], str_repeat('é', RoadmapRules::SUMMARY_MAX_LENGTH + 1), '"summary" must be a text of 1-200 characters.'];
    }

    /**
     * @return array{certification: string, stages: list<array<string, mixed>>}
     */
    private static function document(): array
    {
        return [
            'certification' => self::CERTIFICATION->value,
            'stages' => [
                [
                    'key' => 'core',
                    'title' => 'Core courses',
                    'items' => [
                        ['key' => 'core-first', 'title' => 'First course', 'url' => self::COURSE_URL, 'access' => 'public', 'minutes' => 90, 'summary' => 'What the course teaches.'],
                        ['key' => 'core-second', 'title' => 'Second course', 'url' => 'https://anthropic-partners.skilljar.com/path/second', 'access' => 'partner'],
                    ],
                ],
                ['key' => 'practice', 'title' => 'Practise in this app', 'kind' => 'practice'],
                [
                    'key' => 'deeper',
                    'title' => 'Go deeper',
                    'kind' => 'items',
                    'optional' => true,
                    'items' => [
                        ['key' => 'deeper-third', 'title' => 'Third course', 'url' => 'https://cc.sj-cdn.net/guide_1.pdf', 'access' => 'public', 'minutes' => 30],
                    ],
                ],
            ],
        ];
    }

    /**
     * Returns the data with the value at the key path replaced (or added).
     *
     * @param array<array-key, mixed> $data
     * @param list<string|int> $path
     *
     * @return array<array-key, mixed>
     */
    private static function replaced(array $data, array $path, mixed $value): array
    {
        $key = array_shift($path);
        self::assertNotNull($key);
        $child = $data[$key] ?? [];
        $data[$key] = ([] === $path) ? $value : self::replaced(is_array($child) ? $child : [], $path, $value);

        return $data;
    }

    /**
     * @param array<array-key, mixed> $document
     */
    private function load(array $document): Roadmap
    {
        file_put_contents($this->path(), Yaml::dump($document, 6));
        $loader = new RoadmapLoader($this->directory);

        return $loader->load(self::CERTIFICATION);
    }

    private function path(): string
    {
        return "{$this->directory}/" . self::CERTIFICATION->roadmapFile();
    }
}
