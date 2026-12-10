<?php

declare(strict_types=1);

namespace App\Roadmap;

use App\Enum\StageKind;

/**
 * Holds one stage of a roadmap: its linked items, or no item for the practice stage.
 */
final readonly class RoadmapStage
{
    /**
     * Takes the checked values of the roadmap file; an optional stage does not count in the overall progress.
     *
     * @param string $key
     * @param string $title
     * @param StageKind $kind
     * @param bool $isOptional
     * @param list<RoadmapItem> $items
     */
    public function __construct(
        public string $key,
        public string $title,
        public StageKind $kind,
        public bool $isOptional,
        public array $items,
    ) {
    }

    /**
     * Tells whether the stage shows the practice rows of the app in place of items.
     *
     * @return bool
     */
    public function isPractice(): bool
    {
        return (StageKind::Practice === $this->kind);
    }

    /**
     * Returns the keys of the stage's items, in file order.
     *
     * @return list<string>
     */
    public function itemKeys(): array
    {
        return array_column($this->items, 'key');
    }

    /**
     * Returns the links of its items.
     *
     * @return list<string>
     */
    public function itemUrls(): array
    {
        return array_column($this->items, 'url');
    }

    /**
     * Returns the sum of the durations that the items state.
     *
     * @return int
     */
    public function totalMinutes(): int
    {
        $result = 0;

        foreach ($this->items as $item) {
            $result += $item->minutes ?? 0;
        }

        return $result;
    }

    /**
     * Returns the number of items that state no duration.
     *
     * @return int
     */
    public function untimedCount(): int
    {
        $result = 0;

        foreach ($this->items as $item) {
            $result += (null === $item->minutes) ? 1 : 0;
        }

        return $result;
    }
}
