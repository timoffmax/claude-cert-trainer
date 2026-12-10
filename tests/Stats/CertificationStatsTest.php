<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Entity\Attempt;
use App\Entity\Question;
use App\Entity\User;
use App\Enum\Certification;
use App\Enum\ExamTopic;
use App\Enum\ReadinessState;
use App\Stats\DashboardSummaryBuilder;
use App\Stats\ReadinessRules;
use App\Stats\ReviewQueue;
use App\Stats\StatsBuilder;
use App\Stats\TopicReadiness;
use App\Stats\TopicStats;
use App\Stats\WeakQuestion;
use App\Stats\WeakQuestions;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\TwoCertificationsTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Proves that the report, the readiness, the dashboard summary, the weak list and the review queue of one user read
 * one certification only. The seed answers every architect question right and every developer question wrong.
 */
final class CertificationStatsTest extends KernelTestCase
{
    use AccuracyTotalsTrait;
    use ClockSensitiveTrait;
    use MigratedDatabaseTrait;
    use TwoCertificationsTrait;

    /** Long after the seeded answers of 7 December 2026, so that every answered question is due. */
    private const string NOW = '2027-03-01 12:00:00';

    private const int PER_DOMAIN = ReadinessRules::MIN_QUESTIONS;

    private EntityManagerInterface $entityManager;

    private User $user;

    /** @var array<string, array{questions: list<Question>, attempt: Attempt}> */
    private array $seeded = [];

    protected function setUp(): void
    {
        $kernel = self::bootKernel();
        $this->resetDatabase($kernel);
        self::mockTime(new DateTimeImmutable(self::NOW));
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->user = $this->testUser($this->entityManager);
        $this->seeded = $this->seedTwoCertifications($this->entityManager, self::PER_DOMAIN);
    }

    /**
     * @return iterable<string, array{Certification, bool}> the certification and whether its answers are right
     */
    public static function certifications(): iterable
    {
        yield 'architect, every answer right' => [Certification::ClaudeArchitect, true];
        yield 'developer, every answer wrong' => [Certification::ClaudeDeveloper, false];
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

    #[DataProvider('certifications')]
    public function testReportHoldsTheDomainsTheBankAndTheAnswersOfTheCertificationOnly(Certification $certification, bool $isRight): void
    {
        $report = self::getContainer()->get(StatsBuilder::class)->build($this->user, $certification);
        $answerCount = $this->questionCount($certification);
        $expected = [$answerCount, $isRight ? $answerCount : 0];

        self::assertSame(ExamTopic::of($certification), array_map(static fn (TopicStats $row): ExamTopic => $row->topic, $report->topics));
        self::assertSame($expected, $this->totals($report->overall));
        self::assertSame([$certification->pack()->bank()->label()], array_column($report->banks, 'label'));
        self::assertSame([$answerCount], array_map(static fn ($group): int => $group->accuracy->total, $report->answerKinds));
        self::assertSame([], $report->examScores);

        foreach ($report->topics as $row) {
            self::assertSame([self::PER_DOMAIN, self::PER_DOMAIN], [$row->poolCount, $row->seenCount]);
        }
    }

    #[DataProvider('certifications')]
    public function testReadinessRatesTheDomainsOfTheCertificationFromItsOwnAnswers(Certification $certification, bool $isRight): void
    {
        $summary = self::getContainer()->get(DashboardSummaryBuilder::class)->build($this->user, $certification);
        $expectedState = $isRight ? ReadinessState::Ready : ReadinessState::AtRisk;
        $domainCount = count(ExamTopic::of($certification));

        self::assertSame($certification, $summary->certification);
        self::assertSame(ExamTopic::of($certification), array_map(static fn (TopicReadiness $topic): ExamTopic => $topic->topic, $summary->topics));
        self::assertSame(array_fill(0, $domainCount, $expectedState), array_map(static fn (TopicReadiness $topic): ReadinessState => $topic->state, $summary->topics));
        self::assertSame($isRight, $summary->isEveryRatedTopicReady());
    }

    #[DataProvider('certifications')]
    public function testDashboardSummaryCountsTheSeenTheWeakAndTheDueQuestionsOfTheCertificationOnly(Certification $certification, bool $isRight): void
    {
        $summary = self::getContainer()->get(DashboardSummaryBuilder::class)->build($this->user, $certification);
        $questionCount = $this->questionCount($certification);

        self::assertSame([$questionCount, $questionCount], [$summary->seenCount, $summary->poolCount]);
        self::assertSame($isRight ? 0 : $questionCount, $summary->weakCount);
        self::assertSame($questionCount, $summary->dueCount);
        self::assertSame($questionCount, $summary->overall->total);
    }

    #[DataProvider('certifications')]
    public function testWeakListHoldsTheQuestionsOfTheCertificationOnly(Certification $certification, bool $isRight): void
    {
        $weakQuestions = self::getContainer()->get(WeakQuestions::class);
        $firstTopic = ExamTopic::of($certification)[0];

        $all = $weakQuestions->find($this->user, $certification, null);
        $ofTopic = $weakQuestions->find($this->user, $certification, $firstTopic);

        self::assertCount($isRight ? 0 : $this->questionCount($certification), $all);
        self::assertCount($isRight ? 0 : self::PER_DOMAIN, $ofTopic);
        self::assertSame($isRight ? [] : [$certification], $this->certificationsOf(array_map(static fn (WeakQuestion $weak): Question => $weak->question, $all)));
    }

    public function testWeakListOfADomainOfAnotherCertificationIsEmpty(): void
    {
        $architectTopic = ExamTopic::of(Certification::ClaudeArchitect)[0];
        $developerTopic = ExamTopic::of(Certification::ClaudeDeveloper)[0];
        $weakQuestions = self::getContainer()->get(WeakQuestions::class);

        self::assertSame([], $weakQuestions->find($this->user, Certification::ClaudeDeveloper, $architectTopic));
        self::assertSame([], $weakQuestions->find($this->user, Certification::ClaudeArchitect, $developerTopic));
    }

    #[DataProvider('everyCertification')]
    public function testReviewQueueHoldsTheQuestionsOfTheCertificationOnly(Certification $certification): void
    {
        $reviewQueue = self::getContainer()->get(ReviewQueue::class);
        $questionCount = $this->questionCount($certification);
        $seededIds = array_map(static fn (Question $question): int => (int)$question->getId(), $this->seeded[$certification->value]['questions']);

        $schedule = $reviewQueue->scheduleOf($this->user, $certification);
        $due = $reviewQueue->dueQuestions($this->user, $certification, $questionCount + 1);

        self::assertSame($seededIds, $schedule->questionIds());
        self::assertSame($questionCount, $reviewQueue->dueCount($schedule));
        self::assertCount($questionCount, $due);
        self::assertSame([$certification], $this->certificationsOf(array_values($due)));
    }

    private function questionCount(Certification $certification): int
    {
        return count(ExamTopic::of($certification)) * self::PER_DOMAIN;
    }

    /**
     * @param list<Question> $questions
     *
     * @return list<Certification> each certification of the questions once
     */
    private function certificationsOf(array $questions): array
    {
        $result = [];

        foreach ($questions as $question) {
            $certification = $question->getCertification();
            $result[$certification->value] = $certification;
        }

        return array_values($result);
    }
}
