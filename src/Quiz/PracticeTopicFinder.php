<?php

declare(strict_types=1);

namespace App\Quiz;

use App\Enum\ExamTopic;

/**
 * Finds the topic a one-click topic practice can start on: one whose practice pool holds a question.
 */
final readonly class PracticeTopicFinder
{
    /**
     * Takes the setup options that build the practice setup and the pool that reads its questions.
     *
     * @param QuizSetupOptions $setupOptions
     * @param QuestionPool $questionPool
     */
    public function __construct(
        private QuizSetupOptions $setupOptions,
        private QuestionPool $questionPool,
    ) {
    }

    /**
     * Returns the first of the topics whose practice has a question to ask, else null.
     *
     * @param list<ExamTopic> $topics in the order of preference
     *
     * @return ExamTopic|null
     */
    public function firstAskable(array $topics): ?ExamTopic
    {
        $result = null;

        foreach ($topics as $topic) {
            $isSearching = (null === $result);

            if ($isSearching && $this->hasQuestion($topic)) {
                $result = $topic;
            }
        }

        return $result;
    }

    /**
     * Tells whether the practice pool of the topic holds a question.
     *
     * @param ExamTopic $topic
     *
     * @return bool
     */
    private function hasQuestion(ExamTopic $topic): bool
    {
        $setup = $this->setupOptions->topicPractice($topic);
        $questions = $this->questionPool->questions($setup);

        return ([] !== $questions);
    }
}
