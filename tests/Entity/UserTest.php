<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\User;
use App\Enum\Certification;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class UserTest extends TestCase
{
    private const string HASH = '$2y$04$abcdefghijklmnopqrstuuJw9zN3F8mJ0Ee7XlYlQ9cVbFh7sS1rW';

    public function testEveryAccountHasRoleUser(): void
    {
        $user = $this->user(mustChange: false);

        self::assertSame([User::ROLE_USER], $user->getRoles());
        self::assertSame('alice', $user->getUserIdentifier());
        self::assertSame(self::HASH, $user->getPassword());
    }

    public function testChangedPasswordClearsTheForcedChange(): void
    {
        $user = $this->user(mustChange: true);

        $user->changePassword('new-hash');

        self::assertSame('new-hash', $user->getPassword());
        self::assertFalse($user->mustChangePassword());
    }

    public function testRehashKeepsTheForcedChange(): void
    {
        $user = $this->user(mustChange: true);

        $user->upgradePasswordHash('rehashed');

        self::assertSame('rehashed', $user->getPassword());
        self::assertTrue($user->mustChangePassword());
    }

    public function testSessionCopyHoldsOnlyAChecksumOfTheHash(): void
    {
        $serialized = serialize($this->user(mustChange: false));

        self::assertStringNotContainsString(self::HASH, $serialized);
        $copy = unserialize($serialized);
        self::assertInstanceOf(User::class, $copy);
        self::assertSame(hash('crc32c', self::HASH), $copy->getPassword());
        self::assertSame('alice', $copy->getUserIdentifier());
        self::assertSame('2026-12-08 09:00:00', $copy->getCreatedAt()->format('Y-m-d H:i:s'));
    }

    public function testANewAccountTrainsForTheFirstCertification(): void
    {
        $user = $this->user(mustChange: false);

        self::assertSame(Certification::ClaudeArchitect, $user->getCertification());
    }

    public function testASelectedCertificationStaysInTheSessionCopy(): void
    {
        $user = $this->user(mustChange: false);

        $user->selectCertification(Certification::ClaudeDeveloper);

        self::assertSame(Certification::ClaudeDeveloper, $user->getCertification());
        $copy = unserialize(serialize($user));
        self::assertInstanceOf(User::class, $copy);
        self::assertSame(Certification::ClaudeDeveloper, $copy->getCertification());
    }

    private function user(bool $mustChange): User
    {
        return new User('alice', self::HASH, $mustChange, new DateTimeImmutable('2026-12-08 09:00:00'));
    }
}
