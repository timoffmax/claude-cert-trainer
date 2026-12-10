<?php

declare(strict_types=1);

namespace App\Stats;

/**
 * Holds the accuracy of one named group (a bank, a category, an answer kind) and its subgroups.
 */
final readonly class GroupStats
{
    /**
     * Takes the group's name, accuracy and subgroups.
     *
     * @param string $label
     * @param Accuracy $accuracy
     * @param list<GroupStats> $children
     */
    public function __construct(
        public string $label,
        public Accuracy $accuracy,
        public array $children = [],
    ) {
    }
}
