<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Enum\AttemptMode;
use App\Quiz\ActiveAttempt;
use App\Quiz\ExamRules;
use App\Quiz\QuizSetup;
use App\Quiz\QuizSetupParser;
use App\Repository\AttemptRepository;
use App\Stats\DashboardSummaryBuilder;
use App\Stats\DrillRules;
use App\Stats\NextStepChooser;
use App\Stats\ReadinessRules;
use App\Stats\ReviewRules;
use App\Stats\StatsBuilder;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The start page behind the login: the active quiz (continue, resume, abandon, or save an expired timed exam), the
 * user's progress with one recommended next step, and the way to a new quiz.
 */
final class DashboardController extends AbstractController
{
    public const string ROUTE_DASHBOARD = 'app_dashboard';

    private const string TEMPLATE_DASHBOARD = 'dashboard/index.html.twig';

    /** The dashboard lists this many of the weakest topics. */
    private const int WEAKEST_TOPICS = 3;

    /** The posted setup of the short training run that the welcome and the last next step start. */
    private const array TRAINING_FIELDS = [
        QuizSetupParser::FIELD_MODE => AttemptMode::Training->value,
        QuizSetupParser::FIELD_LENGTH => QuizSetup::DEFAULT_LENGTH,
    ];

    /**
     * Takes the session's attempt holder, the attempt repository, the summary builder, the next-step rule and the
     * clock.
     *
     * @param ActiveAttempt $activeAttempt
     * @param AttemptRepository $attemptRepository
     * @param DashboardSummaryBuilder $summaryBuilder
     * @param NextStepChooser $nextStepChooser
     * @param ClockInterface $clock
     */
    public function __construct(
        private readonly ActiveAttempt $activeAttempt,
        private readonly AttemptRepository $attemptRepository,
        private readonly DashboardSummaryBuilder $summaryBuilder,
        private readonly NextStepChooser $nextStepChooser,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Renders the dashboard: the open quiz (Resume for one that this session does not hold, "Save expired result" for a
     * timed exam past its deadline), the progress and the next step. Only the user's own data counts. It writes nothing.
     *
     * @param User $user
     *
     * @return Response
     */
    #[Route('/', name: self::ROUTE_DASHBOARD, methods: [Request::METHOD_GET])]
    public function index(#[CurrentUser] User $user): Response
    {
        $sessionAttempt = $this->activeAttempt->find($user);
        $openAttempt = $this->attemptRepository->findNewestActive($user);
        $now = $this->clock->now();
        $summary = $this->summaryBuilder->build($user);
        $nextStep = $this->nextStepChooser->choose($summary, $now);
        $weakestTopics = $summary->weakestTopics(self::WEAKEST_TOPICS);
        $examMinSeen = $this->nextStepChooser->examMinSeen($summary);

        return $this->render(
            self::TEMPLATE_DASHBOARD,
            [
                'session_attempt' => $sessionAttempt,
                'open_attempt' => $openAttempt,
                'now' => $now,
                'summary' => $summary,
                'next_step' => $nextStep,
                'weakest_topics' => $weakestTopics,
                'training_fields' => self::TRAINING_FIELDS,
                'training_length' => QuizSetup::DEFAULT_LENGTH,
                'review_length' => ReviewRules::DEFAULT_REVIEW_LENGTH,
                'drill_length' => DrillRules::DEFAULT_DRILL_LENGTH,
                'pass_mark' => ExamRules::PASS_MARK_PERCENT,
                'pass_score' => ExamRules::PASS_SCORE,
                'score_scale' => ExamRules::SCORE_SCALE,
                'recent_days' => StatsBuilder::RECENT_DAYS,
                'min_questions' => ReadinessRules::MIN_QUESTIONS,
                'exam_pause_days' => NextStepChooser::EXAM_PAUSE_DAYS,
                'exam_min_seen' => $examMinSeen,
                'timed_exam_length' => ExamRules::TIMED_EXAM_LENGTH,
                'timed_exam_minutes' => ExamRules::TIMED_EXAM_MINUTES,
            ],
        );
    }
}
