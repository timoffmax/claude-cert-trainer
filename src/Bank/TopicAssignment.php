<?php

declare(strict_types=1);

namespace App\Bank;

use App\Enum\ExamTopic;
use App\Enum\Relevance;

/**
 * Holds the exam topic and the relevance that a bank category maps to.
 */
final readonly class TopicAssignment
{
    /**
     * Takes the mapped topic and relevance.
     *
     * @param ExamTopic $topic
     * @param Relevance $relevance
     */
    public function __construct(
        public ExamTopic $topic,
        public Relevance $relevance,
    ) {
    }
}
