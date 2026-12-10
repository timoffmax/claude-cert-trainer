<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\Certification;
use App\Repository\RoadmapTickRepository;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Stores that one user marked one item of a certification's roadmap as done; no row means not done.
 */
#[ORM\Entity(repositoryClass: RoadmapTickRepository::class)]
#[ORM\Table(name: 'roadmap_tick')]
#[ORM\UniqueConstraint(name: 'uniq_roadmap_tick', columns: ['user_id', 'certification', 'item_key'])]
#[ORM\Index(name: 'idx_roadmap_tick_user', columns: ['user_id'])]
class RoadmapTick
{
    /** The longest key of a roadmap item. */
    public const int ITEM_KEY_LENGTH = 64;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private User $user;

    #[ORM\Column(length: Question::ENUM_LENGTH, enumType: Certification::class)]
    private Certification $certification;

    #[ORM\Column(length: self::ITEM_KEY_LENGTH)]
    private string $itemKey;

    #[ORM\Column]
    private DateTimeImmutable $doneAt;

    /**
     * Creates the mark of the user for one item of the certification's roadmap.
     *
     * @param User $user
     * @param Certification $certification
     * @param string $itemKey
     * @param DateTimeImmutable $doneAt
     */
    public function __construct(User $user, Certification $certification, string $itemKey, DateTimeImmutable $doneAt)
    {
        $this->user = $user;
        $this->certification = $certification;
        $this->itemKey = $itemKey;
        $this->doneAt = $doneAt;
    }

    /**
     * @return int|null
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Returns the user who marked the item.
     *
     * @return User
     */
    public function getUser(): User
    {
        return $this->user;
    }

    /**
     * @return Certification
     */
    public function getCertification(): Certification
    {
        return $this->certification;
    }

    /**
     * Returns the key of the roadmap item, as its roadmap file names it.
     *
     * @return string
     */
    public function getItemKey(): string
    {
        return $this->itemKey;
    }

    /**
     * @return DateTimeImmutable
     */
    public function getDoneAt(): DateTimeImmutable
    {
        return $this->doneAt;
    }
}
