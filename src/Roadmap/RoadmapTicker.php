<?php

declare(strict_types=1);

namespace App\Roadmap;

use App\Entity\User;
use App\Enum\Certification;
use App\Repository\RoadmapTickRepository;
use Psr\Clock\ClockInterface;

/**
 * Marks one roadmap item as done or as not done for one user.
 */
final readonly class RoadmapTicker
{
    /**
     * Takes the repository of the marks and the clock.
     *
     * @param RoadmapTickRepository $tickRepository
     * @param ClockInterface $clock
     */
    public function __construct(
        private RoadmapTickRepository $tickRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Stores the mark of the user's item, or deletes it; doing either twice changes nothing. The caller checks that
     * the roadmap of the certification has the item.
     *
     * @param User $user
     * @param Certification $certification
     * @param string $itemKey
     * @param bool $isDone
     *
     * @return void
     */
    public function tick(User $user, Certification $certification, string $itemKey, bool $isDone): void
    {
        $now = $this->clock->now();

        match ($isDone) {
            true => $this->tickRepository->add($user, $certification, $itemKey, $now),
            false => $this->tickRepository->remove($user, $certification, $itemKey),
        };
    }
}
