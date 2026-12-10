<?php

declare(strict_types=1);

namespace App\Stats;

/**
 * Holds everything the stats page shows.
 */
final readonly class StatsReport
{
    /**
     * Takes the parts of the page.
     *
     * @param list<TopicStats> $topics every exam topic, in exam order
     * @param list<string> $weeks the grid's ISO weeks, oldest first
     * @param list<ExamScore> $examScores oldest first
     * @param list<GroupStats> $banks each bank with its categories
     * @param list<GroupStats> $answerKinds single-answer and multi-answer questions
     * @param Accuracy $overall
     */
    public function __construct(
        public array $topics,
        public array $weeks,
        public array $examScores,
        public array $banks,
        public array $answerKinds,
        public Accuracy $overall,
    ) {
    }
}
