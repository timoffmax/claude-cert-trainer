<?php

declare(strict_types=1);

namespace App\Fix;

use App\Entity\Question;
use App\Entity\QuestionFix;
use App\Repository\QuestionFixRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Saves or removes the owner's fix of one question and regrades its items, all in one transaction.
 */
final readonly class FixSaver
{
    /**
     * Takes the entity manager, the fix repository, the regrader and the clock.
     *
     * @param EntityManagerInterface $entityManager
     * @param QuestionFixRepository $questionFixRepository
     * @param Regrader $regrader
     * @param ClockInterface $clock
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private QuestionFixRepository $questionFixRepository,
        private Regrader $regrader,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Writes the fix (a null status removes it), based on the question's current content, then regrades.
     *
     * @param Question $question
     * @param FixInput $input
     *
     * @return void
     */
    public function save(Question $question, FixInput $input): void
    {
        $now = $this->clock->now();
        $this->entityManager->wrapInTransaction(
            function () use ($question, $input, $now): void {
                $fix = $this->questionFixRepository->findOneBy(['question' => $question]);
                $savedFix = $this->apply($question, $fix, $input, $now);
                $this->regrader->regrade($question, $savedFix);
                $this->entityManager->flush();
            },
        );
    }

    /**
     * Creates, changes or removes the fix and returns the fix that now holds, or null.
     *
     * @param Question $question
     * @param QuestionFix|null $fix
     * @param FixInput $input
     * @param DateTimeImmutable $now
     *
     * @return QuestionFix|null
     */
    private function apply(Question $question, ?QuestionFix $fix, FixInput $input, DateTimeImmutable $now): ?QuestionFix
    {
        $result = $fix;
        $status = $input->status;

        if ((null === $status) && (null !== $fix)) {
            $this->entityManager->remove($fix);
            $result = null;
        }

        if ((null !== $status) && (null !== $fix)) {
            $fix->change($status, $input->correctKeys, $input->note, $input->docUrl, $now);
        }

        if ((null !== $status) && (null === $fix)) {
            $result = new QuestionFix($question, $status, $input->correctKeys, $input->note, $input->docUrl, $now);
            $this->entityManager->persist($result);
        }

        return $result;
    }
}
