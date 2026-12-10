<?php

declare(strict_types=1);

namespace App\Tests\Roadmap;

use App\Enum\Certification;
use App\Roadmap\Roadmap;
use App\Roadmap\RoadmapLoader;
use App\Roadmap\RoadmapRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checks the committed roadmap files against the rules of the loader. It pins no title, count or link: the content
 * is data.
 */
final class CommittedRoadmapTest extends TestCase
{
    private const string ROADMAPS = __DIR__ . '/../../roadmaps';

    private const string FILE_PATTERN = '/*.yml';

    /**
     * @return iterable<string, array{Certification}>
     */
    public static function certifications(): iterable
    {
        foreach (Certification::cases() as $certification) {
            yield $certification->value => [$certification];
        }
    }

    #[DataProvider('certifications')]
    public function testEveryCertificationHasAValidRoadmapWithItems(Certification $certification): void
    {
        $roadmap = $this->load($certification);

        self::assertSame($certification, $roadmap->certification);
        self::assertNotSame([], $roadmap->itemKeys());
        self::assertNotSame([], $roadmap->requiredStages());
    }

    #[DataProvider('certifications')]
    public function testEveryItemSaysInOneSentenceWhatItIs(Certification $certification): void
    {
        $withoutSummary = [];

        foreach ($this->load($certification)->stages as $stage) {
            foreach ($stage->items as $item) {
                if (null === $item->summary) {
                    $withoutSummary[] = $item->key;
                }
            }
        }

        self::assertSame([], $withoutSummary);
    }

    public function testFolderHoldsNoRoadmapWithoutACertification(): void
    {
        $expected = array_map(static fn (Certification $certification): string => $certification->roadmapFile(), Certification::cases());
        $paths = glob(self::ROADMAPS . self::FILE_PATTERN);
        self::assertIsArray($paths);
        $files = array_map(basename(...), $paths);
        sort($expected);
        sort($files);

        self::assertSame($expected, $files);
    }

    public function testAllowedLinkHostsAreExactlyTheHostsTheRoadmapsUse(): void
    {
        $hosts = [];

        foreach (Certification::cases() as $certification) {
            foreach ($this->load($certification)->stages as $stage) {
                foreach ($stage->items as $item) {
                    $hosts[(string)parse_url($item->url, PHP_URL_HOST)] = true;
                }
            }
        }

        $used = array_keys($hosts);
        $allowed = RoadmapRules::LINK_HOSTS;
        sort($used);
        sort($allowed);

        self::assertSame($allowed, $used);
    }

    private function load(Certification $certification): Roadmap
    {
        $loader = new RoadmapLoader(self::ROADMAPS);

        return $loader->load($certification);
    }
}
