<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Question;
use App\Entity\QuestionCheck;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Loads QuestionCheck rows.
 *
 * @extends ServiceEntityRepository<QuestionCheck>
 */
final class QuestionCheckRepository extends ServiceEntityRepository
{
    private const string QUESTION = 'question';

    /**
     * Binds the repository to its entity.
     *
     * @param ManagerRegistry $registry
     */
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, QuestionCheck::class);
    }

    /**
     * Returns the checks of the given questions, keyed by question id.
     *
     * @param list<int> $questionIds
     *
     * @return array<int, QuestionCheck>
     */
    public function findByQuestionIds(array $questionIds): array
    {
        $result = [];
        $checks = [];

        if ([] !== $questionIds) {
            $checks = $this->findBy([self::QUESTION => $questionIds]);
        }

        foreach ($checks as $check) {
            $questionId = (int)$check->getQuestion()->getId();
            $result[$questionId] = $check;
        }

        return $result;
    }

    /**
     * Returns the check of the question, or null when it has none.
     *
     * @param Question $question
     *
     * @return QuestionCheck|null
     */
    public function findOneByQuestion(Question $question): ?QuestionCheck
    {
        return $this->findOneBy([self::QUESTION => $question]);
    }
}
