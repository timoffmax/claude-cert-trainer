<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\User;
use App\Enum\Certification;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

/**
 * Stores test accounts (hashed with the test hasher costs) and logs them in through the login form; resetDatabase()
 * deletes them before each test.
 */
trait UserFactoryTrait
{
    private const string TEST_USERNAME = 'tester';

    private const string TEST_PASSWORD = 'correct horse battery staple';

    private const string LOGIN_BUTTON = 'Log in';

    /**
     * Returns the stored account of the name, or stores a new one with TEST_PASSWORD that trains for the certification.
     *
     * @param list<string> $roles
     */
    private function testUser(
        EntityManagerInterface $entityManager,
        string $username = self::TEST_USERNAME,
        bool $mustChangePassword = false,
        array $roles = [],
        Certification $certification = Certification::ClaudeArchitect,
    ): User {
        $result = $entityManager->getRepository(User::class)->findOneBy(['username' => $username]);

        if (null === $result) {
            $hasher = static::getContainer()->get(PasswordHasherFactoryInterface::class)->getPasswordHasher(User::class);
            $result = new User($username, $hasher->hash(self::TEST_PASSWORD), $mustChangePassword, new DateTimeImmutable('2026-12-08 09:00:00'), $roles);
            $result->selectCertification($certification);
            $entityManager->persist($result);
            $entityManager->flush();
        }

        return $result;
    }

    /**
     * Posts the login form, so that the firewall's form login and its throttling run.
     */
    private function logInWithTheForm(KernelBrowser $client, string $username, string $password = self::TEST_PASSWORD): void
    {
        $client->request('GET', '/login');
        $client->submitForm(self::LOGIN_BUTTON, ['_username' => $username, '_password' => $password]);
    }
}
