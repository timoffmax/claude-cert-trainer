<?php

declare(strict_types=1);

namespace App\Quiz;

use App\Check\CheckView;
use App\Enum\ExamTopic;
use App\Enum\FixStatus;

/**
 * Holds what a question, feedback or review page shows of one item.
 */
final readonly class ItemView
{
    /**
     * Takes the shown values; the verdict, doc link, help, explanation, answer check and fix stay empty while answers
     * are hidden.
     *
     * @param int $position
     * @param string $text
     * @param ExamTopic $topic
     * @param list<ShownAnswer> $answers
     * @param bool $isFlagged
     * @param bool $revealsAnswers
     * @param Verdict $verdict
     * @param bool $wasScored
     * @param string|null $docUrl
     * @param string|null $help
     * @param FixStatus|null $fixStatus
     * @param string|null $fixNote
     * @param list<TextBlock> $textBlocks the text as prose and code blocks
     * @param list<list<TextSegment>> $explanation the bank's explanation paragraphs
     * @param bool $isOriginalExplanation true when the owner's fix replaced the answers the explanation explains
     * @param CheckView|null $check the question's answer check
     * @param int|null $questionId the id for the link to the question page; null while that page must stay hidden
     */
    public function __construct(
        public int $position,
        public string $text,
        public ExamTopic $topic,
        public array $answers,
        public bool $isFlagged,
        public bool $revealsAnswers,
        public Verdict $verdict,
        public bool $wasScored,
        public ?string $docUrl,
        public ?string $help,
        public ?FixStatus $fixStatus,
        public ?string $fixNote,
        public array $textBlocks,
        public array $explanation = [],
        public bool $isOriginalExplanation = false,
        public ?CheckView $check = null,
        public ?int $questionId = null,
    ) {
    }
}
