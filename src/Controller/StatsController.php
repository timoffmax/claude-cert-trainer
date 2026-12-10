<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Question;
use App\Entity\User;
use App\Enum\ExamTopic;
use App\Quiz\ChosenRunOpener;
use App\Quiz\QuizRunner;
use App\Quiz\QuizSetup;
use App\Quiz\RunLengthParser;
use App\Repository\AttemptRepository;
use App\Stats\DrillRules;
use App\Stats\ReadinessRules;
use App\Stats\StatsBuilder;
use App\Stats\WeakQuestions;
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
 * The read-only stats page and weak list of the signed-in user, and the POST that starts a drill over the user's weak
 * questions.
 */
final class StatsController extends AbstractController
{
    public const string ROUTE_STATS = 'app_stats';

    public const string ROUTE_WEAK = 'app_weak';

    public const string ROUTE_DRILL = 'app_drill';

    public const string CSRF_DRILL = 'drill-start';

    public const string FIELD_LENGTH = 'length';

    private const string TEMPLATE_STATS = 'stats/index.html.twig';

    private const string TEMPLATE_WEAK = 'stats/weak.html.twig';

    private const string ANY_TOPIC = '';

    private const string MESSAGE_NO_WEAK = 'There is no weak question to drill.';

    private const string MESSAGE_NOTHING_LEFT = 'The open quiz is closed with its answers. No weak question is left to drill.';

