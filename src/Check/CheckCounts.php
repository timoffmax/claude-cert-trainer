<?php

declare(strict_types=1);

namespace App\Check;

/**
 * Holds how a pack's answer checks met its imported questions: attached, outdated (of those), without a question and
 * with a suggested key the question lacks.
 */
final readonly class CheckCounts
{
    /**
     * Takes the counts.
     *
     * @param int $attachedCount checks of an imported question
     * @param int $staleCount attached checks made for another content hash of their question
     * @param int $unmatchedCount checks whose key no imported question has
     * @param int $unknownKeyCount current checks that suggest an answer key their question lacks (not attached)
     */
    public function __construct(
        public int $attachedCount,
        public int $staleCount,
        public int $unmatchedCount,
        public int $unknownKeyCount,
    ) {
    }
}
