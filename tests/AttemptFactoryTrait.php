<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Attempt;
use App\Entity\AttemptItem;
use App\Entity\Question;
use App\Entity\User;
use App\Enum\AttemptMode;
use App\Enum\AttemptStatus;
use App\Enum\Certification;
use App\Quiz\ItemGrader;
use App\Quiz\Scorer;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Stores attempts graded as the quiz would grade them (no fix), for the regrading and stats tests; every answer and
 * the close take the given time. An attempt without a given user belongs to the test user (UserFactoryTrait); one
 * without a given certification takes the certification of its first question.
 */
trait AttemptFactoryTrait
{
    use UserFactoryTrait;

    /**
     * @param list<array{Question, list<string>|null}> $answers one question and its selected keys (null: unanswered) per item
     */
    private function storeAttempt(
        EntityManagerInterface $entityManager,
        array $answers,
        AttemptMode $mode = AttemptMode::Exam,
        AttemptStatus $status = AttemptStatus::Finished,
        ?DateTimeImmutable $at = null,
        ?User $user = null,
        ?Certification $certification = null,
    ): Attempt {
        $now = $at ?? new DateTimeImmutable('2026-12-07 10:00:00');
        $questionIds = array_map(static fn (array $answer): int => (int)$answer[0]->getId(), $answers);
        $owner = $user ?? $this->testUser($entityManager);
        $firstQuestion = $answers[0][0] ?? null;
        $certification ??= $firstQuestion?->getCertification() ?? Certification::ClaudeArchitect;
        $attempt = new Attempt($owner, $mode, $certification, $questionIds, 1, $now, null);
        $grader = new ItemGrader(new Scorer());
        $isClosedGraded = in_array($status, [AttemptStatus::Finished, AttemptStatus::Expired], strict: true);

        foreach ($answers as $index => [$question, $selectedKeys]) {
            $answerKeys = array_column($question->getAnswers(), 'key');
            $item = new AttemptItem($attempt, $index + 1, $question, $answerKeys);

            if (null !== $selectedKeys) {
                $item->answer($selectedKeys, $now);
            }

            if ((null !== $selectedKeys) || $isClosedGraded) {
                $grader->grade($item, null, countsUnanswered: $isClosedGraded && $mode->isExamRun());
            }
        }

        $attempt->recountTotals();

        if (AttemptStatus::Active !== $status) {
            $attempt->close($status, $now);
        }

        $entityManager->persist($attempt);
        $entityManager->flush();

        return $attempt;
    }
}
