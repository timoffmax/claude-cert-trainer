<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Enum\Certification;
use App\Support\InputText;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

/**
 * The certification selector of the header: stores the certification the signed-in user trains for.
 */
final class CertificationController extends AbstractController
{
    public const string ROUTE_SELECT = 'app_certification_select';

    public const string CSRF_SELECT = 'certification-select';

    /** The field with the route name of the page to show after the switch; never a URL. */
    public const string FIELD_RETURN_TO = 'return_to';

    /** The pages a switch may return to: each one takes no parameter and shows the selected certification. */
    public const array RETURN_ROUTES = [
        DashboardController::ROUTE_DASHBOARD,
        QuizController::ROUTE_NEW,
        AttemptController::ROUTE_LIST,
        QuestionController::ROUTE_LIST,
        StatsController::ROUTE_STATS,
        ReviewController::ROUTE_REVIEW,
        StatsController::ROUTE_WEAK,
        RoadmapController::ROUTE_ROADMAP,
        ObjectiveController::ROUTE_OBJECTIVES,
    ];

    /**
     * Takes the entity manager that stores the user's choice.
     *
     * @param EntityManagerInterface $entityManager
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Stores the posted certification on the signed-in user and returns to the named page; an unknown code writes
     * nothing, and a page outside RETURN_ROUTES becomes the dashboard.
     *
     * @param Request $request
     * @param User $user
     *
     * @return RedirectResponse
     */
    #[Route('/certification', name: self::ROUTE_SELECT, methods: [Request::METHOD_POST])]
    #[IsCsrfTokenValid(self::CSRF_SELECT)]
    public function select(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $code = InputText::of($request->request, Certification::FIELD);
        $certification = Certification::tryFrom($code);
        $returnTo = InputText::of($request->request, self::FIELD_RETURN_TO);
        $isKnownRoute = in_array($returnTo, self::RETURN_ROUTES, strict: true);
        $route = $isKnownRoute ? $returnTo : DashboardController::ROUTE_DASHBOARD;

        if (null === $certification) {
            $this->addFlash(QuizController::FLASH_ERROR, Certification::MESSAGE_UNKNOWN);
        }

        if (null !== $certification) {
            $user->selectCertification($certification);
            $this->entityManager->flush();
        }

        return $this->redirectToRoute($route, status: Response::HTTP_SEE_OTHER);
    }
}
