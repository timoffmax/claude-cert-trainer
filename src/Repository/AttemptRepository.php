<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Attempt;
use App\Entity\User;
use App\Enum\AttemptMode;
use App\Enum\AttemptStatus;
use App\Enum\Certification;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

/**
 * Loads the Attempt rows of one user; no method returns another user's attempt.
 *
 * @extends ServiceEntityRepository<Attempt>
 */
final class AttemptRepository extends ServiceEntityRepository
{
    /**
     * Binds the repository to its entity.
     *
     * @param ManagerRegistry $registry
     */
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Attempt::class);
    }

    /**
     * Returns the user's attempt of the id, or null when there is none or it belongs to another user.
     *
     * @param int $id
     * @param User $user
     *
     * @return Attempt|null
     */
    public function findOwned(int $id, User $user): ?Attempt
    {
        return $this->findOneBy(['id' => $id, 'user' => $user]);
    }

    /**
     * Returns every active attempt of the user; a start closes them all first.
     *
     * @param User $user
     *
     * @return list<Attempt>
     */
    public function findActive(User $user): array
    {
        // @phpstan-ignore argument.type (phpstan-doctrine's repository stub predates SortDirection, which the ORM's findBy/findOneBy accept)
        return $this->findBy(['user' => $user, 'status' => AttemptStatus::Active], ['id' => SortDirection::Ascending]);
    }

    /**
     * Returns the user's newest active attempt, or null when none is open.
     *
     * @param User $user
     *
     * @return Attempt|null
     */
    public function findNewestActive(User $user): ?Attempt
    {
        // @phpstan-ignore argument.type (phpstan-doctrine's repository stub predates SortDirection, which the ORM's findBy/findOneBy accept)
        return $this->findOneBy(['user' => $user, 'status' => AttemptStatus::Active], ['id' => SortDirection::Descending]);
    }

    /**
     * Returns the user's newest attempt of the certification in one of the given modes, or null when there is none.
     *
     * @param User $user
     * @param Certification $certification
     * @param list<AttemptMode> $modes
     *
     * @return Attempt|null
     */
    public function findNewestOfModes(User $user, Certification $certification, array $modes): ?Attempt
    {
        $criteria = ['user' => $user, 'certification' => $certification, 'mode' => $modes];

        // @phpstan-ignore argument.type (phpstan-doctrine's repository stub predates SortDirection, which the ORM's findBy/findOneBy accept)
        return $this->findOneBy($criteria, ['id' => SortDirection::Descending]);
    }

    /**
     * Returns every attempt of the user for the certification, newest first.
     *
     * @param User $user
     * @param Certification $certification
     *
     * @return list<Attempt>
     */
    public function findNewestFirst(User $user, Certification $certification): array
    {
        $criteria = ['user' => $user, 'certification' => $certification];

        // @phpstan-ignore argument.type (phpstan-doctrine's repository stub predates SortDirection, which the ORM's findBy/findOneBy accept)
        return $this->findBy($criteria, ['id' => SortDirection::Descending]);
    }
}
