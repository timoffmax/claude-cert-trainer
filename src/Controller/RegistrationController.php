<?php

declare(strict_types=1);

namespace App\Controller;

use App\Account\AccountFormParser;
use App\Account\AccountManager;
use App\Account\AccountRules;
use App\Entity\User;
use SensitiveParameter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The public sign-up page: a new account with ROLE_USER, signed in at once. REGISTRATION_ENABLED=0 hides it (404),
 * and the posts of one client network are rate limited (docs/accounts.md "Accounts").
 */
final class RegistrationController extends AbstractController
{
    public const string ROUTE_FORM = 'app_register';

    public const string ROUTE_SUBMIT = 'app_register_submit';

    public const string CSRF_REGISTER = 'register';

    public const string FIELD_TOKEN = '_token';

    /** The firewall's form login: the authenticator that Security::login() signs the new user in with. */
    private const string AUTHENTICATOR = 'form_login';

    private const string FIREWALL = 'main';

    /** Any IP address of the client; a request without one shares this key. */
    private const string UNKNOWN_CLIENT = 'unknown';

    /** The IPv4 bytes that the limit key drops: none, so each IPv4 address has its own limit. */
    private const int IPV4_HIDDEN_BYTES = 0;

    /** The IPv6 bytes that the limit key drops: the interface half, so one /64 network shares one limit. */
    private const int IPV6_HIDDEN_BYTES = 8;

    private const string TEMPLATE = 'security/register.html.twig';

    private const string ERROR_LIMITED = 'Too many sign-up attempts from this address. Try again later (the limit counts per %s).';

    private const string MESSAGE_WELCOME = 'Your account is ready. Welcome!';

    /**
     * Takes the form parser, the account manager, the security helper, the limiter, its interval and the on/off switch.
     *
     * @param AccountFormParser $formParser
     * @param AccountManager $accountManager
     * @param Security $security
     * @param RateLimiterFactoryInterface $registrationLimiter
     * @param string $limitInterval
     * @param bool $isEnabled
     */
    public function __construct(
        private readonly AccountFormParser $formParser,
        private readonly AccountManager $accountManager,
        private readonly Security $security,
        private readonly RateLimiterFactoryInterface $registrationLimiter,
        #[Autowire(param: 'app.registration_limit_interval')]
        private readonly string $limitInterval,
        #[Autowire(param: 'app.registration_enabled')]
        private readonly bool $isEnabled,
    ) {
    }

    /**
     * Renders the empty sign-up form; a signed-in user goes to the dashboard.
     *
     * @return Response
     */
    #[Route('/register', name: self::ROUTE_FORM, methods: [Request::METHOD_GET])]
    public function form(): Response
    {
        $this->refuseWhenDisabled();
        $isSignedIn = (null !== $this->getUser());

        return match ($isSignedIn) {
            true => $this->redirectToRoute(DashboardController::ROUTE_DASHBOARD),
            false => $this->renderPage('', [], Response::HTTP_OK),
        };
    }

    /**
     * Creates the account, signs the new user in and opens the dashboard; or shows the form again with an error per
     * field, or the rate limit error. A signed-in user goes to the dashboard without any write.
     *
     * @param Request $request
     *
     * @return Response
     */
    #[Route('/register', name: self::ROUTE_SUBMIT, methods: [Request::METHOD_POST])]
    public function submit(Request $request): Response
    {
        $this->refuseWhenDisabled();
        $isSignedIn = (null !== $this->getUser());

        return match ($isSignedIn) {
            true => $this->redirectToRoute(DashboardController::ROUTE_DASHBOARD),
            false => $this->submitChecked($request),
        };
    }

    /**
     * Answers 404 while REGISTRATION_ENABLED is 0.
     *
     * @return void
     */
    private function refuseWhenDisabled(): void
    {
        if (false === $this->isEnabled) {
            throw $this->createNotFoundException();
        }
    }

    /**
     * Renders the sign-up form with the typed user name (never a password) and the field errors.
     *
     * @param string $username
     * @param array<string, string> $errors
     * @param int $status
     *
     * @return Response
     */
    private function renderPage(string $username, array $errors, int $status): Response
    {
        $response = new Response(status: $status);

        return $this->render(
            self::TEMPLATE,
            [
                'username' => $username,
                'errors' => $errors,
                'csrf_id' => self::CSRF_REGISTER,
                'username_min_length' => AccountRules::USERNAME_MIN_LENGTH,
                'username_max_length' => AccountRules::USERNAME_MAX_LENGTH,
                'password_min_length' => AccountRules::PASSWORD_MIN_LENGTH,
            ],
            $response,
        );
    }

