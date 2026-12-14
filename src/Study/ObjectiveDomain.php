<?php

declare(strict_types=1);

namespace App\Study;

use App\Enum\ExamTopic;

/**
 * Holds one exam domain and its categories for the study page.
 */
final readonly class ObjectiveDomain
{
    /**
     * Takes the domain and its rows.
     *
     * @param ExamTopic $topic
     * @param list<ObjectiveRow> $rows in natural order of their names
     */
    public function __construct(
        public ExamTopic $topic,
        public array $rows,
    ) {
    }
}
