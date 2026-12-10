<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Enum\ReadinessState;
use App\Quiz\QuizSetup;
use App\Repository\AttemptRepository;
use App\Repository\RoadmapTickRepository;
use App\Repository\StatsRepository;
use App\Roadmap\Roadmap;
use App\Roadmap\RoadmapLoader;
use App\Roadmap\RoadmapProgress;
use App\Roadmap\RoadmapTicker;
use App\Stats\StatsBuilder;
use App\Stats\TopicStats;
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
 * The read-only roadmap page of the signed-in user's certification, and the POST that marks one of its items as done
 * or as not done.
 */
final class RoadmapController extends AbstractController
{
    public const string ROUTE_ROADMAP = 'app_roadmap';

    public const string ROUTE_TICK = 'app_roadmap_tick';

    public const string CSRF_TICK = 'roadmap-tick';

    public const string FIELD_ITEM = 'item';

    public const string FIELD_DONE = 'done';

    public const string VALUE_DONE = '1';

    public const string VALUE_NOT_DONE = '0';

    public const string MESSAGE_UNKNOWN_ITEM = 'This roadmap has no such item.';

    private const string TEMPLATE_ROADMAP = 'roadmap/index.html.twig';

    /** The page anchor of a stage is this prefix and the stage key. */
    private const string STAGE_ANCHOR_PREFIX = 'stage-';

    private const string PARAM_FRAGMENT = '_fragment';

    /**
     * Takes the roadmap reader, the marks, the statistics behind the practice rows, the attempt repository and the
     * clock.
     *
     * @param RoadmapLoader $roadmapLoader
     * @param RoadmapTickRepository $tickRepository
     * @param RoadmapTicker $roadmapTicker
     * @param StatsRepository $statsRepository
     * @param StatsBuilder $statsBuilder
     * @param AttemptRepository $attemptRepository
     * @param ClockInterface $clock
     */
    public function __construct(
        private readonly RoadmapLoader $roadmapLoader,
        private readonly RoadmapTickRepository $tickRepository,
        private readonly RoadmapTicker $roadmapTicker,
        private readonly StatsRepository $statsRepository,
        private readonly StatsBuilder $statsBuilder,
        private readonly AttemptRepository $attemptRepository,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Shows the stages of the selected certification's roadmap with the user's marks, and the practice state of each
     * of its domains; it writes nothing.
     *
     * @param User $user
     *
     * @return Response
     */
    #[Route('/roadmap', name: self::ROUTE_ROADMAP, methods: [Request::METHOD_GET])]
    public function roadmap(#[CurrentUser] User $user): Response
    {
        $certification = $user->getCertification();
        $roadmap = $this->roadmapLoader->load($certification);
        $doneKeys = $this->tickRepository->findDoneKeys($user, $certification);
        $progress = new RoadmapProgress($doneKeys);
        $events = $this->statsRepository->answerEvents($user, $certification);
        $topics = $this->statsBuilder->topics($user, $certification, $events);
        $readyCount = $this->readyCount($topics);
        $openAttempt = $this->attemptRepository->findNewestActive($user);
        $now = $this->clock->now();

        return $this->render(
            self::TEMPLATE_ROADMAP,
            [
                'certification' => $certification,
                'roadmap' => $roadmap,
                'progress' => $progress,
                'topics' => $topics,
                'ready_count' => $readyCount,
                'practice_length' => QuizSetup::DEFAULT_LENGTH,
                'open_attempt' => $openAttempt,
                'now' => $now,
            ],
        );
    }

    /**
     * Marks the posted item of the user's roadmap as done ("1") or as not done ("0"); a stale certification, an
     * unknown item or another value writes nothing.
     *
     * @param Request $request
     * @param User $user
     *
     * @return RedirectResponse
     */
    #[Route('/roadmap/tick', name: self::ROUTE_TICK, methods: [Request::METHOD_POST])]
    #[IsCsrfTokenValid(self::CSRF_TICK)]
    public function tick(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $certification = $user->getCertification();
        $isStale = CertificationField::isStale($request->request, $certification);
        $itemKey = InputText::of($request->request, self::FIELD_ITEM);
        $doneValue = InputText::of($request->request, self::FIELD_DONE);
        $isKnownValue = in_array($doneValue, [self::VALUE_DONE, self::VALUE_NOT_DONE], strict: true);
        $isDone = (self::VALUE_DONE === $doneValue);
        $roadmap = $this->roadmapLoader->load($certification);
        $hasItem = $roadmap->hasItem($itemKey);

        return match (true) {
            $isStale => $this->refuse(CertificationField::MESSAGE_STALE),
            (false === $hasItem), (false === $isKnownValue) => $this->refuse(self::MESSAGE_UNKNOWN_ITEM),
            default => $this->store($user, $roadmap, $itemKey, $isDone),
        };
    }

    /**
     * Returns the number of domains whose readiness estimate says "ready".
     *
     * @param list<TopicStats> $topics
     *
     * @return int
     */
    private function readyCount(array $topics): int
    {
        $result = 0;

        foreach ($topics as $topic) {
            $result += (ReadinessState::Ready === $topic->readiness->state) ? 1 : 0;
        }

        return $result;
    }

    /**
     * Refuses the mark with a message, without any write.
     *
     * @param string $message
     *
     * @return RedirectResponse
     */
    private function refuse(string $message): RedirectResponse
    {
        $this->addFlash(QuizController::FLASH_ERROR, $message);

        return $this->redirectToRoute(self::ROUTE_ROADMAP, status: Response::HTTP_SEE_OTHER);
    }

    /**
     * Stores or deletes the user's mark of the item and returns to the item's stage on the page.
     *
     * @param User $user
     * @param Roadmap $roadmap
     * @param string $itemKey
     * @param bool $isDone
     *
     * @return RedirectResponse
     */
    private function store(User $user, Roadmap $roadmap, string $itemKey, bool $isDone): RedirectResponse
    {
        $this->roadmapTicker->tick($user, $roadmap->certification, $itemKey, $isDone);
        $stageKey = $roadmap->stageOf($itemKey)?->key;
        $anchorPrefix = self::STAGE_ANCHOR_PREFIX;
        $parameters = [self::PARAM_FRAGMENT => "{$anchorPrefix}{$stageKey}"];

        return $this->redirectToRoute(self::ROUTE_ROADMAP, $parameters, Response::HTTP_SEE_OTHER);
    }
}
