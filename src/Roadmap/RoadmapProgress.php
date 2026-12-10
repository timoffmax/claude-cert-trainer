<?php

declare(strict_types=1);

namespace App\Roadmap;

/**
 * Holds the item keys one user marked as done in one roadmap; a stored key that the roadmap no longer has counts
 * nowhere.
 */
final readonly class RoadmapProgress
{
    /**
     * Takes the stored keys of the user.
     *
     * @param list<string> $doneKeys
     */
    public function __construct(
        private array $doneKeys,
    ) {
    }

    /**
     * Tells whether the user marked the item as done.
     *
     * @param string $itemKey
     *
     * @return bool
     */
    public function isDone(string $itemKey): bool
    {
        return in_array($itemKey, $this->doneKeys, strict: true);
    }

    /**
     * Returns the number of the stage's items that are done.
     *
     * @param RoadmapStage $stage
     *
     * @return int
     */
    public function doneCount(RoadmapStage $stage): int
    {
        $stageKeys = $stage->itemKeys();
        $doneKeys = array_intersect($stageKeys, $this->doneKeys);

        return count($doneKeys);
    }

    /**
     * Returns the number of done items over the roadmap's stages that are not optional.
     *
     * @param Roadmap $roadmap
     *
     * @return int
     */
    public function requiredDoneCount(Roadmap $roadmap): int
    {
        $result = 0;
        $stages = $roadmap->requiredStages();

        foreach ($stages as $stage) {
            $result += $this->doneCount($stage);
        }

        return $result;
    }
}