    /**
     * Takes the stats services, the quiz runner, the length reader and the opener of the drill.
     *
     * @param StatsBuilder $statsBuilder
     * @param WeakQuestions $weakQuestions
     * @param WeekGrouper $weekGrouper
     * @param QuizRunner $quizRunner
     * @param RunLengthParser $runLengthParser
     * @param ChosenRunOpener $chosenRunOpener
     * @param AttemptRepository $attemptRepository
     * @param ClockInterface $clock
     */
    public function __construct(
        private readonly StatsBuilder $statsBuilder,
        private readonly WeakQuestions $weakQuestions,
        private readonly WeekGrouper $weekGrouper,
        private readonly QuizRunner $quizRunner,
        private readonly RunLengthParser $runLengthParser,
        private readonly ChosenRunOpener $chosenRunOpener,
        private readonly AttemptRepository $attemptRepository,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Shows the stats of the scored items of the user's closed attempts of the selected certification, with a
     * "Practise" form per topic; it writes nothing.
     *
     * @param User $user
     *
     * @return Response
     */
    #[Route('/stats', name: self::ROUTE_STATS, methods: [Request::METHOD_GET])]
    public function stats(#[CurrentUser] User $user): Response
    {
        $certification = $user->getCertification();
        $report = $this->statsBuilder->build($user, $certification);
        $atRiskBelow = ReadinessRules::atRiskBelow($certification);
        $readyFrom = ReadinessRules::readyFrom($certification);
        $timezone = $this->weekGrouper->getTimezone();
        $timezoneName = $timezone->getName();
        $openAttempt = $this->attemptRepository->findNewestActive($user);
        $now = $this->clock->now();

        return $this->render(
            self::TEMPLATE_STATS,
            [
                'report' => $report,
                'certification' => $certification,
                'timezone' => $timezoneName,
                'recent_days' => StatsBuilder::RECENT_DAYS,
                'min_questions' => ReadinessRules::MIN_QUESTIONS,
                'at_risk_below' => $atRiskBelow,
                'ready_from' => $readyFrom,
                'practice_length' => QuizSetup::DEFAULT_LENGTH,
                'open_attempt' => $openAttempt,
                'now' => $now,
            ],
        );
    }

    /**
     * Lists the user's weak questions of the selected certification, optionally of one of its topics, with the drill
     * form; it writes nothing.
     *
     * @param Request $request
     * @param User $user
     *
     * @return Response
     */
    #[Route('/weak', name: self::ROUTE_WEAK, methods: [Request::METHOD_GET])]
    public function weak(Request $request, #[CurrentUser] User $user): Response
    {
        $certification = $user->getCertification();
        $topicValue = InputText::of($request->query, ExamTopic::FIELD);
        $topic = ExamTopic::tryOf($topicValue, $certification);
        $weakQuestions = $this->weakQuestions->find($user, $certification, $topic);
        $openAttempt = $this->attemptRepository->findNewestActive($user);
        $now = $this->clock->now();
        $topics = ExamTopic::of($certification);

        return $this->render(
            self::TEMPLATE_WEAK,
            [
                'certification' => $certification,
                'weak_questions' => $weakQuestions,
                'topic' => $topic,
                'topics' => $topics,
                'exit_streak' => DrillRules::DRILL_EXIT_STREAK,
                'default_length' => DrillRules::DEFAULT_DRILL_LENGTH,
                'min_length' => QuizSetup::MIN_LENGTH,
                'max_length' => QuizSetup::MAX_LENGTH,
                'open_attempt' => $openAttempt,
                'now' => $now,
            ],
        );
    }

    /**
     * Starts a training-style drill over the user's weak questions of the selected certification (an optional topic,
     * 20 by default) and opens its first question; it closes the user's open attempt first, as every start does.
     *
     * @param Request $request
     * @param User $user
     *
     * @return RedirectResponse
     */
    #[Route('/drill', name: self::ROUTE_DRILL, methods: [Request::METHOD_POST])]
    #[IsCsrfTokenValid(self::CSRF_DRILL)]
    public function drill(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $certification = $user->getCertification();
        $isStale = CertificationField::isStale($request->request, $certification);
        $topicValue = InputText::of($request->request, ExamTopic::FIELD);
        $topic = ExamTopic::tryOf($topicValue, $certification);
        $isBadTopic = (self::ANY_TOPIC !== $topicValue) && (null === $topic);
        $lengthValue = InputText::of($request->request, self::FIELD_LENGTH);
        $length = $this->runLengthParser->parse($lengthValue, DrillRules::DEFAULT_DRILL_LENGTH);
        $badLengthMessage = $this->runLengthParser->refusalMessage();

        return match (true) {
            $isStale => $this->refuseDrill(CertificationField::MESSAGE_STALE),
            $isBadTopic => $this->refuseDrill(ExamTopic::MESSAGE_UNKNOWN),
            (null === $length) => $this->refuseDrill($badLengthMessage),
            default => $this->startDrill($user, $topic, $length),
        };
    }

    /**
     * Refuses the drill with a message, without any write.
     *
     * @param string $message
     *
     * @return RedirectResponse
     */
    private function refuseDrill(string $message): RedirectResponse
    {
        $this->addFlash(QuizController::FLASH_ERROR, $message);

        return $this->redirectToRoute(self::ROUTE_WEAK);
    }

    /**
     * Starts the drill when the user has a weak question of the topic, or refuses it without any write.
     *
     * @param User $user
     * @param ExamTopic|null $topic
     * @param int $length
     *
     * @return RedirectResponse
     */
    private function startDrill(User $user, ?ExamTopic $topic, int $length): RedirectResponse
    {
        $questions = $this->weakQuestionsOf($user, $topic);

        return match ([] === $questions) {
            true => $this->refuseDrill(self::MESSAGE_NO_WEAK),
            false => $this->startWeak($user, $topic, $length),
        };
    }

    /**
     * Returns the user's weak questions of the selected certification and the topic, keyed by id.
     *
     * @param User $user
     * @param ExamTopic|null $topic
     *
     * @return array<int, Question>
     */
    private function weakQuestionsOf(User $user, ?ExamTopic $topic): array
    {
        $result = [];
        $certification = $user->getCertification();
        $weakQuestions = $this->weakQuestions->find($user, $certification, $topic);

        foreach ($weakQuestions as $weakQuestion) {
            $questionId = (int)$weakQuestion->question->getId();
            $result[$questionId] = $weakQuestion->question;
        }

        return $result;
    }

    /**
     * Closes the user's open attempt so that its answers count, then starts the drill over the questions that are
     * still weak; when the closed run left none, no drill starts.
     *
     * @param User $user
     * @param ExamTopic|null $topic
     * @param int $length
     *
     * @return RedirectResponse
     */
    private function startWeak(User $user, ?ExamTopic $topic, int $length): RedirectResponse
    {
        $this->quizRunner->closeOpen($user);
        $questions = $this->weakQuestionsOf($user, $topic);

        return match ([] === $questions) {
            true => $this->refuseDrill(self::MESSAGE_NOTHING_LEFT),
            false => $this->openDrill($user, $questions, $length),
        };
    }

    /**
     * Starts the user's drill, makes it the session's attempt and opens its first question.
     *
     * @param User $user
     * @param array<int, Question> $questions
     * @param int $length
     *
     * @return RedirectResponse
     */
    private function openDrill(User $user, array $questions, int $length): RedirectResponse
    {
        $certification = $user->getCertification();
        $setup = QuizSetup::drill($length, $certification);

        return $this->chosenRunOpener->open($user, $setup, $questions);
    }
}
