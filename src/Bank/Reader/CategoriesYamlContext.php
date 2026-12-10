<?php

declare(strict_types=1);

namespace App\Bank\Reader;

use App\Bank\TopicAssignment;

/**
 * Holds what every question of one categories YAML file shares: the id prefix and the topic assignment of the file name.
 */
final readonly class CategoriesYamlContext
{
    /**
     * Takes the shared values.
     *
     * @param string $idPrefix
     * @param TopicAssignment $assignment
     */
    public function __construct(
        public string $idPrefix,
        public TopicAssignment $assignment,
    ) {
    }
}
