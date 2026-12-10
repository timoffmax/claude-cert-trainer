<?php

declare(strict_types=1);

namespace App\Quiz;

use App\Entity\Attempt;

/**
 * Holds what the step before the finish of an exam run shows: the answered count and the positions still to check.
 */
final readonly class ExamSummary
{
    /**
     * Takes the counts and the positions.
     *
     * @param int $answeredCount
     * @param list<int> $unansweredPositions
     * @param list<int> $flaggedPositions
     */
    public function __construct(
        public int $answeredCount,
        public array $unansweredPositions,
        public array $flaggedPositions,
    ) {
    }

    /**
     * Reads the summary from the attempt's items, in the order of their positions.
     *
     * @param Attempt $attempt
     *
     * @return self
     */
    public static function of(Attempt $attempt): self
    {
        $answeredCount = 0;
        $unansweredPositions = [];
        $flaggedPositions = [];
        $items = $attempt->getItems();

        foreach ($items as $item) {
            $position = $item->getPosition();

            if ($item->isAnswered()) {
                ++$answeredCount;
            }

            if (false === $item->isAnswered()) {
                $unansweredPositions[] = $position;
            }

            if ($item->isFlagged()) {
                $flaggedPositions[] = $position;
            }
        }

        sort($unansweredPositions);
        sort($flaggedPositions);

        return new self($answeredCount, $unansweredPositions, $flaggedPositions);
    }
}
