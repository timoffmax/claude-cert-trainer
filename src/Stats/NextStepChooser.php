<?php

declare(strict_types=1);

namespace App\Stats;

use App\Enum\NextStepKind;
use DateInterval;
use DateTimeImmutable;

/**
 * Chooses the dashboard's one next step, the first rule that holds: no scored answer, reviews due, weak questions, a
 * timed exam (enough seen, and ready with no failed last exam or no exam in the last 7 days), else training. Pure.
 */
final readonly class NextStepChooser
{
    /** Without a closed timed exam in this many days, a timed exam is due again (for a user who saw enough questions). */
    public const int EXAM_PAUSE_DAYS = 7;

    /** Below this many seen questions (or the whole pool, when it is smaller) the next step is never a timed exam. */
    public const int EXAM_MIN_SEEN = 100;

    /**
     * Returns the next step for the summary as read at the given time.
     *
     * @param DashboardSummary $summary
     * @param DateTimeImmutable $now
     *
     * @return NextStep
     */
    public function choose(DashboardSummary $summary, DateTimeImmutable $now): NextStep
    {
        $minSeen = $this->examMinSeen($summary);
        $hasSeenEnough = ($minSeen <= $summary->seenCount);
        $hasFailedLastExam = $this->isBelowPassMark($summary);
        $isReady = $summary->isEveryRatedTopicReady() && (false === $hasFailedLastExam);
        $isExamDue = $isReady || $this->hasNoRecentExam($summary->lastExam, $now);
        $isExamTime = $hasSeenEnough && $isExamDue;

        return match (true) {
            (false === $summary->hasScoredAnswer()) => new NextStep(NextStepKind::Welcome),
            (0 < $summary->dueCount) => new NextStep(NextStepKind::Review, $summary->dueCount),
            (0 < $summary->weakCount) => new NextStep(NextStepKind::Drill, $summary->weakCount),
            $isExamTime => new NextStep(NextStepKind::TimedExam),
            default => new NextStep(NextStepKind::Training),
        };
    }

    /**
     * Returns how many questions the user must have seen before a timed exam is the next step: the pool, when small.
     *
     * @param DashboardSummary $summary
     *
     * @return int
     */
    public function examMinSeen(DashboardSummary $summary): int
    {
        return min(self::EXAM_MIN_SEEN, $summary->poolCount);
    }

    /**
     * Tells whether the last closed timed exam scored below the certification's unofficial pass line; false without
     * one.
     *
     * @param DashboardSummary $summary
     *
     * @return bool
     */
    private function isBelowPassMark(DashboardSummary $summary): bool
    {
        $percent = $summary->lastExam?->accuracy->percent();
        $passMark = $summary->certification->passMarkPercent();

        return (null !== $percent) && ($passMark > $percent);
    }

    /**
     * Tells whether no timed exam closed within the pause before now.
     *
     * @param ExamScore|null $lastExam
     * @param DateTimeImmutable $now
     *
     * @return bool
     */
    private function hasNoRecentExam(?ExamScore $lastExam, DateTimeImmutable $now): bool
    {
        $pauseDays = self::EXAM_PAUSE_DAYS;
        $pause = new DateInterval("P{$pauseDays}D");
        $recentSince = $now->sub($pause);

        return (null === $lastExam) || ($lastExam->finishedAt < $recentSince);
    }
}
