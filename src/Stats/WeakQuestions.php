<?php

declare(strict_types=1);

namespace App\Stats;

use App\Entity\User;
use App\Enum\Certification;
use App\Enum\ExamTopic;
use App\Kernel;
use App\Repository\QuestionRepository;
use App\Repository\StatsRepository;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Lists the weak questions of one user and one certification that a drill can still ask: live, not excluded, and
 * optionally of one exam topic.
 */
final readonly class WeakQuestions
{
    /**
     * Takes the history query, the weak-spot rule and the question repository.
     *
     * @param StatsRepository $statsRepository
     * @param WeakSpotFinder $weakSpotFinder
     * @param QuestionRepository $questionRepository
     */
    public function __construct(
        private StatsRepository $statsRepository,
        private WeakSpotFinder $weakSpotFinder,
        private QuestionRepository $questionRepository,
    ) {
    }

    /**
     * Returns the user's weak questions of the certification, the most recent last wrong answer first; a null topic
     * means every topic.
     *
     * @param User $user
     * @param Certification $certification
     * @param ExamTopic|null $topic
     *
     * @return list<WeakQuestion>
     */
    public function find(User $user, Certification $certification, ?ExamTopic $topic): array
    {
        $result = [];
        $events = $this->statsRepository->answerEvents($user, $certification);
        $spots = $this->weakSpotFinder->find($events, DrillRules::DRILL_EXIT_STREAK);
        $questionIds = array_map(static fn (WeakSpot $spot): int => $spot->questionId, $spots);
        $questions = $this->questionRepository->findAskableByIds($questionIds);
        $utc = new DateTimeZone(Kernel::TIME_ZONE);

        foreach ($spots as $spot) {
            $question = $questions[$spot->questionId] ?? null;
            $isListed = (null !== $question) && ((null === $topic) || ($topic === $question->getExamTopic()));

            if ($isListed) {
                $lastWrongAt = new DateTimeImmutable($spot->lastWrongAt, $utc);
                $result[] = new WeakQuestion($question, $spot, $lastWrongAt);
            }
        }

        return $result;
    }
}
