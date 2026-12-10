<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\RoadmapTick;
use App\Entity\User;
use App\Enum\Certification;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Loads and writes the roadmap marks of one user; every query takes the user and the certification.
 *
 * @extends ServiceEntityRepository<RoadmapTick>
 */
final class RoadmapTickRepository extends ServiceEntityRepository
{
    private const string TABLE = 'roadmap_tick';

    private const string COLUMN_USER = 'user_id';

    private const string COLUMN_CERTIFICATION = 'certification';

    private const string COLUMN_ITEM_KEY = 'item_key';

    private const string COLUMN_DONE_AT = 'done_at';

    private const string DONE_KEYS_SQL = 'SELECT item_key FROM roadmap_tick WHERE user_id = :user AND certification = :certification ORDER BY id';

    /**
     * Binds the repository to its entity.
     *
     * @param ManagerRegistry $registry
     */
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RoadmapTick::class);
    }

    /**
     * Returns the item keys the user marked as done in the roadmap of the certification, oldest mark first.
     *
     * @param User $user
     * @param Certification $certification
     *
     * @return list<string>
     */
    public function findDoneKeys(User $user, Certification $certification): array
    {
        $result = [];
        $connection = $this->getEntityManager()->getConnection();
        $params = ['user' => $user->getId(), 'certification' => $certification->value];
        $keys = $connection->fetchFirstColumn(self::DONE_KEYS_SQL, $params);

        foreach ($keys as $key) {
            if (true === is_string($key)) {
                $result[] = $key;
            }
        }

        return $result;
    }

    /**
     * Stores the user's mark of the item; a mark that is already stored stays as it is.
     *
     * @param User $user
     * @param Certification $certification
     * @param string $itemKey
     * @param DateTimeImmutable $doneAt
     *
     * @return void
     */
    public function add(User $user, Certification $certification, string $itemKey, DateTimeImmutable $doneAt): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $row = $this->criteria($user, $certification, $itemKey);
        $row[self::COLUMN_DONE_AT] = $doneAt;

        try {
            $connection->insert(self::TABLE, $row, [self::COLUMN_DONE_AT => Types::DATETIME_IMMUTABLE]);
        } catch (UniqueConstraintViolationException) {
            // The unique index refused a second mark of the same item: the item is done already.
        }
    }

    /**
     * Deletes the user's mark of the item; no stored mark is no error.
     *
     * @param User $user
     * @param Certification $certification
     * @param string $itemKey
     *
     * @return void
     */
    public function remove(User $user, Certification $certification, string $itemKey): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $criteria = $this->criteria($user, $certification, $itemKey);
        $connection->delete(self::TABLE, $criteria);
    }

    /**
     * Returns the column values that name one mark.
     *
     * @param User $user
     * @param Certification $certification
     * @param string $itemKey
     *
     * @return array<string, mixed>
     */
    private function criteria(User $user, Certification $certification, string $itemKey): array
    {
        return [
            self::COLUMN_USER => $user->getId(),
            self::COLUMN_CERTIFICATION => $certification->value,
            self::COLUMN_ITEM_KEY => $itemKey,
        ];
    }
}