    /**
     * Checks the CSRF token (403 without a valid one), then the rate limit, then the form.
     *
     * @param Request $request
     *
     * @return Response
     */
    private function submitChecked(Request $request): Response
    {
        $token = $request->request->getString(self::FIELD_TOKEN);
        $isTokenValid = $this->isCsrfTokenValid(self::CSRF_REGISTER, $token);

        if (false === $isTokenValid) {
            throw new AccessDeniedHttpException();
        }

        $isAccepted = $this->consumeAttempt($request);

        return match ($isAccepted) {
            true => $this->register($request),
            false => $this->renderLimited($request),
        };
    }

    /**
     * Counts one sign-up post of the client's network; returns false once the limit of the interval is used up.
     *
     * @param Request $request
     *
     * @return bool
     */
    private function consumeAttempt(Request $request): bool
    {
        $clientNetwork = $this->clientNetwork($request);
        $limiter = $this->registrationLimiter->create($clientNetwork);
        $limit = $limiter->consume();

        return $limit->isAccepted();
    }

    /**
     * Returns the limit key of the client: its IPv4 address or its IPv6 /64 network (privacy addresses change only
     * the last 64 bits); Symfony's login throttling also limits an IPv6 client by its /64 network.
     *
     * @param Request $request
     *
     * @return string
     */
    private function clientNetwork(Request $request): string
    {
        $clientIp = $request->getClientIp();
        $result = self::UNKNOWN_CLIENT;

        if (null !== $clientIp) {
            $result = IpUtils::anonymize($clientIp, self::IPV4_HIDDEN_BYTES, self::IPV6_HIDDEN_BYTES);
        }

        return $result;
    }

    /**
     * Shows the form again with the rate limit error and status 429, without any check or write.
     *
     * @param Request $request
     *
     * @return Response
     */
    private function renderLimited(Request $request): Response
    {
        $typedUsername = $request->request->getString(AccountFormParser::FIELD_USERNAME);
        $limitedError = sprintf(self::ERROR_LIMITED, $this->limitInterval);

        return $this->renderPage($typedUsername, [AccountFormParser::FIELD_USERNAME => $limitedError], Response::HTTP_TOO_MANY_REQUESTS);
    }

    /**
     * Checks the form, then creates the account and signs the user in, or shows the errors.
     *
     * @param Request $request
     *
     * @return Response
     */
    private function register(Request $request): Response
    {
        $parsed = $this->formParser->parseRegistration($request->request);
        $password = $parsed->password;
        $typedUsername = $request->request->getString(AccountFormParser::FIELD_USERNAME);

        return match (null === $password) {
            true => $this->renderPage($typedUsername, $parsed->errors, Response::HTTP_UNPROCESSABLE_ENTITY),
            false => $this->createAccount($parsed->username, $password, $typedUsername),
        };
    }

    /**
     * Stores the account, signs the new user in (a new session id) and opens the dashboard with a welcome note; a name
     * that another sign-up took meanwhile shows the form again with the "taken" error.
     *
     * @param string $username
     * @param string $password
     * @param string $typedUsername
     *
     * @return Response
     */
    private function createAccount(string $username, #[SensitiveParameter] string $password, string $typedUsername): Response
    {
        $user = $this->accountManager->register($username, $password);

        return match (null === $user) {
            true => $this->renderPage($typedUsername, [AccountFormParser::FIELD_USERNAME => AccountFormParser::ERROR_TAKEN], Response::HTTP_UNPROCESSABLE_ENTITY),
            false => $this->signIn($user),
        };
    }

    /**
     * Signs the new user in and opens the dashboard with a welcome note.
     *
     * @param User $user
     *
     * @return RedirectResponse
     */
    private function signIn(User $user): RedirectResponse
    {
        $this->security->login($user, self::AUTHENTICATOR, self::FIREWALL);
        $this->addFlash(QuizController::FLASH_NOTICE, self::MESSAGE_WELCOME);

        return $this->redirectToRoute(DashboardController::ROUTE_DASHBOARD);
    }
}
