<?php

declare(strict_types=1);

namespace App\Bank;

/**
 * Holds what a bank reader returns: the usable questions in file order and how many entries it skipped, and why.
 */
final readonly class ReaderResult
{
    /**
     * Takes the questions and the skip counts.
     *
     * @param list<SourceQuestion> $questions
     * @param int $outOfScopeCount entries the bank itself marks out of scope
     * @param int $invalidCount entries with no answer or no correct answer, or of a domain the pack may not hold
     */
    public function __construct(
        public array $questions,
        public int $outOfScopeCount,
        public int $invalidCount,
    ) {
    }

    /**
     * Returns both results in one, this one's questions first.
     *
     * @param ReaderResult $other
     *
     * @return self
     */
    public function merge(self $other): self
    {
        $questions = array_merge($this->questions, $other->questions);
        $outOfScopeCount = $this->outOfScopeCount + $other->outOfScopeCount;
        $invalidCount = $this->invalidCount + $other->invalidCount;

        return new self($questions, $outOfScopeCount, $invalidCount);
    }
}
