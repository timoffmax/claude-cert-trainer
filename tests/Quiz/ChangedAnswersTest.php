<?php

declare(strict_types=1);

namespace App\Tests\Quiz;

use App\Entity\Attempt;
use App\Entity\AttemptItem;
use App\Entity\Question;
use App\Enum\AttemptMode;
use App\Enum\AttemptStatus;
use App\Enum\FixStatus;
use App\Fix\FixInput;
use App\Fix\FixSaver;
use App\Quiz\ItemPresenter;
use App\Quiz\QuizRunner;
use App\Quiz\ShownAnswer;
use App\Tests\AnswerImportTrait;
use App\Tests\AttemptFactoryTrait;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\QuestionFactoryTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class ChangedAnswersTest extends KernelTestCase
{
    use AnswerImportTrait;
    use AttemptFactoryTrait;
    use ClockSensitiveTrait;
    use MigratedDatabaseTrait;
    use QuestionFactoryTrait;

    private const array OLD_TEXTS = ['Answer a of q', 'Answer b of q', 'Answer c of q', 'Answer d of q'];

    private EntityManagerInterface $entityManager;

    private Question $question;

    protected function setUp(): void
    {
        $kernel = self::bootKernel();
        $this->resetDatabase($kernel);
        self::mockTime(new DateTimeImmutable('2026-12-07 12:00:00'));
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->question = $this->makeQuestion('q');
        $this->entityManager->persist($this->question);
        $this->entityManager->flush();
    }

    public function testOpenItemAfterARewordShowsTheOldTextsAndGradesARightAnswerAsRight(): void
    {
        $attempt = $this->storeAttempt($this->entityManager, [[$this->question, null]], AttemptMode::Training, AttemptStatus::Active);
        $this->rewordAnswers($this->question, [0 => 'Reworded right answer', 2 => 'Reworded c']);
        $this->entityManager->flush();
        $item = $this->firstItem($attempt);

        $hidden = $this->presenter()->present($item, null, null, revealsAnswers: false);
        self::assertSame(self::OLD_TEXTS, array_map(static fn (ShownAnswer $answer): string => $answer->text, $hidden->answers));
        self::assertSame(['q-a', 'q-b', 'q-c', 'q-d'], array_map(static fn (ShownAnswer $answer): string => $answer->key, $hidden->answers));

        $this->runner()->answer($item, ['q-a'], isFlagged: false);

        self::assertTrue($item->isCorrect());
        self::assertTrue($item->wasScored());
        self::assertSame(['q-a'], $item->getCorrectKeysAtGrading());
        self::assertSame(1, $attempt->getCorrectCount());
    }

    public function testOpenItemStaysAnswerableWhenTheImportAddsTheRightAnswerAndRemovesOne(): void
    {
        $attempt = $this->storeAttempt($this->entityManager, [[$this->question, null]], AttemptMode::Training, AttemptStatus::Active);
        $answers = array_map(static fn (array $answer): array => [...$answer, 'correct' => ('q-e' === $answer['key'])], $this->question->getAnswers());
        $answers[3] = ['key' => 'q-e', 'label' => 'E', 'text' => 'A new right answer', 'correct' => true];
        $this->importAnswers($this->question, $answers);
        $this->entityManager->flush();
        $item = $this->firstItem($attempt);

        $view = $this->presenter()->present($item, null, null, revealsAnswers: false);
        $this->runner()->answer($item, ['q-a'], isFlagged: false);

        self::assertSame(self::OLD_TEXTS, array_map(static fn (ShownAnswer $answer): string => $answer->text, $view->answers));
        self::assertTrue($item->isCorrect());
        self::assertSame(['q-a'], $item->getCorrectKeysAtGrading());
    }

    public function testChangedItemWithAFixIsGradedOnItsOwnAnswersButNotScored(): void
    {
        $attempt = $this->storeAttempt($this->entityManager, [[$this->question, null]], AttemptMode::Training, AttemptStatus::Active);
        $this->rewordAnswers($this->question, [1 => 'Reworded b']);
        $this->entityManager->flush();
        $this->saveFix(new FixInput(FixStatus::Overridden, ['q-b-new'], null, null));
        $item = $this->firstItem($attempt);

        $this->runner()->answer($item, ['q-a'], isFlagged: false);

        self::assertTrue($item->isCorrect());
        self::assertFalse($item->wasScored());
        self::assertSame(['q-a'], $item->getCorrectKeysAtGrading());
    }

    public function testChangedItemGradesOnTheCurrentCorrectFlagOfAKeptAnswer(): void
    {
        $attempt = $this->storeAttempt($this->entityManager, [[$this->question, null]], AttemptMode::Training, AttemptStatus::Active);
        $answers = array_map(static fn (array $answer): array => [...$answer, 'correct' => ('q-b' === $answer['key'])], $this->question->getAnswers());
        $answers[2] = ['key' => 'q-c-new', 'label' => 'C', 'text' => 'Reworded c', 'correct' => false];
        $this->importAnswers($this->question, $answers);
        $this->entityManager->flush();
        $item = $this->firstItem($attempt);

        $this->runner()->answer($item, ['q-b'], isFlagged: false);

        self::assertTrue($item->hasChangedAnswers());
        self::assertTrue($item->isCorrect());
        self::assertTrue($item->wasScored());
        self::assertSame(['q-b'], $item->getCorrectKeysAtGrading());
    }

    public function testRemovingTheFixScoresAChangedItemAnsweredWhileTheFixExisted(): void
    {
        $attempt = $this->storeAttempt($this->entityManager, [[$this->question, null]], AttemptMode::Training, AttemptStatus::Active);
        $this->rewordAnswers($this->question, [1 => 'Reworded b']);
        $this->entityManager->flush();
        $this->saveFix(new FixInput(FixStatus::Overridden, ['q-b-new'], null, null));
        $item = $this->firstItem($attempt);
        $this->runner()->answer($item, ['q-a'], isFlagged: false);
        self::assertFalse($item->wasScored());

        $this->saveFix(new FixInput(null, [], null, null));

        self::assertTrue($item->isCorrect());
        self::assertTrue($item->wasScored());
        self::assertSame([1, 1], [$attempt->getScoredCount(), $attempt->getCorrectCount()]);
    }

    public function testKeptKeysAndAnAddedWrongAnswerStillGradeWithTheCurrentQuestion(): void
    {
        $attempt = $this->storeAttempt($this->entityManager, [[$this->question, null]], AttemptMode::Training, AttemptStatus::Active);
        $answers = array_map(static fn (array $answer): array => [...$answer, 'correct' => ('q-b' === $answer['key'])], $this->question->getAnswers());
        $answers[] = ['key' => 'q-e', 'label' => 'E', 'text' => 'A new wrong answer', 'correct' => false];
        $this->importAnswers($this->question, $answers);
        $this->entityManager->flush();
        $item = $this->firstItem($attempt);

        $this->runner()->answer($item, ['q-b'], isFlagged: false);

        self::assertFalse($item->hasChangedAnswers());
        self::assertTrue($item->isCorrect());
        self::assertSame(['q-b'], $item->getCorrectKeysAtGrading());
    }

    public function testAFixRegradesAChangedItemUnscoredAndAnUnchangedItemScored(): void
    {
        $before = $this->storeAttempt($this->entityManager, [[$this->question, ['q-b']]]);
        $this->rewordAnswers($this->question, [2 => 'Reworded c']);
        $this->entityManager->flush();
        $after = $this->storeAttempt($this->entityManager, [[$this->question, ['q-b']]]);

        $this->saveFix(new FixInput(FixStatus::Overridden, ['q-b'], null, null));

        $oldItem = $this->firstItem($before);
        $newItem = $this->firstItem($after);
        self::assertSame([false, false, ['q-a']], [$oldItem->isCorrect(), $oldItem->wasScored(), $oldItem->getCorrectKeysAtGrading()]);
        self::assertSame([true, true, ['q-b']], [$newItem->isCorrect(), $newItem->wasScored(), $newItem->getCorrectKeysAtGrading()]);
    }

    public function testChangedItemGradesOnOneVersionWhenAnImportRemovesTheRightAnswerAndMarksAnotherOne(): void
    {
        $rightAttempt = $this->storeAttempt($this->entityManager, [[$this->question, null]], AttemptMode::Training, AttemptStatus::Active);
        $wrongAttempt = $this->storeAttempt($this->entityManager, [[$this->question, null]], AttemptMode::Training, AttemptStatus::Active);
        $answers = array_map(static fn (array $answer): array => [...$answer, 'correct' => ('q-b' === $answer['key'])], $this->question->getAnswers());
        array_shift($answers);
        $this->importAnswers($this->question, $answers);
        $this->entityManager->flush();
        $rightItem = $this->firstItem($rightAttempt);
        $wrongItem = $this->firstItem($wrongAttempt);

        $this->runner()->answer($rightItem, ['q-b'], isFlagged: false);
        $this->runner()->answer($wrongItem, ['q-a'], isFlagged: false);

        self::assertTrue($rightItem->hasChangedAnswers());
        self::assertSame(['q-b'], $rightItem->getAskedCorrectKeys());
        self::assertSame([true, ['q-b']], [$rightItem->isCorrect(), $rightItem->getCorrectKeysAtGrading()]);
        self::assertSame([false, ['q-b']], [$wrongItem->isCorrect(), $wrongItem->getCorrectKeysAtGrading()]);
    }

    public function testChangedItemsGradedBeforeAndAfterAFixCountTheSameWhileItExistsAndAfterItIsRemoved(): void
    {
        $before = $this->storeAttempt($this->entityManager, [[$this->question, null]], AttemptMode::Training, AttemptStatus::Active);
        $after = $this->storeAttempt($this->entityManager, [[$this->question, null]], AttemptMode::Training, AttemptStatus::Active);
        $this->rewordAnswers($this->question, [1 => 'Reworded b']);
        $this->entityManager->flush();
        $itemX = $this->firstItem($before);
        $itemY = $this->firstItem($after);
        $this->runner()->answer($itemX, ['q-a'], isFlagged: false);
        self::assertSame([true, true], [$itemX->isCorrect(), $itemX->wasScored()]);

        $this->saveFix(new FixInput(FixStatus::Overridden, ['q-b-new'], null, null));
        $this->runner()->answer($itemY, ['q-a'], isFlagged: false);

        $grades = [[$itemX->isCorrect(), $itemX->wasScored()], [$itemY->isCorrect(), $itemY->wasScored()]];
        self::assertSame([[true, false], [true, false]], $grades);
        self::assertSame([0, 0], [$before->getScoredCount(), $before->getCorrectCount()]);

        $this->saveFix(new FixInput(null, [], null, null));

        $grades = [[$itemX->isCorrect(), $itemX->wasScored()], [$itemY->isCorrect(), $itemY->wasScored()]];
        self::assertSame([[true, true], [true, true]], $grades);
        self::assertSame([1, 1], [$before->getScoredCount(), $before->getCorrectCount()]);
        self::assertSame([1, 1], [$after->getScoredCount(), $after->getCorrectCount()]);
    }

    private function firstItem(Attempt $attempt): AttemptItem
    {
        $item = $attempt->getItems()->first();
        self::assertInstanceOf(AttemptItem::class, $item);

        return $item;
    }

    private function saveFix(FixInput $input): void
    {
        self::getContainer()->get(FixSaver::class)->save($this->question, $input);
    }

    private function presenter(): ItemPresenter
    {
        return self::getContainer()->get(ItemPresenter::class);
    }

    private function runner(): QuizRunner
    {
        return self::getContainer()->get(QuizRunner::class);
    }
}
