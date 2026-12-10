<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Attempt;
use App\Entity\Question;
use App\Entity\User;
use App\Enum\Certification;
use App\Enum\DebriefFilter;
use App\Quiz\AttemptDebrief;
use App\Quiz\ChosenRunOpener;
use App\Quiz\ItemPresenter;
use App\Quiz\ItemView;
use App\Quiz\PracticeTopicFinder;
use App\Quiz\QuizSetup;
use App\Repository\AttemptRepository;
use App\Repository\QuestionCheckRepository;
use App\Repository\QuestionFixRepository;
use App\Repository\QuestionRepository;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

/**
 * The result pages of the signed-in user: the attempt list, the review of a closed attempt with its debrief, and the
 * POST that retries its mistakes. An active attempt has no review, so its answers stay hidden; another user's is a 404.
 */
final class AttemptController extends AbstractController
{
    public const string ROUTE_LIST = 'app_attempts';

    public const string ROUTE_SHOW = 'app_attempt_show';

    public const string ROUTE_RETRY = 'app_attempt_retry';

    public const string CSRF_RETRY = 'attempt-retry';

    public const string ID = 'id';

    public const string FIELD_SHOW = 'show';

    private const string TEMPLATE_LIST = 'attempts/index.html.twig';

    private const string TEMPLATE_SHOW = 'attempts/show.html.twig';

    private const string MESSAGE_NO_MISTAKE = 'No mistake of this attempt can be asked again.';

    /** The attempt belongs to another certification than the selected one; the placeholder is that certification's label. */
    private const string MESSAGE_OTHER_CERTIFICATION = 'Switch to %s to repeat this attempt.';

