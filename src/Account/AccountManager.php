<?php

declare(strict_types=1);

namespace App\Account;

use App\Entity\User;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use SensitiveParameter;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Creates accounts and changes passwords; each change is one flush. The callers check the forms first.
 */
final readonly class AccountManager
{
    /**
     * Takes the entity manager, the password hasher and the clock.
     *
     * @param EntityManagerInterface $entityManager
     * @param UserPasswordHasherInterface $passwordHasher
     * @param ClockInterface $clock
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private UserPasswordHasherInterface $passwordHasher,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Stores a new account with ROLE_USER only and no forced password change; returns null when another sign-up
     * stored the same name after the form check (the unique index refused it; the entity manager is then closed).
     *
     * @param string $username the normalised user name
     * @param string $password
     *
     * @return User|null
     */
    public function register(string $username, #[SensitiveParameter] string $password): ?User
    {
        $now = $this->clock->now();
        $result = new User($username, '', mustChangePassword: false, createdAt: $now);
        $hash = $this->passwordHasher->hashPassword($result, $password);
        $result->changePassword($hash);
        $this->entityManager->persist($result);

        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            $result = null;
        }

        return $result;
    }

    /**
     * Stores the hash of the new password and clears the forced change.
     *
     * @param User $user
     * @param string $password
     *
     * @return void
     */
    public function changePassword(User $user, #[SensitiveParameter] string $password): void
    {
        $hash = $this->passwordHasher->hashPassword($user, $password);
        $user->changePassword($hash);
        $this->entityManager->flush();
    }
}
