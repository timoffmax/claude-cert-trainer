<?php

declare(strict_types=1);

namespace App\Quiz;

use App\Entity\Attempt;
use App\Entity\AttemptItem;
use App\Entity\Question;
use App\Entity\QuestionFix;
use App\Entity\User;
use App\Enum\AttemptMode;
use App\Enum\AttemptStatus;
use App\Repository\AttemptItemRepository;
use App\Repository\AttemptRepository;
use App\Repository\QuestionFixRepository;
use DateInterval;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Starts, answers, finishes and abandons attempts; each change is one transaction.
 */
final readonly class QuizRunner
{
    private const int FIRST_POSITION = 1;

    private const int MIN_SEED = 1;

    /**
     * Takes the services a run needs.
     *
     * @param EntityManagerInterface $entityManager
     * @param QuestionPool $questionPool
     * @param QuestionPicker $questionPicker
     * @param ItemGrader $itemGrader
     * @param AttemptRepository $attemptRepository
     * @param AttemptItemRepository $attemptItemRepository
     * @param QuestionFixRepository $questionFixRepository
     * @param ClockInterface $clock
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private QuestionPool $questionPool,
        private QuestionPicker $questionPicker,
        private ItemGrader $itemGrader,
        private AttemptRepository $attemptRepository,
        private AttemptItemRepository $attemptItemRepository,
        private QuestionFixRepository $questionFixRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Closes any open attempt of the user (graded when it is past its deadline or an answered training, drill or
     * review run, else abandoned), then starts a new one for the user.
     *
     * @param User $user
     * @param QuizSetup $setup
     *
     * @return Attempt
     *
     * @throws EmptyPoolException when no question matches the setup
     */
    public function start(User $user, QuizSetup $setup): Attempt
    {
        $questions = $this->questionPool->questions($setup);

        return $this->startWith($user, $setup, $questions);
    }

    /**
     * Starts an attempt of the user over the given questions instead of the setup's pool (a drill or a review), closing
     * the user's open attempts first as start() does.
     *
     * @param User $user
     * @param QuizSetup $setup
     * @param array<int, Question> $questions keyed by id
     *
     * @return Attempt
     *
     * @throws EmptyPoolException when no question is given
     */
    public function startWith(User $user, QuizSetup $setup, array $questions): Attempt
    {
        if ([] === $questions) {
            throw new EmptyPoolException();
        }

        $candidates = $this->questionPool->candidates($questions);
        $seenQuestionIds = $this->attemptItemRepository->findSeenQuestionIds($user);
        $seed = random_int(self::MIN_SEED, PHP_INT_MAX);
        $prefersUnseen = $setup->mode->prefersUnseenQuestions();
        $isWeighted = $setup->isWeighted();
        $request = new PickRequest(
            $setup->certification,
            $candidates,
            $setup->length,
            $isWeighted,
            $prefersUnseen,
            $seenQuestionIds,
            $seed,
        );
        $picked = $this->questionPicker->pick($request);
        $questionIds = array_map(static fn (PickedQuestion $pick): int => $pick->questionId, $picked);
        $now = $this->clock->now();
        $deadlineAt = $this->deadlineFor($setup, $now);
        $result = new Attempt(
            $user,
            $setup->mode,
            $setup->certification,
            $questionIds,
            $seed,
            $now,
            $deadlineAt,
            skipsDoubted: $setup->skipsDoubted,
            topics: $setup->topics,
        );
        $position = self::FIRST_POSITION;

        foreach ($picked as $pick) {
            new AttemptItem($result, $position, $questions[$pick->questionId], $pick->answerOrder);
            ++$position;
        }

        $this->entityManager->wrapInTransaction(
            function () use ($user, $result, $now): void {
                $this->closeOpenAttempts($user, $now);
                $this->entityManager->persist($result);
                $this->entityManager->flush();
            },
        );

        return $result;
    }

    /**
     * Closes the user's open attempts by the rule of a new start, without starting one: the review reads the due
     * questions after the open run's answers count.
     *
     * @param User $user
     *
     * @return void
     */
    public function closeOpen(User $user): void
    {
        $now = $this->clock->now();
        $this->entityManager->wrapInTransaction(
            function () use ($user, $now): void {
                $this->closeOpenAttempts($user, $now);
                $this->entityManager->flush();
            },
        );
    }

    /**
     * Stores and grades the answer of one item; null clears it. Only exam runs count unanswered items as wrong.
     *
     * @param AttemptItem $item
     * @param list<string>|null $selectedKeys
     * @param bool $isFlagged
     *
     * @return void
     */
    public function answer(AttemptItem $item, ?array $selectedKeys, bool $isFlagged): void
    {
        $now = $this->clock->now();

        if (null === $selectedKeys) {
            $item->clearAnswer();
        }

        if (null !== $selectedKeys) {
            $item->answer($selectedKeys, $now);
        }

        $item->setFlagged($isFlagged);
        $question = $item->getQuestion();
        $questionId = (int)$question->getId();
        $fixes = $this->questionFixRepository->findByQuestionIds([$questionId]);
        $this->gradeItem($item, $fixes, countsUnanswered: false);
        $attempt = $item->getAttempt();
        $attempt->recountTotals();
        $this->entityManager->flush();
    }

    /**
     * Grades every item (unanswered ones count as wrong in exam runs), stores the totals and closes the attempt:
     * expired once its deadline has come, else finished.
     *
     * @param Attempt $attempt
     *
     * @return void
     */
    public function finish(Attempt $attempt): void
    {
        $now = $this->clock->now();
        $this->closeGraded($attempt, $now);
        $this->entityManager->flush();
    }

    /**
     * Closes the attempt as abandoned, the user's deliberate discard; the stats never count it.
     *
     * @param Attempt $attempt
     *
     * @return void
     */
    public function abandon(Attempt $attempt): void
    {
        $now = $this->clock->now();
        $attempt->close(AttemptStatus::Abandoned, $now);
        $this->entityManager->flush();
    }

    /**
     * Returns the deadline of a timed exam started now, or null for the untimed modes.
     *
     * @param QuizSetup $setup
     * @param DateTimeImmutable $now
     *
     * @return DateTimeImmutable|null
     */
    private function deadlineFor(QuizSetup $setup, DateTimeImmutable $now): ?DateTimeImmutable
    {
        $result = null;

        if (AttemptMode::TimedExam === $setup->mode) {
            $minutes = $setup->certification->examMinutes();
            $duration = new DateInterval("PT{$minutes}M");
            $result = $now->add($duration);
        }

        return $result;
    }

    /**
     * Closes every attempt of the user that is still open, so that only one is ever active per user; an expired one
     * and a training, drill or review run with an answer keep their result, any other is abandoned.
     *
     * @param User $user
     * @param DateTimeImmutable $now
     *
     * @return void
     */
    private function closeOpenAttempts(User $user, DateTimeImmutable $now): void
    {
        $openAttempts = $this->attemptRepository->findActive($user);

        foreach ($openAttempts as $openAttempt) {
            $isExpired = $openAttempt->isExpiredAt($now);
            $keepsResult = $isExpired || $openAttempt->keepsAnswersOnNewStart();

            if ($keepsResult) {
                $this->closeGraded($openAttempt, $now);
            }

            if (false === $keepsResult) {
                $openAttempt->close(AttemptStatus::Abandoned, $now);
            }
        }
    }

    /**
     * Grades every item, stores the totals and closes the attempt as expired or finished; the caller flushes.
     *
     * @param Attempt $attempt
     * @param DateTimeImmutable $now
     *
     * @return void
     */
    private function closeGraded(Attempt $attempt, DateTimeImmutable $now): void
    {
        $mode = $attempt->getMode();
        $countsUnanswered = $mode->isExamRun();
        $items = $attempt->getItems();
        $questionIds = $attempt->getQuestionIds();
        $fixes = $this->questionFixRepository->findByQuestionIds($questionIds);
        $isExpired = $attempt->isExpiredAt($now);
        $status = match ($isExpired) {
            true => AttemptStatus::Expired,
            false => AttemptStatus::Finished,
        };

        foreach ($items as $item) {
            $this->gradeItem($item, $fixes, countsUnanswered: $countsUnanswered);
        }

        $attempt->recountTotals();
        $finishedAt = $this->finishedAtFor($attempt, $isExpired, $now);
        $attempt->close($status, $finishedAt);
    }

    /**
     * Grades the item against its question and the owner's fix, if the fixes hold one.
     *
     * @param AttemptItem $item
     * @param array<int, QuestionFix> $fixes
     * @param bool $countsUnanswered
     *
     * @return void
     */
    private function gradeItem(AttemptItem $item, array $fixes, bool $countsUnanswered): void
    {
        $question = $item->getQuestion();
        $questionId = (int)$question->getId();
        $fix = $fixes[$questionId] ?? null;
        $this->itemGrader->grade($item, $fix, countsUnanswered: $countsUnanswered);
    }

    /**
     * Returns the end time to store: the deadline for an expired exam, so that a late save keeps the real end.
     *
     * @param Attempt $attempt
     * @param bool $isExpired
     * @param DateTimeImmutable $now
     *
     * @return DateTimeImmutable
     */
    private function finishedAtFor(Attempt $attempt, bool $isExpired, DateTimeImmutable $now): DateTimeImmutable
    {
        $result = $now;
        $deadlineAt = $attempt->getDeadlineAt();

        if ($isExpired && (null !== $deadlineAt)) {
            $result = min($now, $deadlineAt);
        }

        return $result;
    }
}
