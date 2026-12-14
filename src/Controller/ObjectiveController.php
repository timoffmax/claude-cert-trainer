<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Question;
use App\Entity\User;
use App\Enum\ExamTopic;
use App\Quiz\ChosenRunOpener;
use App\Quiz\QuizSetup;
use App\Repository\AttemptRepository;
use App\Study\ObjectiveCatalog;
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
 * Shows the study page of the selected certification (each task statement or objective with the user's coverage,
 * accuracy and documentation links) and starts a short training run over one of them.
 */
final class ObjectiveController extends AbstractController
{
    public const string ROUTE_OBJECTIVES = 'app_objectives';

    public const string ROUTE_PRACTISE = 'app_objective_practise';

    public const string CSRF_PRACTISE = 'objective-practise';

    /** The posted category name; a list or a missing field reads as empty. The domain comes as ExamTopic::FIELD. */
    public const string FIELD_CATEGORY = 'category';

    public const string MESSAGE_NO_QUESTION = 'No question of this %s matches. Pick one from the list.';

    private const string TEMPLATE_OBJECTIVES = 'objectives/index.html.twig';

    /**
     * Takes the catalogue, the opener of the run and what the start warning needs.
     *
     * @param ObjectiveCatalog $objectiveCatalog
     * @param ChosenRunOpener $chosenRunOpener
     * @param AttemptRepository $attemptRepository
     * @param ClockInterface $clock
     */
    public function __construct(
        private readonly ObjectiveCatalog $objectiveCatalog,
        private readonly ChosenRunOpener $chosenRunOpener,
        private readonly AttemptRepository $attemptRepository,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Lists the categories of the user's certification by domain; it writes nothing.
     *
     * @param User $user
     *
     * @return Response
     */
    #[Route('/objectives', name: self::ROUTE_OBJECTIVES, methods: [Request::METHOD_GET])]
    public function index(#[CurrentUser] User $user): Response
    {
        $certification = $user->getCertification();
        $domains = $this->objectiveCatalog->domains($user, $certification);
        $openAttempt = $this->attemptRepository->findNewestActive($user);
        $now = $this->clock->now();
        $passMark = $certification->passMarkPercent();

        return $this->render(
            self::TEMPLATE_OBJECTIVES,
            [
                'domains' => $domains,
                'certification' => $certification,
                'pass_mark' => $passMark,
                'practice_length' => QuizSetup::DEFAULT_LENGTH,
                'open_attempt' => $openAttempt,
                'now' => $now,
            ],
        );
    }

    /**
     * Starts a short training run of the user over the posted category of one domain of the user's certification and
     * opens its first question; a stale page or a name without a question goes back to the study page with a message.
     *
     * @param Request $request
     * @param User $user
     *
     * @return RedirectResponse
     */
    #[Route('/objectives/practise', name: self::ROUTE_PRACTISE, methods: [Request::METHOD_POST])]
    #[IsCsrfTokenValid(self::CSRF_PRACTISE)]
    public function practise(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $certification = $user->getCertification();
        $isStale = CertificationField::isStale($request->request, $certification);
        $name = InputText::of($request->request, self::FIELD_CATEGORY);
        $topicValue = InputText::of($request->request, ExamTopic::FIELD);
        $topic = ExamTopic::tryOf($topicValue, $certification);
        $questions = [];

        if ((false === $isStale) && (null !== $topic)) {
            $questions = $this->objectiveCatalog->practiceQuestions($topic, $name);
        }

        $noun = $certification->categoryNoun();
        $noQuestionMessage = sprintf(self::MESSAGE_NO_QUESTION, $noun);

        return match (true) {
            $isStale => $this->refuse(CertificationField::MESSAGE_STALE),
            ((null === $topic) || ([] === $questions)) => $this->refuse($noQuestionMessage),
            default => $this->openPractice($user, $topic, $questions),
        };
    }

    /**
     * Goes back to the study page with the error and writes nothing.
     *
     * @param string $message
     *
     * @return RedirectResponse
     */
    private function refuse(string $message): RedirectResponse
    {
        $this->addFlash(QuizController::FLASH_ERROR, $message);

        return $this->redirectToRoute(self::ROUTE_OBJECTIVES);
    }

    /**
     * Starts the user's practice over the questions, makes it the session's attempt and opens its first question.
     *
     * @param User $user
     * @param ExamTopic $topic the row's domain
     * @param array<int, Question> $questions keyed by id, not empty
     *
     * @return RedirectResponse
     */
    private function openPractice(User $user, ExamTopic $topic, array $questions): RedirectResponse
    {
        $setup = QuizSetup::topicPractice($topic);

        return $this->chosenRunOpener->open($user, $setup, $questions);
    }
}
