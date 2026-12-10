<?php

declare(strict_types=1);

namespace App\Stats;

use App\Entity\Question;
use App\Entity\User;
use App\Enum\Certification;
use App\Quiz\PickCandidate;
use App\Quiz\QuestionPicker;
use App\Quiz\QuestionPool;
use App\Repository\QuestionRepository;
use App\Repository\StatsRepository;
use Psr\Clock\ClockInterface;

/**
 * Reads the review schedule of one user and one certification over the questions a quiz can still ask: live and not
 * excluded.
 */
final readonly class ReviewQueue
{
    private const int FIRST_OFFSET = 0;

    /**
     * Takes the history query, the scheduler, the question repository, the pool and picker that drop duplicate texts,
     * and the clock.
     *
     * @param StatsRepository $statsRepository
     * @param ReviewScheduler $reviewScheduler
     * @param QuestionRepository $questionRepository
     * @param QuestionPool $questionPool
     * @param QuestionPicker $questionPicker
     * @param ClockInterface $clock
     */
    public function __construct(
        private StatsRepository $statsRepository,
        private ReviewScheduler $reviewScheduler,
        private QuestionRepository $questionRepository,
        private QuestionPool $questionPool,
        private QuestionPicker $questionPicker,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Returns the user's schedule of the certification as of now, without the retired and the excluded questions.
     *
     * @param User $user
     * @param Certification $certification
     *
     * @return ReviewSchedule
     */
    public function scheduleOf(User $user, Certification $certification): ReviewSchedule
    {
        $events = $this->statsRepository->answerEvents($user, $certification);

        return $this->scheduleFrom($events);
    }

    /**
     * Returns the schedule of an answer history that is already read, as of now, without the retired and the excluded
     * questions.
     *
     * @param list<AnswerEvent> $events
     *
     * @return ReviewSchedule
     */
    public function scheduleFrom(array $events): ReviewSchedule
    {
        $now = $this->clock->now();
        $schedule = $this->reviewScheduler->schedule($events, $now);
        $questionIds = $schedule->questionIds();
        $askableIds = $this->questionRepository->findAskableIds($questionIds);

        return $schedule->keeping($askableIds);
    }

    /**
     * Returns how many questions of the schedule a review can ask now: a text that is due in several copies counts
     * once, as the run asks one copy of it.
     *
     * @param ReviewSchedule $schedule
     *
     * @return int
     */
    public function dueCount(ReviewSchedule $schedule): int
    {
        $questions = $this->distinctDue($schedule);

        return count($questions);
    }

    /**
     * Returns the user's most overdue questions of the certification keyed by id, up to the length; a text that is due
     * in several copies takes one place, as the picker keeps one copy of it.
     *
     * @param User $user
     * @param Certification $certification
     * @param int $length
     *
     * @return array<int, Question>
     */
    public function dueQuestions(User $user, Certification $certification, int $length): array
    {
        $schedule = $this->scheduleOf($user, $certification);
        $questions = $this->distinctDue($schedule);

        return array_slice($questions, self::FIRST_OFFSET, $length, preserve_keys: true);
    }

    /**
     * Returns the due questions of the schedule keyed by id, the most overdue first, one copy per text.
     *
     * @param ReviewSchedule $schedule
     *
     * @return array<int, Question>
     */
    private function distinctDue(ReviewSchedule $schedule): array
    {
        $result = [];
        $dueItems = $schedule->dueItems();
        $dueIds = array_map(static fn (ReviewItem $item): int => $item->questionId, $dueItems);
        $questions = $this->questionRepository->findAskableByIds($dueIds);
        $candidates = $this->questionPool->candidates($questions);
        $distinct = $this->questionPicker->withoutDuplicates($candidates);
        $distinctIds = array_map(static fn (PickCandidate $candidate): int => $candidate->questionId, $distinct);
        $mostOverdueIds = array_values(array_intersect($dueIds, $distinctIds));

        foreach ($mostOverdueIds as $questionId) {
            $result[$questionId] = $questions[$questionId];
        }

        return $result;
    }
}
