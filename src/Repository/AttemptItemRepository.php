<?php

declare(strict_types=1);

namespace App\Repository;

use App\Doctrine\DbValue;
use App\Entity\AttemptItem;
use App\Entity\Question;
use App\Entity\User;
use App\Enum\AttemptStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

/**
 * Loads AttemptItem rows.
 *
 * @extends ServiceEntityRepository<AttemptItem>
 */
final class AttemptItemRepository extends ServiceEntityRepository
{
    private const string ANSWERED_COUNT_SQL = 'SELECT COUNT(*) FROM attempt_item i JOIN attempt a ON a.id = i.attempt_id WHERE i.question_id = :questionId AND a.user_id = :userId AND i.answered_at IS NOT NULL';

    private const string SEEN_SQL = 'SELECT DISTINCT i.question_id FROM attempt_item i JOIN attempt a ON a.id = i.attempt_id WHERE a.user_id = :userId AND a.status <> :abandoned AND i.answered_at IS NOT NULL ORDER BY i.question_id';

    /**
     * Binds the repository to its entity.
     *
     * @param ManagerRegistry $registry
     */
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AttemptItem::class);
    }

    /**
     * Returns the ids of every question that holds an answer in an attempt of the user that is not abandoned, an open
     * one too (the stats count only finished or expired attempts); a picked but unanswered item is unseen.
     *
     * @param User $user
     *
     * @return list<int>
     */
    public function findSeenQuestionIds(User $user): array
    {
        $connection = $this->getEntityManager()->getConnection();
        $userId = $user->getId();
        $parameters = ['userId' => $userId, 'abandoned' => AttemptStatus::Abandoned->value];
        $ids = $connection->fetchFirstColumn(self::SEEN_SQL, $parameters);
        $toInt = DbValue::toInt(...);

        return array_map($toInt, $ids);
    }

    /**
     * Returns every item of the question, in the attempts of all users, oldest first (a fix regrades them all).
     *
     * @param Question $question
     *
     * @return list<AttemptItem>
     */
    public function findByQuestion(Question $question): array
    {
        // @phpstan-ignore argument.type (phpstan-doctrine's repository stub predates SortDirection, which the ORM's findBy/findOneBy accept)
        return $this->findBy(['question' => $question], ['id' => SortDirection::Ascending]);
    }

    /**
     * Counts the user's items of the question that hold an answer.
     *
     * @param Question $question
     * @param User $user
     *
     * @return int
     */
    public function countAnsweredByQuestion(Question $question, User $user): int
    {
        $connection = $this->getEntityManager()->getConnection();
        $questionId = $question->getId();
        $userId = $user->getId();
        $count = $connection->fetchOne(self::ANSWERED_COUNT_SQL, ['questionId' => $questionId, 'userId' => $userId]);

        return DbValue::toInt($count);
    }
}
