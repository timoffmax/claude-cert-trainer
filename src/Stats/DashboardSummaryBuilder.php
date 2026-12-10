<?php

declare(strict_types=1);

namespace App\Stats;

use App\Entity\User;
use App\Enum\Certification;
use App\Repository\StatsRepository;

/**
 * Builds the dashboard's progress numbers of one user and one certification: it reads the answer history once and
 * shares it between the topic stats, the weak-spot rule and the review schedule.
 */
final readonly class DashboardSummaryBuilder
{
    /**
     * Takes the history query, the stats builder, the review queue and the weak-spot rule.
     *
     * @param StatsRepository $statsRepository
     * @param StatsBuilder $statsBuilder
     * @param ReviewQueue $reviewQueue
     * @param WeakSpotFinder $weakSpotFinder
     */
    public function __construct(
        private StatsRepository $statsRepository,
        private StatsBuilder $statsBuilder,
        private ReviewQueue $reviewQueue,
        private WeakSpotFinder $weakSpotFinder,
    ) {
    }

    /**
     * Returns the user's summary of one certification as of now; it writes nothing.
     *
     * @param User $user
     * @param Certification $certification
     *
     * @return DashboardSummary
     */
    public function build(User $user, Certification $certification): DashboardSummary
    {
        $events = $this->statsRepository->answerEvents($user, $certification);
        $topics = $this->statsBuilder->topics($user, $certification, $events);
        $examScores = $this->statsBuilder->examScores($user, $certification);
        $lastIndex = count($examScores) - 1;
        $lastExam = $examScores[$lastIndex] ?? null;
        $schedule = $this->reviewQueue->scheduleFrom($events);
        $dueCount = $this->reviewQueue->dueCount($schedule);
        $askableIds = $schedule->questionIds();
        $weakCount = $this->weakCount($events, $askableIds);
        $overall = new Accuracy();
        $recent = new Accuracy();
        $seenCount = 0;
        $poolCount = 0;
        $readiness = [];

        foreach ($topics as $topicStats) {
            $overall = $overall->add($topicStats->allTime);
            $recent = $recent->add($topicStats->recent);
            $seenCount += $topicStats->seenCount;
            $poolCount += $topicStats->poolCount;
            $readiness[] = $topicStats->readiness;
        }

        return new DashboardSummary(
            $certification,
            $overall,
            $recent,
            $lastExam,
            $seenCount,
            $poolCount,
            $weakCount,
            $dueCount,
            $readiness,
        );
    }

    /**
     * Returns how many weak questions of the history a drill can still ask, as the weak list counts them.
     *
     * @param list<AnswerEvent> $events
     * @param list<int> $askableIds the answered questions that are live and not excluded
     *
     * @return int
     */
    private function weakCount(array $events, array $askableIds): int
    {
        $result = 0;
        $isAskable = array_flip($askableIds);
        $spots = $this->weakSpotFinder->find($events, DrillRules::DRILL_EXIT_STREAK);

        foreach ($spots as $spot) {
            if (isset($isAskable[$spot->questionId])) {
                ++$result;
            }
        }

        return $result;
    }
}
