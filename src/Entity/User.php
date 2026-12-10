<?php

declare(strict_types=1);

namespace App\Entity;

use App\Account\AccountRules;
use App\Enum\Certification;
use App\Repository\UserRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Override;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Stores one account: a lower-case user name, the password hash, extra roles, the forced password change flag and
 * the certification the account trains for.
 */
#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'app_user')]
#[ORM\UniqueConstraint(name: 'uniq_app_user_username', columns: ['username'])]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    public const string ROLE_USER = 'ROLE_USER';

    /** Saves and removes the shared fixes, which regrade every user's answers (App\Controller\QuestionController). */
    public const string ROLE_ADMIN = 'ROLE_ADMIN';

    public const int PASSWORD_HASH_LENGTH = 255;

    /** The certification of a new account, and of every row stored before the app had a second one. */
    public const Certification DEFAULT_CERTIFICATION = Certification::ClaudeArchitect;

    /** The session keeps only this checksum of the hash; a changed password still ends the other sessions. */
    private const string SESSION_HASH_ALGORITHM = 'crc32c';

    private const string PASSWORD_PROPERTY = "\0" . self::class . "\0password";

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: AccountRules::USERNAME_MAX_LENGTH)]
    private string $username;

    #[ORM\Column(length: self::PASSWORD_HASH_LENGTH)]
    private string $password;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $roles;

    #[ORM\Column]
    private bool $mustChangePassword;

    #[ORM\Column]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(length: Question::ENUM_LENGTH, enumType: Certification::class, options: ['default' => self::DEFAULT_CERTIFICATION->value])]
    private Certification $certification = self::DEFAULT_CERTIFICATION;

    /**
     * Creates an account with a user name already normalised by AccountRules, a password hash and its extra roles.
     *
     * @param string $username
     * @param string $passwordHash
     * @param bool $mustChangePassword
     * @param DateTimeImmutable $createdAt
     * @param list<string> $roles
     */
    public function __construct(
        string $username,
        string $passwordHash,
        bool $mustChangePassword,
        DateTimeImmutable $createdAt,
        array $roles = [],
    ) {
        $this->username = $username;
        $this->password = $passwordHash;
        $this->mustChangePassword = $mustChangePassword;
        $this->createdAt = $createdAt;
        $this->roles = $roles;
    }

    /**
     * Stores a new password hash and clears the forced change.
     *
     * @param string $passwordHash
     *
     * @return void
     */
    public function changePassword(string $passwordHash): void
    {
        $this->password = $passwordHash;
        $this->mustChangePassword = false;
    }

    /**
     * Stores a rehashed password (a login with an outdated hash); the forced change stays as it was.
     *
     * @param string $passwordHash
     *
     * @return void
     */
    public function upgradePasswordHash(string $passwordHash): void
    {
        $this->password = $passwordHash;
    }

    /**
     * Stores the certification the account trains for from now on.
     *
     * @param Certification $certification
     *
     * @return void
     */
    public function selectCertification(Certification $certification): void
    {
        $this->certification = $certification;
    }

    /**
     * Keeps only a checksum of the password hash in the session, never the hash itself.
     *
     * @return array<mixed>
     */
    public function __serialize(): array
    {
        $result = (array)$this;
        $result[self::PASSWORD_PROPERTY] = hash(self::SESSION_HASH_ALGORITHM, $this->password);

        return $result;
    }

    /**
     * Returns the stored roles plus ROLE_USER, which every account has.
     *
     * @return list<string>
     */
    #[Override]
    public function getRoles(): array
    {
        $roles = $this->roles;
        $roles[] = self::ROLE_USER;

        return array_values(array_unique($roles));
    }

    /**
     * Returns the lower-case user name that the login reads.
     *
     * @return non-empty-string
     */
    #[Override]
    public function getUserIdentifier(): string
    {
        $result = $this->username;
        assert('' !== $result);

        return $result;
    }

    /**
     * Returns the password hash that the login checks.
     *
     * @return string|null
     */
    #[Override]
    public function getPassword(): ?string
    {
        return $this->password;
    }

    /**
     * Returns the row id, or null before the account is stored.
     *
     * @return int|null
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Returns true while the account must change its password before any other page.
     *
     * @return bool
     */
    public function mustChangePassword(): bool
    {
        return $this->mustChangePassword;
    }

    /**
     * Returns the time the account was created.
     *
     * @return DateTimeImmutable
     */
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * Returns the certification the account trains for.
     *
     * @return Certification
     */
    public function getCertification(): Certification
    {
        return $this->certification;
    }
}
