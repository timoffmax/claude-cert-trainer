<?php

declare(strict_types=1);

namespace App\Repository;

use App\Account\AccountRules;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Override;
use Symfony\Bridge\Doctrine\Security\User\UserLoaderInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;

/**
 * Loads User rows by user name, case-insensitively, for the login and the registration; stores rehashed passwords.
 *
 * @extends ServiceEntityRepository<User>
 */
final class UserRepository extends ServiceEntityRepository implements UserLoaderInterface, PasswordUpgraderInterface
{
    /**
     * Binds the repository to its entity and takes the account rules for the name form.
     *
     * @param ManagerRegistry $registry
     * @param AccountRules $accountRules
     */
    public function __construct(ManagerRegistry $registry, private readonly AccountRules $accountRules)
    {
        parent::__construct($registry, User::class);
    }

    /**
     * Returns the account of the user name in any case, or null; the entity user provider calls it.
     *
     * @param string $identifier
     *
     * @return User|null
     */
    #[Override]
    public function loadUserByIdentifier(string $identifier): ?User
    {
        return $this->findByUsername($identifier);
    }

    /**
     * Returns the account of the user name in any case, or null.
     *
     * @param string $username
     *
     * @return User|null
     */
    public function findByUsername(string $username): ?User
    {
        $normalized = $this->accountRules->normalizeUsername($username);

        return $this->findOneBy(['username' => $normalized]);
    }

    /**
     * Stores the new hash of a login with an outdated hash (the "auto" hasher's rehash).
     *
     * @param PasswordAuthenticatedUserInterface $user
     * @param string $newHashedPassword
     *
     * @return void
     */
    #[Override]
    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if ($user instanceof User) {
            $user->upgradePasswordHash($newHashedPassword);
            $this->getEntityManager()->flush();
        }
    }
}
