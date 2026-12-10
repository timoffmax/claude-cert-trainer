<?php

declare(strict_types=1);

namespace App\Roadmap;

use App\Enum\Certification;

/**
 * Holds the study path of one certification: its stages in the order of the roadmap file.
 */
final readonly class Roadmap
{
    /**
     * Takes the certification and its checked stages.
     *
     * @param Certification $certification
     * @param list<RoadmapStage> $stages
     */
    public function __construct(
        public Certification $certification,
        public array $stages,
    ) {
    }

    /**
     * Returns the keys of every item, in file order.
     *
     * @return list<string>
     */
    public function itemKeys(): array
    {
        $result = [];

        foreach ($this->stages as $stage) {
            $stageKeys = $stage->itemKeys();
            $result = [...$result, ...$stageKeys];
        }

        return $result;
    }

    /**
     * Tells whether an item of the roadmap has the key.
     *
     * @param string $itemKey
     *
     * @return bool
     */
    public function hasItem(string $itemKey): bool
    {
        $stage = $this->stageOf($itemKey);

        return (null !== $stage);
    }

    /**
     * Returns the stage that holds the item, or null for an unknown key.
     *
     * @param string $itemKey
     *
     * @return RoadmapStage|null
     */
    public function stageOf(string $itemKey): ?RoadmapStage
    {
        $result = null;

        foreach ($this->stages as $stage) {
            $stageKeys = $stage->itemKeys();
            $isHere = in_array($itemKey, $stageKeys, strict: true);
            $result = ((null === $result) && $isHere) ? $stage : $result;
        }

        return $result;
    }

    /**
     * Returns the stages with items that count in the overall progress: every one that is not optional.
     *
     * @return list<RoadmapStage>
     */
    public function requiredStages(): array
    {
        $result = [];

        foreach ($this->stages as $stage) {
            if ((false === $stage->isOptional) && (false === $stage->isPractice())) {
                $result[] = $stage;
            }
        }

        return $result;
    }

    /**
     * Returns the number of items that count in the overall progress.
     *
     * @return int
     */
    public function requiredCount(): int
    {
        $result = 0;
        $stages = $this->requiredStages();

        foreach ($stages as $stage) {
            $result += count($stage->items);
        }

        return $result;
    }
}
