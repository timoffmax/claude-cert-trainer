<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Question;
use App\Enum\AttemptMode;
use App\Enum\Bank;
use App\Enum\Certification;
use App\Enum\ExamTopic;
use App\Fix\QuestionFilter;
use App\Repository\AttemptRepository;
use App\Repository\QuestionRepository;
use App\Tests\Fix\QuestionFilterTrait;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\TwoCertificationsTrait;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Proves that the question pool, the questions browser and the attempt lists see one certification only.
 */
final class CertificationScopeTest extends KernelTestCase
{
    use MigratedDatabaseTrait;
    use QuestionFilterTrait;
    use TwoCertificationsTrait;

    private const int PAGE_SIZE = 50;

    private EntityManagerInterface $entityManager;

    private QuestionRepository $questionRepository;

    private AttemptRepository $attemptRepository;

    protected function setUp(): void
    {
        $kernel = self::bootKernel();
        $this->resetDatabase($kernel);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->questionRepository = self::getContainer()->get(QuestionRepository::class);
        $this->attemptRepository = self::getContainer()->get(AttemptRepository::class);
    }

    /**
     * @return iterable<string, array{Certification, Certification}>
     */
    public static function certifications(): iterable
    {
        yield 'architect' => [Certification::ClaudeArchitect, Certification::ClaudeDeveloper];
        yield 'developer' => [Certification::ClaudeDeveloper, Certification::ClaudeArchitect];
    }

    #[DataProvider('certifications')]
    public function testThePoolWithoutDomainsHoldsEveryQuestionOfTheCertificationOnly(Certification $certification, Certification $other): void
    {
        $seeded = $this->seedTwoCertifications($this->entityManager, perDomain: 2);

        $pool = $this->questionRepository->findPool(skipsDoubted: false, certification: $certification);

        self::assertSame($this->idsOf($seeded[$certification->value]['questions']), $this->idsOf($pool));
        self::assertSame([], array_intersect($this->idsOf($seeded[$other->value]['questions']), $this->idsOf($pool)));
        self::assertSame([$certification], array_values(array_unique(array_map(static fn (Question $question): Certification => $question->getCertification(), $pool), SORT_REGULAR)));
    }

    public function testThePoolOfPickedDomainsHoldsOnlyThem(): void
    {
        $this->seedTwoCertifications($this->entityManager, perDomain: 2);

        $pool = $this->questionRepository->findPool(skipsDoubted: true, certification: Certification::ClaudeDeveloper, topics: [ExamTopic::DevToolsMcp]);

        self::assertCount(2, $pool);
        self::assertSame([ExamTopic::DevToolsMcp, ExamTopic::DevToolsMcp], array_map(static fn (Question $question): ExamTopic => $question->getExamTopic(), $pool));
    }

    public function testThePoolRefusesADomainOfAnotherCertification(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('The exam topic "dev_tools_mcp" is not a domain of CCAR-F.');

        $this->questionRepository->findPool(skipsDoubted: false, certification: Certification::ClaudeArchitect, topics: [ExamTopic::ClaudeCode, ExamTopic::DevToolsMcp]);
    }

    #[DataProvider('certifications')]
    public function testTheBrowserListsAndCountsTheQuestionsOfTheCertificationOnly(Certification $certification, Certification $other): void
    {
        $seeded = $this->seedTwoCertifications($this->entityManager);
        $filter = $this->filter([], $certification);
        $foreignTopic = ExamTopic::of($other)[0];
        $foreignFilter = $this->filter([QuestionFilter::FIELD_TOPIC => $foreignTopic->value], $certification);

        $page = $this->questionRepository->findBrowserPage($filter, self::PAGE_SIZE);

        self::assertSame($this->idsOf($seeded[$certification->value]['questions']), $this->idsOf($page));
        self::assertSame(count($page), $this->questionRepository->countBrowser($filter));
        self::assertSame(count($page), $this->questionRepository->countBrowser($foreignFilter));
    }

    public function testTheBrowserOfOneCertificationShowsNothingOfABankOfTheOther(): void
    {
        $this->seedTwoCertifications($this->entityManager);
        $filter = new QuestionFilter(Certification::ClaudeArchitect, Bank::ClaudeDeveloper, null, null, null, '', includesRetired: false, page: QuestionFilter::FIRST_PAGE);

        self::assertSame(0, $this->questionRepository->countBrowser($filter));
        self::assertSame([], $this->questionRepository->findBrowserPage($filter, self::PAGE_SIZE));
    }

    #[DataProvider('certifications')]
    public function testTheAttemptListsHoldTheAttemptsOfTheCertificationOnly(Certification $certification, Certification $other): void
    {
        $user = $this->testUser($this->entityManager);
        $seeded = $this->seedTwoCertifications($this->entityManager, user: $user);
        $attempt = $seeded[$certification->value]['attempt'];

        self::assertSame($certification, $attempt->getCertification());
        self::assertSame([$attempt], $this->attemptRepository->findNewestFirst($user, $certification));
        self::assertSame($attempt, $this->attemptRepository->findNewestOfModes($user, $certification, [AttemptMode::Exam]));
        self::assertNull($this->attemptRepository->findNewestOfModes($user, $certification, [AttemptMode::Training]));
        self::assertNotSame($seeded[$other->value]['attempt'], $attempt);
    }

    public function testTheAttemptListsLeaveOutAnotherUser(): void
    {
        $owner = $this->testUser($this->entityManager, 'owner');
        $reader = $this->testUser($this->entityManager, 'reader', certification: Certification::ClaudeDeveloper);
        $this->seedTwoCertifications($this->entityManager, user: $owner);

        self::assertSame(Certification::ClaudeDeveloper, $reader->getCertification());
        self::assertSame([], $this->attemptRepository->findNewestFirst($reader, Certification::ClaudeDeveloper));
        self::assertNull($this->attemptRepository->findNewestOfModes($reader, Certification::ClaudeArchitect, [AttemptMode::Exam]));
    }

    public function testTheSeededRunsDifferSoThatAMixedStatisticShows(): void
    {
        $seeded = $this->seedTwoCertifications($this->entityManager, perDomain: 2);
        $architect = $seeded[Certification::ClaudeArchitect->value]['attempt'];
        $developer = $seeded[Certification::ClaudeDeveloper->value]['attempt'];

        self::assertSame([10, 10], [$architect->getScoredCount(), $architect->getCorrectCount()]);
        self::assertSame([16, 0], [$developer->getScoredCount(), $developer->getCorrectCount()]);
    }

    /**
     * @param list<Question> $questions
     *
     * @return list<int>
     */
    private function idsOf(array $questions): array
    {
        return array_map(static fn (Question $question): int => (int)$question->getId(), $questions);
    }
}
