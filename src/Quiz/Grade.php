<?php

declare(strict_types=1);

namespace App\Quiz;

/**
 * Holds the scorer's verdict on one item: correct or not (null when ungraded), scored or not, and the keys it used.
 */
final readonly class Grade
{
    /**
     * Takes the verdict and the correct keys it was graded against.
     *
     * @param bool|null $isCorrect
     * @param bool $wasScored
     * @param list<string> $correctKeys
     */
    public function __construct(
        public ?bool $isCorrect,
        public bool $wasScored,
        public array $correctKeys,
    ) {
    }
}
