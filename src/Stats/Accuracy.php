<?php

declare(strict_types=1);

namespace App\Stats;

/**
 * Holds a count of scored items and the correct ones among them.
 */
final readonly class Accuracy
{
    private const int PERCENT = 100;

    /**
     * Takes the totals.
     *
     * @param int $total
     * @param int $correct
     */
    public function __construct(
        public int $total = 0,
        public int $correct = 0,
    ) {
    }

    /**
     * Returns the sum of both counts.
     *
     * @param Accuracy $other
     *
     * @return self
     */
    public function add(self $other): self
    {
        $total = $this->total + $other->total;
        $correct = $this->correct + $other->correct;

        return new self($total, $correct);
    }

    /**
     * Returns the share of correct items, rounded down as the attempt scores are, or null without items.
     *
     * @return int|null
     */
    public function percent(): ?int
    {
        $result = null;

        if (0 < $this->total) {
            $result = intdiv($this->correct * self::PERCENT, $this->total);
        }

        return $result;
    }
}
