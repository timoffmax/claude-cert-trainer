<?php

declare(strict_types=1);

namespace App\Stats;

use App\Entity\User;
use App\Enum\Bank;
use App\Enum\Certification;
use App\Enum\ExamTopic;
use App\Kernel;
use App\Repository\StatsRepository;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;

/**
 * Builds the stats page from the read-only totals: the SQL groups by UTC minute, and PHP puts the minutes into the
 * 30-day windows and the local ISO weeks.
 */
final readonly class StatsBuilder
{
    public const int GRID_WEEKS = 12;

    public const int RECENT_DAYS = 30;

    /** The trend compares the recent window with the one before it, so the data reaches two windows back. */
    private const int TREND_WINDOWS = 2;

    private const string MINUTE_FORMAT = 'Y-m-d H:i';

    private const string SINGLE_ANSWER = 'Single answer';

    private const string MULTI_ANSWER = 'Multiple answers';

    /**
     * Takes the stats queries, the week grouper, the readiness estimator and the clock.
     *
     * @param StatsRepository $statsRepository
     * @param WeekGrouper $weekGrouper
     * @param ReadinessEstimator $readinessEstimator
     * @param ClockInterface $clock
     */
    public function __construct(
        private StatsRepository $statsRepository,
        private WeekGrouper $weekGrouper,
        private ReadinessEstimator $readinessEstimator,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Builds the whole report of the user's attempts of one certification.
     *
     * @param User $user
     * @param Certification $certification
     *
     * @return StatsReport
     */
    public function build(User $user, Certification $certification): StatsReport
    {
        $now = $this->utcNow();
        $weeks = $this->weekGrouper->recentWeeks($now, self::GRID_WEEKS);
        $events = $this->statsRepository->answerEvents($user, $certification);
        $topics = $this->topicStats($user, $certification, $now, $weeks, $events);
        $examScores = $this->examScores($user, $certification);
        $banks = $this->bankStats($user, $certification);
        $answerKinds = $this->answerKindStats($user, $certification);
        $overall = new Accuracy();

        foreach ($topics as $topicStats) {
            $overall = $overall->add($topicStats->allTime);
        }

        return new StatsReport($topics, $weeks, $examScores, $banks, $answerKinds, $overall);
    }

    /**
     * Returns the stats of every exam topic of the certification from an answer history that is already read, for a
     * page that needs no more of the report.
     *
     * @param User $user
     * @param Certification $certification
     * @param list<AnswerEvent> $events
     *
     * @return list<TopicStats>
     */
    public function topics(User $user, Certification $certification, array $events): array
    {
        $now = $this->utcNow();
        $weeks = $this->weekGrouper->recentWeeks($now, self::GRID_WEEKS);

        return $this->topicStats($user, $certification, $now, $weeks, $events);
    }

    /**
     * Returns the closed timed exams' scores, oldest first.
     *
     * @param User $user
     * @param Certification $certification
     *
     * @return list<ExamScore>
     */
    public function examScores(User $user, Certification $certification): array
    {
        $result = [];
        $utc = new DateTimeZone(Kernel::TIME_ZONE);
        $rows = $this->statsRepository->timedExamScores($user, $certification);

        foreach ($rows as $row) {
            $finishedAt = new DateTimeImmutable($row['finished_at'], $utc);
            $accuracy = new Accuracy($row['scored'], $row['correct']);
            $result[] = new ExamScore($row['id'], $finishedAt, $accuracy);
        }

        return $result;
    }

    /**
     * Returns the clock's time in UTC, as the totals write their minutes.
     *
     * @return DateTimeImmutable
     */
    private function utcNow(): DateTimeImmutable
    {
        $utc = new DateTimeZone(Kernel::TIME_ZONE);
        $now = $this->clock->now();

        return $now->setTimezone($utc);
    }

    /**
     * Returns every exam topic with its windows, its weekly cells, its coverage and its readiness estimate.
     *
     * @param User $user
     * @param Certification $certification
     * @param DateTimeImmutable $now
     * @param list<string> $weeks
     * @param list<AnswerEvent> $events
     *
     * @return list<TopicStats>
     */
    private function topicStats(User $user, Certification $certification, DateTimeImmutable $now, array $weeks, array $events): array
    {
        $result = [];
        $recentSince = $this->minutesBefore($now, self::RECENT_DAYS);
        $previousSince = $this->minutesBefore($now, self::TREND_WINDOWS * self::RECENT_DAYS);
        $gridWeeks = array_fill_keys($weeks, value: true);
        $totals = $this->statsRepository->topicMinuteTotals($user, $certification);
        $coverage = $this->coverageByTopic($user, $certification);
        $readiness = $this->readinessEstimator->estimate($events, $coverage, $certification);
        $allTime = [];
        $recent = [];
        $previous = [];
        $weekCells = [];

        foreach ($totals as $row) {
            $topic = $row['topic'];
            $minute = $row['minute'];
            $accuracy = new Accuracy($row['total'], $row['correct']);
            $week = $this->weekGrouper->weekOf($minute);
            $allTime[$topic] = $this->sum($allTime[$topic] ?? null, $accuracy);

            if ($minute >= $recentSince) {
                $recent[$topic] = $this->sum($recent[$topic] ?? null, $accuracy);
            }

            if (($minute >= $previousSince) && ($minute < $recentSince)) {
                $previous[$topic] = $this->sum($previous[$topic] ?? null, $accuracy);
            }

            if (isset($gridWeeks[$week])) {
                $weekCells[$topic][$week] = $this->sum($weekCells[$topic][$week] ?? null, $accuracy);
            }
        }

        $examTopics = ExamTopic::of($certification);

        foreach ($examTopics as $examTopic) {
            $topic = $examTopic->value;
            $result[] = new TopicStats(
                $examTopic,
                $allTime[$topic] ?? new Accuracy(),
                $recent[$topic] ?? new Accuracy(),
                $previous[$topic] ?? new Accuracy(),
                $weekCells[$topic] ?? [],
                $coverage[$topic]['pool'] ?? 0,
                $coverage[$topic]['seen'] ?? 0,
                $readiness[$topic],
            );
        }

        return $result;
    }

    /**
     * Returns the UTC minute the given number of days before now, as the totals write it.
     *
     * @param DateTimeImmutable $now
     * @param int $days
     *
     * @return string
     */
    private function minutesBefore(DateTimeImmutable $now, int $days): string
    {
        $interval = new DateInterval("P{$days}D");
        $since = $now->sub($interval);

        return $since->format(self::MINUTE_FORMAT);
    }

    /**
     * Returns the coverage rows keyed by topic.
     *
     * @param User $user
     * @param Certification $certification
     *
     * @return array<string, array{topic: string, pool: int, seen: int}>
     */
    private function coverageByTopic(User $user, Certification $certification): array
    {
        $result = [];
        $rows = $this->statsRepository->topicCoverage($user, $certification);

        foreach ($rows as $row) {
            $result[$row['topic']] = $row;
        }

        return $result;
    }

    /**
     * Adds the accuracy to a running sum that may not exist yet.
     *
     * @param Accuracy|null $sum
     * @param Accuracy $accuracy
     *
     * @return Accuracy
     */
    private function sum(?Accuracy $sum, Accuracy $accuracy): Accuracy
    {
        $start = $sum ?? new Accuracy();

        return $start->add($accuracy);
    }

    /**
     * Returns each bank with its total and its categories.
     *
     * @param User $user
     * @param Certification $certification
     *
     * @return list<GroupStats>
     */
    private function bankStats(User $user, Certification $certification): array
    {
        $result = [];
        $categories = [];
        $bankTotals = [];
        $rows = $this->statsRepository->bankCategoryTotals($user, $certification);

        foreach ($rows as $row) {
            $bank = $row['bank'];
            $accuracy = new Accuracy($row['total'], $row['correct']);
            $categories[$bank][] = new GroupStats($row['category'], $accuracy);
            $bankTotals[$bank] = $this->sum($bankTotals[$bank] ?? null, $accuracy);
        }

        foreach ($bankTotals as $bankValue => $accuracy) {
            $bank = Bank::from($bankValue);
            $label = $bank->label();
            $result[] = new GroupStats($label, $accuracy, $categories[$bankValue]);
        }

        return $result;
    }

    /**
     * Returns the single-answer and the multi-answer totals, single first.
     *
     * @param User $user
     * @param Certification $certification
     *
     * @return list<GroupStats>
     */
    private function answerKindStats(User $user, Certification $certification): array
    {
        $result = [];
        $rows = $this->statsRepository->answerKindTotals($user, $certification);

        foreach ($rows as $row) {
            $label = match ($row['is_multi']) {
                true => self::MULTI_ANSWER,
                false => self::SINGLE_ANSWER,
            };
            $accuracy = new Accuracy($row['total'], $row['correct']);
            $result[] = new GroupStats($label, $accuracy);
        }

        return $result;
    }
}
