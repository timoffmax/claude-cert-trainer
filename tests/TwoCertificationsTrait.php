<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Attempt;
use App\Entity\Question;
use App\Entity\User;
use App\Enum\Certification;
use App\Enum\ExamTopic;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Seeds both certifications for the isolation tests: the same number of questions in every domain of each, and one
 * finished exam run per certification that answers each of its questions (the first certification all right, the
 * second all wrong). The question text keys are "two-<domain>-<n>".
 */
trait TwoCertificationsTrait
{
    use AttemptFactoryTrait;
    use QuestionFactoryTrait;

    /**
     * @return array<string, array{questions: list<Question>, attempt: Attempt}> by certification value
     */
    private function seedTwoCertifications(EntityManagerInterface $entityManager, int $perDomain = 1, ?User $user = null): array
    {
        $result = [];

        foreach (Certification::cases() as $certification) {
            $questions = $this->seedCertificationQuestions($entityManager, $certification, $perDomain);
            $isRight = (Certification::ClaudeArchitect === $certification);
            $answers = array_map(static fn (Question $question): array => [$question, [$question->getAnswers()[$isRight ? 0 : 1]['key']]], $questions);
            $attempt = $this->storeAttempt($entityManager, $answers, user: $user);
            $result[$certification->value] = ['questions' => $questions, 'attempt' => $attempt];
        }

        return $result;
    }

    /**
     * @return list<Question>
     */
    private function seedCertificationQuestions(EntityManagerInterface $entityManager, Certification $certification, int $perDomain): array
    {
        $result = [];

        foreach (ExamTopic::of($certification) as $topic) {
            for ($index = 1; $perDomain >= $index; ++$index) {
                $question = $this->makeQuestion("two-{$topic->value}-{$index}", examTopic: $topic);
                $entityManager->persist($question);
                $result[] = $question;
            }
        }

        $entityManager->flush();

        return $result;
    }
}
