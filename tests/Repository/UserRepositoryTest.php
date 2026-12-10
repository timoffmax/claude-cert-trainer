<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\UserFactoryTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class UserRepositoryTest extends KernelTestCase
{
    use MigratedDatabaseTrait;
    use UserFactoryTrait;

    private EntityManagerInterface $entityManager;

    private UserRepository $repository;

    protected function setUp(): void
    {
        $kernel = self::bootKernel();
        $this->resetDatabase($kernel);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->repository = self::getContainer()->get(UserRepository::class);
    }

    public function testLoadsTheUserNameInAnyCase(): void
    {
        $user = $this->testUser($this->entityManager);

        self::assertSame($user, $this->repository->loadUserByIdentifier(' TeSTer '));
        self::assertNull($this->repository->loadUserByIdentifier('someone'));
    }

    public function testStoresARehashedPassword(): void
    {
        $user = $this->testUser($this->entityManager, mustChangePassword: true);

        $this->repository->upgradePassword($user, 'rehashed');
        $this->repository->upgradePassword(new InMemoryUser('other', 'hash'), 'ignored');

        $this->entityManager->clear();
        $stored = $this->repository->findByUsername(self::TEST_USERNAME);
        self::assertInstanceOf(User::class, $stored);
        self::assertSame('rehashed', $stored->getPassword());
        self::assertTrue($stored->mustChangePassword());
    }
}
