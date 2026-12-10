<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Attempt;
use App\Entity\Question;
use App\Entity\User;
use App\Enum\AttemptMode;
use App\Enum\Certification;
use App\Enum\ExamTopic;
use App\Repository\StatsRepository;
use App\Stats\AnswerEvent;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\TwoCertificationsTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Proves that every statistics query sees the attempts and the questions of one certification only. The seed gives
 * each certification one question per domain, one exam run over all of them and one timed exam over the first one.
 */
final class StatsRepositoryScopeTest extends KernelTestCase
{
    use MigratedDatabaseTrait;
    use TwoCertificationsTrait;

    private EntityManagerInterface $entityManager;

    private StatsRepository $statsRepository;

    private User $user;

    /** @var array<string, array{questions: list<Question>, attempt: Attempt}> */
    private array $seeded = [];

    /** @var array<string, Attempt> */
    private array $timedExams = [];

    protected function setUp(): void
    {
        $kernel = self::bootKernel();
        $this->resetDatabase($kernel);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->statsRepository = self::getContainer()->get(StatsRepository::class);
        $this->user = $this->testUser($this->entityManager);
        $this->seeded = $this->seedTwoCertifications($this->entityManager);

        foreach ($this->seeded as $code => $seed) {
            $first = $seed['questions'][0];
            $this->timedExams[$code] = $this->storeAttempt($this->entityManager, [[$first, [$first->getAnswers()[0]['key']]]], AttemptMode::TimedExam);
        }
    }

    /**
     * @return iterable<string, array{Certification, int}> the certification and the right answers of its exam run
     */
    public static function certifications(): iterable
    {
        yield 'architect, every answer right' => [Certification::ClaudeArchitect, count(ExamTopic::of(Certification::ClaudeArchitect))];
        yield 'developer, every answer wrong' => [Certification::ClaudeDeveloper, 0];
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
    public function testTopicMinuteTotalsHoldTheDomainsOfTheCertificationOnly(Certification $certification, int $rightAnswers): void
    {
        $rows = $this->statsRepository->topicMinuteTotals($this->user, $certification);

        self::assertSame($this->sortedTopicValues($certification), $this->sortedUnique(array_column($rows, 'topic')));
        self::assertSame($this->answerCount($certification), array_sum(array_column($rows, 'total')));
        self::assertSame($rightAnswers + 1, array_sum(array_column($rows, 'correct')));
    }

    #[DataProvider('certifications')]
    public function testBankCategoryTotalsHoldTheBankOfTheCertificationOnly(Certification $certification, int $rightAnswers): void
    {
        $rows = $this->statsRepository->bankCategoryTotals($this->user, $certification);

        self::assertSame([$certification->pack()->bank()->value], $this->sortedUnique(array_column($rows, 'bank')));
        self::assertSame($this->answerCount($certification), array_sum(array_column($rows, 'total')));
        self::assertSame($rightAnswers + 1, array_sum(array_column($rows, 'correct')));
    }

    #[DataProvider('certifications')]
    public function testAnswerKindTotalsCountTheAnswersOfTheCertificationOnly(Certification $certification, int $rightAnswers): void
    {
        $rows = $this->statsRepository->answerKindTotals($this->user, $certification);

        self::assertSame($this->answerCount($certification), array_sum(array_column($rows, 'total')));
        self::assertSame($rightAnswers + 1, array_sum(array_column($rows, 'correct')));
    }

    #[DataProvider('everyCertification')]
    public function testTimedExamScoresHoldTheTimedExamOfTheCertificationOnly(Certification $certification): void
    {
        $rows = $this->statsRepository->timedExamScores($this->user, $certification);

        self::assertSame([(int)$this->timedExams[$certification->value]->getId()], array_column($rows, 'id'));
    }

    #[DataProvider('everyCertification')]
    public function testTopicCoverageHoldsThePoolOfTheCertificationOnly(Certification $certification): void
    {
        $rows = $this->statsRepository->topicCoverage($this->user, $certification);
        $domainCount = count(ExamTopic::of($certification));

        self::assertSame($this->sortedTopicValues($certification), array_column($rows, 'topic'));
        self::assertSame(array_fill(0, $domainCount, 1), array_column($rows, 'pool'));
        self::assertSame(array_fill(0, $domainCount, 1), array_column($rows, 'seen'));
    }

    #[DataProvider('everyCertification')]
    public function testAnswerEventsHoldTheAnswersOfTheCertificationOnly(Certification $certification): void
    {
        $events = $this->statsRepository->answerEvents($this->user, $certification);
        $questionIds = array_map(static fn (Question $question): int => (int)$question->getId(), $this->seeded[$certification->value]['questions']);
        $eventTopics = array_map(static fn (AnswerEvent $event): string => (string)$event->topic?->value, $events);

        self::assertCount($this->answerCount($certification), $events);
        self::assertSame($questionIds, $this->sortedUnique(array_map(static fn (AnswerEvent $event): int => $event->questionId, $events)));
        self::assertSame($this->sortedTopicValues($certification), $this->sortedUnique($eventTopics));
    }

    public function testQuestionThatMovedToTheOtherCertificationCountsForNeither(): void
    {
        $moved = $this->seeded[Certification::ClaudeArchitect->value]['questions'][0];
        $developerTopic = ExamTopic::of(Certification::ClaudeDeveloper)[0];
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement('UPDATE question SET exam_topic = ? WHERE id = ?', [$developerTopic->value, $moved->getId()]);

        $architectIds = array_map(static fn (AnswerEvent $event): int => $event->questionId, $this->statsRepository->answerEvents($this->user, Certification::ClaudeArchitect));
        $developerSeen = array_sum(array_column($this->statsRepository->topicCoverage($this->user, Certification::ClaudeDeveloper), 'seen'));

        self::assertNotContains($moved->getId(), $architectIds);
        self::assertSame(count(ExamTopic::of(Certification::ClaudeDeveloper)), $developerSeen);
    }

    public function testAnotherUserHasNoRowOfEitherCertification(): void
    {
        $other = $this->testUser($this->entityManager, 'other');

        foreach (Certification::cases() as $certification) {
            self::assertSame([], $this->statsRepository->topicMinuteTotals($other, $certification));
            self::assertSame([], $this->statsRepository->timedExamScores($other, $certification));
            self::assertSame([], $this->statsRepository->answerEvents($other, $certification));
            self::assertSame(0, array_sum(array_column($this->statsRepository->topicCoverage($other, $certification), 'seen')));
        }
    }

    /**
     * Returns the scored answers of the certification's two runs: one per domain and the timed exam's one.
     */
    private function answerCount(Certification $certification): int
    {
        return count(ExamTopic::of($certification)) + 1;
    }

    /**
     * @return list<string>
     */
    private function sortedTopicValues(Certification $certification): array
    {
        return $this->sortedUnique(array_column(ExamTopic::of($certification), 'value'));
    }

    /**
     * @template T of int|string
     *
     * @param list<T> $values
     *
     * @return list<T>
     */
    private function sortedUnique(array $values): array
    {
        $result = array_values(array_unique($values));
        sort($result);

        return $result;
    }
}
