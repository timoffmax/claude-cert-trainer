<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Question;
use App\Entity\User;
use App\Quiz\ChosenRunOpener;
use App\Quiz\QuizRunner;
use App\Quiz\QuizSetup;
use App\Quiz\RunLengthParser;
use App\Repository\AttemptRepository;
use App\Stats\ReviewQueue;
use App\Stats\ReviewRules;
use App\Stats\WeekGrouper;
use App\Support\CertificationField;
use App\Support\InputText;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

/**
 * The read-only spaced-review page of the signed-in user, and the POST that starts a review run over the user's due
 * questions.
 */
final class ReviewController extends AbstractController
{
    public const string ROUTE_REVIEW = 'app_review';

    public const string ROUTE_START = 'app_review_start';

    public const string CSRF_START = 'review-start';

    public const string FIELD_LENGTH = 'length';

    private const string TEMPLATE_REVIEW = 'stats/review.html.twig';

    private const string MESSAGE_NOTHING_DUE = 'No question is due for review.';

    private const string MESSAGE_NOTHING_LEFT = 'The open quiz is closed with its answers. No question is due for review any more.';

    /**
     * Takes the review queue, the quiz runner, the length reader, the opener of the run, the attempt repository, the
     * week grouper for the time zone and the clock.
     *
     * @param ReviewQueue $reviewQueue
     * @param QuizRunner $quizRunner
     * @param RunLengthParser $runLengthParser
     * @param ChosenRunOpener $chosenRunOpener
     * @param AttemptRepository $attemptRepository
     * @param WeekGrouper $weekGrouper
     * @param ClockInterface $clock
     */
    public function __construct(
        private readonly ReviewQueue $reviewQueue,
        private readonly QuizRunner $quizRunner,
        private readonly RunLengthParser $runLengthParser,
        private readonly ChosenRunOpener $chosenRunOpener,
        private readonly AttemptRepository $attemptRepository,
        private readonly WeekGrouper $weekGrouper,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Shows how many of the user's questions of the selected certification are due now and soon, the count per box
     * and the start form; it writes nothing.
     *
     * @param User $user
     *
     * @return Response
     */
    #[Route('/review', name: self::ROUTE_REVIEW, methods: [Request::METHOD_GET])]
    public function review(#[CurrentUser] User $user): Response
    {
        $certification = $user->getCertification();
        $schedule = $this->reviewQueue->scheduleOf($user, $certification);
        $dueCount = $this->reviewQueue->dueCount($schedule);
        $upcomingCount = $schedule->upcomingCount(ReviewRules::UPCOMING_DAYS);
        $boxCounts = $schedule->boxCounts();
        $openAttempt = $this->attemptRepository->findNewestActive($user);
        $now = $this->clock->now();
        $timezone = $this->weekGrouper->getTimezone();
        $timezoneName = $timezone->getName();

        return $this->render(
            self::TEMPLATE_REVIEW,
            [
                'certification' => $certification,
                'timezone' => $timezoneName,
                'due_count' => $dueCount,
                'upcoming_count' => $upcomingCount,
                'upcoming_days' => ReviewRules::UPCOMING_DAYS,
                'box_counts' => $boxCounts,
                'box_days' => ReviewRules::BOX_INTERVAL_DAYS,
                'default_length' => ReviewRules::DEFAULT_REVIEW_LENGTH,
                'min_length' => QuizSetup::MIN_LENGTH,
                'max_length' => QuizSetup::MAX_LENGTH,
                'open_attempt' => $openAttempt,
                'now' => $now,
            ],
        );
    }

    /**
     * Starts a training-style review over the user's most overdue questions of the selected certification (20 by
     * default, in a random order) and opens its first question; it closes the user's open attempt first, as every
     * start does.
     *
     * @param Request $request
     * @param User $user
     *
     * @return RedirectResponse
     */
    #[Route('/review', name: self::ROUTE_START, methods: [Request::METHOD_POST])]
    #[IsCsrfTokenValid(self::CSRF_START)]
    public function start(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $certification = $user->getCertification();
        $isStale = CertificationField::isStale($request->request, $certification);
        $lengthValue = InputText::of($request->request, self::FIELD_LENGTH);
        $length = $this->runLengthParser->parse($lengthValue, ReviewRules::DEFAULT_REVIEW_LENGTH);
        $badLengthMessage = $this->runLengthParser->refusalMessage();

        return match (true) {
            $isStale => $this->refuse(CertificationField::MESSAGE_STALE),
            (null === $length) => $this->refuse($badLengthMessage),
            default => $this->startReview($user, $length),
        };
    }

    /**
     * Refuses the review with a message, without any write.
     *
     * @param string $message
     *
     * @return RedirectResponse
     */
    private function refuse(string $message): RedirectResponse
    {
        $this->addFlash(QuizController::FLASH_ERROR, $message);

        return $this->redirectToRoute(self::ROUTE_REVIEW);
    }

    /**
     * Starts the review when a question is due, or refuses it without any write.
     *
     * @param User $user
     * @param int $length
     *
     * @return RedirectResponse
     */
    private function startReview(User $user, int $length): RedirectResponse
    {
        $certification = $user->getCertification();
        $schedule = $this->reviewQueue->scheduleOf($user, $certification);
        $dueItems = $schedule->dueItems();

        return match ([] === $dueItems) {
            true => $this->refuse(self::MESSAGE_NOTHING_DUE),
            false => $this->startDue($user, $length),
        };
    }

    /**
     * Closes the user's open attempt so that its answers count, then starts the review over the most overdue questions,
     * cut to the length without duplicate texts; when the closed run answered every due question, no review starts.
     *
     * @param User $user
     * @param int $length
     *
     * @return RedirectResponse
     */
    private function startDue(User $user, int $length): RedirectResponse
    {
        $this->quizRunner->closeOpen($user);
        $certification = $user->getCertification();
        $questions = $this->reviewQueue->dueQuestions($user, $certification, $length);

        return match ([] === $questions) {
            true => $this->refuse(self::MESSAGE_NOTHING_LEFT),
            false => $this->openReview($user, $questions, $length),
        };
    }

    /**
     * Starts the user's review, makes it the session's attempt and opens its first question.
     *
     * @param User $user
     * @param array<int, Question> $questions
     * @param int $length
     *
     * @return RedirectResponse
     */
    private function openReview(User $user, array $questions, int $length): RedirectResponse
    {
        $certification = $user->getCertification();
        $setup = QuizSetup::review($length, $certification);

        return $this->chosenRunOpener->open($user, $setup, $questions);
    }
}
