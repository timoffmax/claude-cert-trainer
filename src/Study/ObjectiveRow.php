<?php

declare(strict_types=1);

namespace App\Study;

use App\Enum\ExamTopic;
use App\Stats\Accuracy;

/**
 * Holds one category of the selected certification (a task statement or an objective): its askable questions, the
 * user's coverage and accuracy on them, and the documentation links they cite.
 */
final readonly class ObjectiveRow
{
    /**
     * Takes the row's values.
     *
     * @param ExamTopic $topic
     * @param string $name the category name of the bank, for example "2.3 Batch processing"
     * @param int $questionCount the live questions an answer can count for (no fix, or a current override)
     * @param int $seenCount those of them with a scored answer of a closed attempt
     * @param Accuracy $accuracy the user's scored answers in the category
     * @param list<DocLinkCount> $docLinks most cited first
     */
    public function __construct(
        public ExamTopic $topic,
        public string $name,
        public int $questionCount,
        public int $seenCount,
        public Accuracy $accuracy,
        public array $docLinks,
    ) {
    }

    /**
     * Returns the share of the questions with a scored answer, or null without questions.
     *
     * @return int|null
     */
    public function coveragePercent(): ?int
    {
        $coverage = new Accuracy($this->questionCount, $this->seenCount);

        return $coverage->percent();
    }
}
