<?php

declare(strict_types=1);

namespace App\Controller;

use LogicException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/**
 * Shows the login form; the firewall handles the login POST and the logout (config/packages/security.yaml).
 */
final class SecurityController extends AbstractController
{
    public const string ROUTE_LOGIN = 'app_login';

    public const string ROUTE_LOGOUT = 'app_logout';

    private const string TEMPLATE_LOGIN = 'security/login.html.twig';

    /**
     * Renders the login form (with the sign-up link while REGISTRATION_ENABLED is 1), or sends a signed-in user to the
     * dashboard.
     *
     * @param AuthenticationUtils $authenticationUtils
     *
     * @return Response
     */
    #[Route('/login', name: self::ROUTE_LOGIN, methods: [Request::METHOD_GET, Request::METHOD_POST])]
    public function login(AuthenticationUtils $authenticationUtils): Response
    {
        $isSignedIn = (null !== $this->getUser());

        return match ($isSignedIn) {
            true => $this->redirectToRoute(DashboardController::ROUTE_DASHBOARD),
            false => $this->renderLoginForm($authenticationUtils),
        };
    }

    /**
     * Never runs: the firewall's logout listener answers a POST with a valid token, and refuses any other.
     *
     * @return never
     */
    #[Route('/logout', name: self::ROUTE_LOGOUT, methods: [Request::METHOD_POST])]
    public function logout(): never
    {
        throw new LogicException('The firewall handles the logout.');
    }

    /**
     * Renders the form with the last user name and the last login error.
     *
     * @param AuthenticationUtils $authenticationUtils
     *
     * @return Response
     */
    private function renderLoginForm(AuthenticationUtils $authenticationUtils): Response
    {
        $error = $authenticationUtils->getLastAuthenticationError();
        $lastUsername = $authenticationUtils->getLastUsername();

        return $this->render(self::TEMPLATE_LOGIN, ['error' => $error, 'last_username' => $lastUsername]);
    }
}
