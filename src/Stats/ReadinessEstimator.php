<?php

declare(strict_types=1);

namespace App\Stats;

use App\Enum\Certification;
use App\Enum\ExamTopic;
use App\Enum\ReadinessState;

/**
 * Estimates the readiness per exam topic from an answer history: only the latest answer of each question that is not
 * retired counts, so a repeated question counts once. Pure: the history and the coverage come in, the estimates go out.
 */
final readonly class ReadinessEstimator
{
    private const int ONE_QUESTION = 1;

    /**
     * Returns the estimate of every exam topic of the certification, keyed by topic value in exam order; an event
     * without a topic or of a retired question counts nowhere.
     *
     * @param list<AnswerEvent> $events
     * @param array<string, array{pool: int, seen: int}> $coverage the pool and the seen questions, keyed by topic value
     * @param Certification $certification
     *
     * @return array<string, TopicReadiness>
     */
    public function estimate(array $events, array $coverage, Certification $certification): array
    {
        $result = [];
        $latestAnswers = $this->latestByQuestion($events);
        $accuracies = [];

        foreach ($latestAnswers as $event) {
            $topicValue = (string)$event->topic?->value;
            $correct = (int)$event->isCorrect;
            $answer = new Accuracy(self::ONE_QUESTION, $correct);
            $accuracy = $accuracies[$topicValue] ?? new Accuracy();
            $accuracies[$topicValue] = $accuracy->add($answer);
        }

        $examTopics = ExamTopic::of($certification);

        foreach ($examTopics as $examTopic) {
            $topicValue = $examTopic->value;
            $latest = $accuracies[$topicValue] ?? new Accuracy();
            $state = $this->stateOf($latest, $certification);
            $result[$topicValue] = new TopicReadiness(
                $examTopic,
                $latest,
                $coverage[$topicValue]['pool'] ?? 0,
                $coverage[$topicValue]['seen'] ?? 0,
                $state,
            );
        }

        return $result;
    }

    /**
     * Returns the state of a latest-answer accuracy against the bands around the certification's unofficial pass line.
     *
     * @param Accuracy $latest
     * @param Certification $certification
     *
     * @return ReadinessState
     */
    public function stateOf(Accuracy $latest, Certification $certification): ReadinessState
    {
        $percent = (int)$latest->percent();
        $atRiskBelow = ReadinessRules::atRiskBelow($certification);
        $readyFrom = ReadinessRules::readyFrom($certification);

        return match (true) {
            ($latest->total < ReadinessRules::MIN_QUESTIONS) => ReadinessState::NotEnoughData,
            ($percent < $atRiskBelow) => ReadinessState::AtRisk,
            ($percent < $readyFrom) => ReadinessState::Borderline,
            default => ReadinessState::Ready,
        };
    }

    /**
     * Returns the latest event of each question that is not retired; of two events of one time, the later one in the
     * list wins.
     *
     * @param list<AnswerEvent> $events
     *
     * @return array<int, AnswerEvent>
     */
    private function latestByQuestion(array $events): array
    {
        $result = [];

        foreach ($events as $event) {
            $known = $result[$event->questionId] ?? null;
            $isLater = (null === $known) || ($event->answeredAt >= $known->answeredAt);

            if ($isLater && (false === $event->isRetired)) {
                $result[$event->questionId] = $event;
            }
        }

        return $result;
    }
}
