<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\QuestionFix;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

/**
 * Loads QuestionFix rows.
 *
 * @extends ServiceEntityRepository<QuestionFix>
 */
final class QuestionFixRepository extends ServiceEntityRepository
{
    private const string ALIAS = 'f';

    private const string QUESTION_ALIAS = 'q';

    private const string QUESTION_JOIN = 'f.question';

    private const string STALE = 'f.basedOnHash <> q.contentHash';

    private const string NEEDS_REVIEW = self::STALE . ' OR q.retiredAt IS NOT NULL';

    private const string BY_STABLE_KEY = 'q.stableKey';

    private const string BY_UPDATED_AT = 'f.updatedAt';

    /**
     * Binds the repository to its entity.
     *
     * @param ManagerRegistry $registry
     */
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, QuestionFix::class);
    }

    /**
     * Returns the fixes of the given questions, keyed by question id.
     *
     * @param list<int> $questionIds
     *
     * @return array<int, QuestionFix>
     */
    public function findByQuestionIds(array $questionIds): array
    {
        $result = [];
        $fixes = [];

        if ([] !== $questionIds) {
            $fixes = $this->findBy(['question' => $questionIds]);
        }

        foreach ($fixes as $fix) {
            $questionId = (int)$fix->getQuestion()->getId();
            $result[$questionId] = $fix;
        }

        return $result;
    }

    /**
     * Returns every fix with its question, ordered by the question's stable key.
     *
     * @return list<QuestionFix>
     */
    public function findAllByStableKey(): array
    {
        $builder = $this->withQuestion();
        $builder->orderBy(self::BY_STABLE_KEY, SortDirection::Ascending);

        return $builder->getQuery()->getResult();
    }

    /**
     * Returns the stale fixes (the question changed after the owner saved the fix), newest first.
     *
     * @return list<QuestionFix>
     */
    public function findStale(): array
    {
        $builder = $this->withQuestion();
        $builder->andWhere(self::STALE);
        $builder->orderBy(self::BY_UPDATED_AT, SortDirection::Descending);

        return $builder->getQuery()->getResult();
    }

    /**
     * Returns the fixes the owner must look at again, newest first: stale ones, and those of a retired question (an
     * edited text gets a new key, so the fix must move to the new question).
     *
     * @return list<QuestionFix>
     */
    public function findNeedsReview(): array
    {
        $builder = $this->withQuestion();
        $builder->andWhere(self::NEEDS_REVIEW);
        $builder->orderBy(self::BY_UPDATED_AT, SortDirection::Descending);

        return $builder->getQuery()->getResult();
    }

    /**
     * Starts a query over the fixes that also loads their questions.
     *
     * @return QueryBuilder
     */
    private function withQuestion(): QueryBuilder
    {
        $builder = $this->createQueryBuilder(self::ALIAS);
        $builder->addSelect(self::QUESTION_ALIAS);
        $builder->innerJoin(self::QUESTION_JOIN, self::QUESTION_ALIAS);

        return $builder;
    }
}
