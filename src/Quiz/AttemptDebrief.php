<?php

declare(strict_types=1);

namespace App\Quiz;

use App\Enum\ExamTopic;
use App\Stats\Accuracy;

/**
 * Sums up a graded attempt from its item views: the count per verdict, the score per topic (worst first) and the
 * questions to retry.
 */
final readonly class AttemptDebrief
{
    private const int ONE = 1;

    /**
     * Takes the counts, the topic scores and the ids of the scored questions that were wrong or unanswered.
     *
     * @param int $correctCount scored and correct
     * @param int $wrongCount scored and wrong or not known
     * @param int $unansweredCount without an answer, scored or not
     * @param int $notScoredCount answered, but left out of the score
     * @param list<DebriefTopic> $topics the topics with a scored item, worst first
     * @param list<int> $mistakeQuestionIds
     */
    public function __construct(
        public int $correctCount,
        public int $wrongCount,
        public int $unansweredCount,
        public int $notScoredCount,
        public array $topics,
        public array $mistakeQuestionIds,
    ) {
    }

    /**
     * Builds the debrief from the item views of one attempt, which must reveal their answers.
     *
     * @param list<ItemView> $items
     *
     * @return self
     */
    public static function fromItems(array $items): self
    {
        $counts = [];
        $accuracies = [];
        $mistakeQuestionIds = [];

        foreach ($items as $item) {
            $bucket = self::bucketOf($item);
            $counts[$bucket->value] = ($counts[$bucket->value] ?? 0) + self::ONE;
            $isMistake = $item->wasScored && $item->verdict->isMistake();

            if ($item->wasScored) {
                $topicValue = $item->topic->value;
                $isCorrect = (Verdict::Correct === $item->verdict);
                $itemAccuracy = new Accuracy(self::ONE, (int)$isCorrect);
                $topicAccuracy = $accuracies[$topicValue] ?? new Accuracy();
                $accuracies[$topicValue] = $topicAccuracy->add($itemAccuracy);
            }

            if ($isMistake && (null !== $item->questionId)) {
                $mistakeQuestionIds[] = $item->questionId;
            }
        }

        $topics = self::worstFirst($accuracies);
        $uniqueQuestionIds = array_values(array_unique($mistakeQuestionIds));

        return new self(
            $counts[Verdict::Correct->value] ?? 0,
            $counts[Verdict::Wrong->value] ?? 0,
            $counts[Verdict::Unanswered->value] ?? 0,
            $counts[Verdict::NotGraded->value] ?? 0,
            $topics,
            $uniqueQuestionIds,
        );
    }

    /**
     * Returns the count of scored questions that were wrong, not known or unanswered.
     *
     * @return int
     */
    public function mistakeCount(): int
    {
        return count($this->mistakeQuestionIds);
    }

    /**
     * Returns the topics that have a mistake, the lowest score first.
     *
     * @return list<ExamTopic>
     */
    public function mistakeTopics(): array
    {
        $result = [];

        foreach ($this->topics as $row) {
            if (0 < $row->mistakeCount()) {
                $result[] = $row->topic;
            }
        }

        return $result;
    }

    /**
     * Returns the count the item adds to, named by a verdict: unanswered first, then not scored (as not graded), then
     * correct or wrong.
     *
     * @param ItemView $item
     *
     * @return Verdict
     */
    private static function bucketOf(ItemView $item): Verdict
    {
        return match (true) {
            (Verdict::Unanswered === $item->verdict) => Verdict::Unanswered,
            (false === $item->wasScored) => Verdict::NotGraded,
            (Verdict::Correct === $item->verdict) => Verdict::Correct,
            default => Verdict::Wrong,
        };
    }

    /**
     * Returns the topic scores, the lowest share first; equal shares put the topic with more mistakes first.
     *
     * @param array<string, Accuracy> $accuracies keyed by the topic value
     *
     * @return list<DebriefTopic>
     */
    private static function worstFirst(array $accuracies): array
    {
        $result = [];

        foreach ($accuracies as $topicValue => $accuracy) {
            $topic = ExamTopic::from($topicValue);
            $result[] = new DebriefTopic($topic, $accuracy);
        }

        $comparer = self::compare(...);
        usort($result, $comparer);

        return $result;
    }

    /**
     * Orders two topic scores: the lower share, then the higher count of mistakes, then the topic name.
     *
     * @param DebriefTopic $one
     * @param DebriefTopic $other
     *
     * @return int
     */
    private static function compare(DebriefTopic $one, DebriefTopic $other): int
    {
        $onePercent = $one->accuracy->percent();
        $otherPercent = $other->accuracy->percent();
        $oneLabel = $one->topic->label();
        $otherLabel = $other->topic->label();
        $oneKey = [$onePercent, -$one->mistakeCount(), $oneLabel];
        $otherKey = [$otherPercent, -$other->mistakeCount(), $otherLabel];

        return $oneKey <=> $otherKey;
    }
}
