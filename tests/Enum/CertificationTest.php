<?php

declare(strict_types=1);

namespace App\Tests\Enum;

use App\Enum\Bank;
use App\Enum\Certification;
use App\Enum\ExamTopic;
use App\Enum\Pack;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CertificationTest extends TestCase
{
    private const int FULL_SHARE = 100;

    /**
     * @return iterable<string, array{Certification}>
     */
    public static function certifications(): iterable
    {
        foreach (Certification::cases() as $certification) {
            yield $certification->value => [$certification];
        }
    }

    public function testTheFirstCertificationKeepsItsExamNumbers(): void
    {
        $certification = Certification::ClaudeArchitect;

        self::assertSame(['ccar-f', 'CCAR-F'], [$certification->value, $certification->code()]);
        self::assertSame('Architect - Foundations', $certification->label());
        self::assertSame('Claude Certified Architect - Foundations', $certification->examName());
        self::assertSame([60, 120], [$certification->examLength(), $certification->examMinutes()]);
        self::assertSame([720, 1000, 72], [$certification->passScore(), $certification->scoreScale(), $certification->passMarkPercent()]);
        self::assertSame(Pack::ClaudeArchitect, $certification->pack());
        self::assertSame('ccar-f.yml', $certification->roadmapFile());
        self::assertSame('task statement', $certification->categoryNoun());
        self::assertCount(5, $certification->topics());
    }

    public function testTheDeveloperCertificationHasTheNumbersOfItsExamGuide(): void
    {
        $certification = Certification::ClaudeDeveloper;

        self::assertSame(['ccdv-f', 'CCDV-F'], [$certification->value, $certification->code()]);
        self::assertSame('Developer - Foundations', $certification->label());
        self::assertSame('Claude Certified Developer - Foundations', $certification->examName());
        self::assertSame([70, 120], [$certification->examLength(), $certification->examMinutes()]);
        self::assertSame([720, 1000, 72], [$certification->passScore(), $certification->scoreScale(), $certification->passMarkPercent()]);
        self::assertSame(Pack::ClaudeDeveloper, $certification->pack());
        self::assertSame(Bank::ClaudeDeveloper, $certification->pack()->bank());
        self::assertSame('ccdv-f.yml', $certification->roadmapFile());
        self::assertSame('objective', $certification->categoryNoun());
        self::assertCount(8, $certification->topics());
    }

    public function testBanksAreThePublicBankOfTheCertificationThenThePrivatePacks(): void
    {
        self::assertSame([Bank::ClaudeArchitect, Bank::Private], Certification::ClaudeArchitect->banks());
        self::assertSame([Bank::ClaudeDeveloper, Bank::Private], Certification::ClaudeDeveloper->banks());
    }

    #[DataProvider('certifications')]
    public function testDomainWeightsAddUpToTheWholeExam(Certification $certification): void
    {
        $weights = array_map(static fn (ExamTopic $topic): int => $topic->weight(), $certification->topics());

        self::assertSame(self::FULL_SHARE, array_sum($weights));
    }

    #[DataProvider('certifications')]
    public function testTopicsAreTheDomainsOfTheCertificationOnly(Certification $certification): void
    {
        $topics = $certification->topics();

        self::assertNotSame([], $topics);
        self::assertSame($topics, ExamTopic::of($certification));

        foreach ($topics as $topic) {
            self::assertSame($certification, $topic->certification());
        }
    }

    #[DataProvider('certifications')]
    public function testThePackOfACertificationHoldsItsQuestions(Certification $certification): void
    {
        self::assertSame($certification, $certification->pack()->certification());
        self::assertSame("{$certification->value}.yml", $certification->roadmapFile());
    }

    #[DataProvider('certifications')]
    public function testThePassLineLiesInsideTheScoreScale(Certification $certification): void
    {
        self::assertGreaterThan(0, $certification->examLength());
        self::assertGreaterThan(0, $certification->examMinutes());
        self::assertLessThan($certification->scoreScale(), $certification->passScore());
        self::assertLessThan(self::FULL_SHARE, $certification->passMarkPercent());
    }

    public function testCodesLabelsPacksAndRoadmapFilesAreUnique(): void
    {
        $certifications = Certification::cases();
        $count = count($certifications);
        $codes = array_map(static fn (Certification $certification): string => $certification->code(), $certifications);
        $labels = array_map(static fn (Certification $certification): string => $certification->label(), $certifications);
        $packs = array_map(static fn (Certification $certification): string => $certification->pack()->value, $certifications);
        $files = array_map(static fn (Certification $certification): string => $certification->roadmapFile(), $certifications);

        self::assertCount($count, array_unique($codes));
        self::assertCount($count, array_unique($labels));
        self::assertCount($count, array_unique($packs));
        self::assertCount($count, array_unique($files));
    }

    public function testEveryExamTopicBelongsToOneCertification(): void
    {
        $listed = array_merge(...array_map(static fn (Certification $certification): array => $certification->topics(), Certification::cases()));

        self::assertEqualsCanonicalizing(ExamTopic::cases(), $listed);
        self::assertCount(count(ExamTopic::cases()), $listed);
    }
}
