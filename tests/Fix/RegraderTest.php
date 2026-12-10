<?php

declare(strict_types=1);

namespace App\Tests\Fix;

use App\Bank\ImportedQuestion;
use App\Entity\Question;
use App\Enum\AttemptMode;
use App\Enum\AttemptStatus;
use App\Enum\FixStatus;
use App\Fix\FixInput;
use App\Fix\FixSaver;
use App\Fix\Regrader;
use App\Repository\QuestionFixRepository;
use App\Tests\AttemptFactoryTrait;
use App\Tests\DatabaseReadTrait;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\QuestionFactoryTrait;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class RegraderTest extends KernelTestCase
{
    use AttemptFactoryTrait;
    use ClockSensitiveTrait;
    use DatabaseReadTrait;
    use MigratedDatabaseTrait;
    use QuestionFactoryTrait;

    /** The answer whose text changes upstream in changeContent(). */
    private const int CHANGED_ANSWER_POSITION = 3;

    private Connection $connection;

    private EntityManagerInterface $entityManager;

    private Question $first;

    private Question $second;

    protected function setUp(): void
    {
        $kernel = self::bootKernel();
        $this->connection = $this->resetDatabase($kernel);
        self::mockTime(new DateTimeImmutable('2026-12-07 12:00:00'));
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->first = $this->makeQuestion('q1');
        $this->second = $this->makeQuestion('q2');
        $this->entityManager->persist($this->first);
        $this->entityManager->persist($this->second);
        $this->entityManager->flush();
    }

    public function testOverrideRegradesPastItemsAndAttemptTotals(): void
    {
        $exam = $this->storeAttempt($this->entityManager, [[$this->first, ['q1-b']], [$this->second, ['q2-a']]]);
        $training = $this->storeAttempt($this->entityManager, [[$this->first, ['q1-a']]], AttemptMode::Training);
        self::assertSame([2, 1], $this->totals($exam->getId()));

        $this->save($this->first, new FixInput(FixStatus::Overridden, ['q1-b'], 'B is right', null));

        self::assertSame([2, 2], $this->totals($exam->getId()));
        self::assertSame([1, 0], $this->totals($training->getId()));
        $item = $this->item($exam->getId(), 1);
        self::assertSame([1, 1, ['q1-b']], [$item['is_correct'], $item['was_scored'], $item['correct_keys']]);
        self::assertSame(FixStatus::Overridden->value, $this->connection->fetchOne('SELECT status FROM question_fix'));
    }

    public function testDisputedAndExcludedItemsStopCounting(): void
    {
        $exam = $this->storeAttempt($this->entityManager, [[$this->first, ['q1-a']], [$this->second, ['q2-a']]]);

        $this->save($this->first, new FixInput(FixStatus::Disputed, [], null, null));

        self::assertSame([1, 1], $this->totals($exam->getId()));
        $item = $this->item($exam->getId(), 1);
        self::assertSame([1, 0, ['q1-a']], [$item['is_correct'], $item['was_scored'], $item['correct_keys']]);

        $this->save($this->second, new FixInput(FixStatus::Excluded, [], null, null));

        self::assertSame([0, 0], $this->totals($exam->getId()));
    }

    public function testUnansweredExamItemCountsWrongUntilDisputed(): void
    {
        $exam = $this->storeAttempt($this->entityManager, [[$this->first, null], [$this->second, ['q2-a']]]);
        self::assertSame([2, 1], $this->totals($exam->getId()));

        $this->save($this->first, new FixInput(FixStatus::Disputed, [], null, null));

        self::assertSame([1, 1], $this->totals($exam->getId()));
        self::assertSame(0, $this->item($exam->getId(), 1)['is_correct']);
    }

    public function testRemovingTheFixGradesWithTheBankKeysAgain(): void
    {
        $exam = $this->storeAttempt($this->entityManager, [[$this->first, ['q1-b']]]);
        $this->save($this->first, new FixInput(FixStatus::Overridden, ['q1-b'], null, null));
        self::assertSame([1, 1], $this->totals($exam->getId()));

        $this->save($this->first, new FixInput(null, [], null, null));

        self::assertSame([1, 0], $this->totals($exam->getId()));
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM question_fix'));
        self::assertSame(['q1-a'], $this->item($exam->getId(), 1)['correct_keys']);
    }

    public function testUngradedItemOfAnOpenAttemptStaysUngraded(): void
    {
        $open = $this->storeAttempt(
            $this->entityManager,
            [[$this->first, null], [$this->second, ['q2-a']]],
            AttemptMode::Exam,
            AttemptStatus::Active,
        );

        $this->save($this->first, new FixInput(FixStatus::Overridden, ['q1-b'], null, null));

        $item = $this->item($open->getId(), 1);
        self::assertSame([null, 0, null], [$item['is_correct'], $item['was_scored'], $item['correct_keys']]);
        self::assertSame([1, 1], $this->totals($open->getId()));
    }

    public function testStaleFixIsListedAndGradesWithTheBankKeysUnscoredUntilSavedAgain(): void
    {
        $exam = $this->storeAttempt($this->entityManager, [[$this->first, ['q1-b']], [$this->second, ['q2-a']]]);
        $this->save($this->first, new FixInput(FixStatus::Overridden, ['q1-b'], null, null));
        $fixRepository = self::getContainer()->get(QuestionFixRepository::class);
        self::assertSame([], $fixRepository->findStale());

        $this->changeContent($this->first);
        $fix = $fixRepository->findOneBy(['question' => $this->first]);
        self::getContainer()->get(Regrader::class)->regrade($this->first, $fix);
        $this->entityManager->flush();

        $stale = $fixRepository->findStale();
        self::assertCount(1, $stale);
        self::assertSame($this->first->getId(), $stale[0]->getQuestion()->getId());
        $item = $this->item($exam->getId(), 1);
        self::assertSame([0, 0, ['q1-a']], [$item['is_correct'], $item['was_scored'], $item['correct_keys']]);
        self::assertSame([1, 1], $this->totals($exam->getId()));

        $this->save($this->first, new FixInput(FixStatus::Overridden, ['q1-b'], null, null));

        self::assertSame([], $fixRepository->findStale());
        self::assertSame([2, 2], $this->totals($exam->getId()));
    }

    private function save(Question $question, FixInput $input): void
    {
        self::getContainer()->get(FixSaver::class)->save($question, $input);
    }

    private function changeContent(Question $question): void
    {
        $answers = [];

        foreach ($question->getAnswers() as $position => $answer) {
            if (self::CHANGED_ANSWER_POSITION === $position) {
                $answer['text'] = 'Changed upstream';
            }

            $answers[] = $answer;
        }

        $question->applyImport(new ImportedQuestion(
            $question->getStableKey(),
            $question->getBank(),
            $question->getCategory(),
            $question->getExamTopic(),
            $question->getRelevance(),
            $question->getText(),
            $answers,
            shuffleAnswers: true,
            docPath: null,
            docUrl: null,
            help: null,
            contentHash: hash('sha256', 'changed'),
        ));
        $this->entityManager->flush();
    }

    /**
     * @return array{int, int} scored and correct counts
     */
    private function totals(?int $attemptId): array
    {
        $row = $this->fetchRow($this->connection, 'SELECT scored_count, correct_count FROM attempt WHERE id = ?', [$attemptId]);

        return [$this->intCell($row, 'scored_count'), $this->intCell($row, 'correct_count')];
    }

    /**
     * @return array{is_correct: int|null, was_scored: int, correct_keys: list<string>|null}
     */
    private function item(?int $attemptId, int $position): array
    {
        $row = $this->fetchRow(
            $this->connection,
            'SELECT is_correct, was_scored, correct_keys_at_grading FROM attempt_item WHERE attempt_id = ? AND position = ?',
            [$attemptId, $position],
        );
        $keysJson = $this->nullableStringCell($row, 'correct_keys_at_grading');
        $keys = null;

        if (null !== $keysJson) {
            $keys = json_decode($keysJson, associative: true, flags: JSON_THROW_ON_ERROR);
            $keys = $this->stringList($keys);
        }

        return [
            'is_correct' => $this->nullableIntCell($row, 'is_correct'),
            'was_scored' => $this->intCell($row, 'was_scored'),
            'correct_keys' => $keys,
        ];
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        self::assertIsList($value);
        $result = [];

        foreach ($value as $item) {
            self::assertIsString($item);
            $result[] = $item;
        }

        return $result;
    }
}