    /**
     * Takes the repositories, the item presenter, the finder of the practice topic, the opener of the retry and the
     * clock.
     *
     * @param AttemptRepository $attemptRepository
     * @param QuestionFixRepository $questionFixRepository
     * @param QuestionCheckRepository $questionCheckRepository
     * @param QuestionRepository $questionRepository
     * @param ItemPresenter $itemPresenter
     * @param PracticeTopicFinder $practiceTopicFinder
     * @param ChosenRunOpener $chosenRunOpener
     * @param ClockInterface $clock
     */
    public function __construct(
        private readonly AttemptRepository $attemptRepository,
        private readonly QuestionFixRepository $questionFixRepository,
        private readonly QuestionCheckRepository $questionCheckRepository,
        private readonly QuestionRepository $questionRepository,
        private readonly ItemPresenter $itemPresenter,
        private readonly PracticeTopicFinder $practiceTopicFinder,
        private readonly ChosenRunOpener $chosenRunOpener,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Lists the user's attempts of the selected certification, newest first; an open timed exam past its deadline shows
     * as expired, not yet saved.
     *
     * @param User $user
     *
     * @return Response
     */
    #[Route('/attempts', name: self::ROUTE_LIST, methods: [Request::METHOD_GET])]
    public function list(#[CurrentUser] User $user): Response
    {
        $certification = $user->getCertification();
        $attempts = $this->attemptRepository->findNewestFirst($user, $certification);
        $now = $this->clock->now();

        return $this->render(
            self::TEMPLATE_LIST,
            ['attempts' => $attempts, 'certification' => $certification, 'now' => $now],
        );
    }

    /**
     * Shows a closed attempt of the user with the pass line of the attempt's own certification: the debrief of a graded
     * one, then the items the "show" filter keeps (all by default) with their verdicts and answer checks; it writes nothing.
     *
     * @param Request $request
     * @param int $id
     * @param User $user
     *
     * @return Response
     */
    #[Route(
        '/attempts/{id}',
        name: self::ROUTE_SHOW,
        requirements: [self::ID => Requirement::POSITIVE_INT],
        methods: [Request::METHOD_GET],
    )]
    public function show(Request $request, int $id, #[CurrentUser] User $user): Response
    {
        $attempt = $this->closedAttempt($id, $user);
        $filterValue = $request->query->getString(self::FIELD_SHOW);
        $filter = DebriefFilter::tryFrom($filterValue) ?? DebriefFilter::All;
        $views = $this->views($attempt);
        $debrief = null;
        $retryCount = 0;
        $practiceTopic = null;

        if ($attempt->isGradedClose()) {
            $debrief = AttemptDebrief::fromItems($views);
            $retryQuestions = $this->questionRepository->findAskableByIds($debrief->mistakeQuestionIds);
            $retryCount = count($retryQuestions);
            $mistakeTopics = $debrief->mistakeTopics();
            $practiceTopic = $this->practiceTopicFinder->firstAskable($mistakeTopics);
        }

        $openAttempt = $this->attemptRepository->findNewestActive($user);
        $now = $this->clock->now();
        $filters = DebriefFilter::cases();
        $certification = $attempt->getCertification();
        $isSelected = ($user->getCertification() === $certification);

        return $this->render(
            self::TEMPLATE_SHOW,
            [
                'attempt' => $attempt,
                'items' => $views,
                'filter' => $filter,
                'filters' => $filters,
                'debrief' => $debrief,
                'retry_count' => $retryCount,
                'practice_topic' => $practiceTopic,
                'certification' => $certification,
                'is_selected_certification' => $isSelected,
                'practice_length' => QuizSetup::DEFAULT_LENGTH,
                'open_attempt' => $openAttempt,
                'now' => $now,
            ],
        );
    }

    /**
     * Starts a training-style drill over the scored questions the user got wrong or left unanswered in a graded
     * attempt of the user, without the retired and excluded ones; it closes the user's open attempt first. An attempt
     * of another certification than the selected one starts nothing.
     *
     * @param int $id
     * @param User $user
     *
     * @return RedirectResponse
     */
    #[Route(
        '/attempts/{id}/retry',
        name: self::ROUTE_RETRY,
        requirements: [self::ID => Requirement::POSITIVE_INT],
        methods: [Request::METHOD_POST],
    )]
    #[IsCsrfTokenValid(self::CSRF_RETRY)]
    public function retry(int $id, #[CurrentUser] User $user): RedirectResponse
    {
        $attempt = $this->closedAttempt($id, $user);

        if (false === $attempt->isGradedClose()) {
            throw $this->createNotFoundException();
        }

        $views = $this->views($attempt);
        $debrief = AttemptDebrief::fromItems($views);
        $questions = $this->questionRepository->findAskableByIds($debrief->mistakeQuestionIds);
        $certification = $attempt->getCertification();
        $isOtherCertification = ($user->getCertification() !== $certification);

        return match (true) {
            $isOtherCertification => $this->refuseOtherCertification($id, $certification),
            ([] === $questions) => $this->refuseRetry($id),
            default => $this->openRetry($user, $questions),
        };
    }

    /**
     * Returns the user's closed attempt with this id; an open, unknown or another user's attempt is not found.
     *
     * @param int $id
     * @param User $user
     *
     * @return Attempt
     */
    private function closedAttempt(int $id, User $user): Attempt
    {
        $result = $this->attemptRepository->findOwned($id, $user);

        if ((null === $result) || $result->isActive()) {
            throw $this->createNotFoundException();
        }

        return $result;
    }

    /**
     * Returns the views of the attempt's items in their order, with the answers revealed.
     *
     * @param Attempt $attempt
     *
     * @return list<ItemView>
     */
    private function views(Attempt $attempt): array
    {
        $result = [];
        $questionIds = $attempt->getQuestionIds();
        $fixes = $this->questionFixRepository->findByQuestionIds($questionIds);
        $checks = $this->questionCheckRepository->findByQuestionIds($questionIds);
        $items = $attempt->getItems();

        foreach ($items as $item) {
            $question = $item->getQuestion();
            $questionId = (int)$question->getId();
            $fix = $fixes[$questionId] ?? null;
            $check = $checks[$questionId] ?? null;
            $result[] = $this->itemPresenter->present($item, $fix, $check, revealsAnswers: true);
        }

        return $result;
    }

    /**
     * Refuses the retry of an attempt of another certification with a message on its review page, without any write.
     *
     * @param int $id
     * @param Certification $certification the certification of the attempt
     *
     * @return RedirectResponse
     */
    private function refuseOtherCertification(int $id, Certification $certification): RedirectResponse
    {
        $label = $certification->label();
        $message = sprintf(self::MESSAGE_OTHER_CERTIFICATION, $label);
        $this->addFlash(QuizController::FLASH_ERROR, $message);

        return $this->redirectToRoute(self::ROUTE_SHOW, [self::ID => $id]);
    }

    /**
     * Refuses the retry with a message on the review page, without any write.
     *
     * @param int $id
     *
     * @return RedirectResponse
     */
    private function refuseRetry(int $id): RedirectResponse
    {
        $this->addFlash(QuizController::FLASH_ERROR, self::MESSAGE_NO_MISTAKE);

        return $this->redirectToRoute(self::ROUTE_SHOW, [self::ID => $id]);
    }

    /**
     * Starts the user's drill of the selected certification over the questions and opens its first question.
     *
     * @param User $user
     * @param array<int, Question> $questions
     *
     * @return RedirectResponse
     */
    private function openRetry(User $user, array $questions): RedirectResponse
    {
        $length = count($questions);
        $certification = $user->getCertification();
        $setup = QuizSetup::drill($length, $certification);

        return $this->chosenRunOpener->open($user, $setup, $questions);
    }
}
