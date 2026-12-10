<?php

declare(strict_types=1);

namespace App\Quiz;

use App\Enum\Certification;

/**
 * Holds one pick: the certification, the pool, the wanted length, the domain-weight and unseen-first rules, and the seed.
 */
final readonly class PickRequest
{
    /**
     * Takes the pick input; the seed makes the pick repeatable.
     *
     * @param Certification $certification the exam whose domains and weights a weighted pick follows
     * @param list<PickCandidate> $candidates
     * @param int $length
     * @param bool $isWeighted each exam domain gets its share of the places, by its weight
     * @param bool $prefersUnseen
     * @param list<int> $seenQuestionIds
     * @param int $seed
     */
    public function __construct(
        public Certification $certification,
        public array $candidates,
        public int $length,
        public bool $isWeighted,
        public bool $prefersUnseen,
        public array $seenQuestionIds,
        public int $seed,
    ) {
    }
}
