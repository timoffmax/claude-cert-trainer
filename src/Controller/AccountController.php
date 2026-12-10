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
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

/**
 * The "Change password" page of the signed-in user; while an account must change its password, every other page
 * leads here. The posts of one account are rate limited (docs/accounts.md "Accounts").
 */
final class AccountController extends AbstractController
{
    public const string ROUTE_PASSWORD = 'app_account_password';

    public const string ROUTE_PASSWORD_SAVE = 'app_account_password_save';

    public const string CSRF_PASSWORD = 'account-password';

    /** The firewall's form login: the authenticator that Security::login() signs the user in again with. */
    private const string AUTHENTICATOR = 'form_login';

    private const string FIREWALL = 'main';

    private const string TEMPLATE = 'account/password.html.twig';

    private const string MESSAGE_CHANGED = 'Your password was changed.';

    private const string ERROR_LIMITED = 'Too many password change attempts. Try again later (the limit counts per %s).';

    /**
     * Takes the form parser, the account manager, the security helper, the per-account limiter and its interval.
     *
     * @param AccountFormParser $formParser
     * @param AccountManager $accountManager
     * @param Security $security
     * @param RateLimiterFactoryInterface $passwordChangeLimiter
     * @param string $limitInterval
     */
    public function __construct(
        private readonly AccountFormParser $formParser,
        private readonly AccountManager $accountManager,
        private readonly Security $security,
        private readonly RateLimiterFactoryInterface $passwordChangeLimiter,
        #[Autowire(param: 'app.password_change_limit_interval')]
        private readonly string $limitInterval,
    ) {
    }

    /**
     * Renders the form: the current password, the new one and its repeat.
     *
     * @param User $user
     *
     * @return Response
     */
    #[Route('/account/password', name: self::ROUTE_PASSWORD, methods: [Request::METHOD_GET])]
    public function form(#[CurrentUser] User $user): Response
    {
        return $this->renderPage($user, [], Response::HTTP_OK);
    }

    /**
     * Stores the new password and signs the user in again (a new session id, so the session stays valid with the new
     * hash); or shows the form again with an error per field, or answers 429 once the account's limit is used up.
     *
     * @param Request $request
     * @param User $user
     *
     * @return Response
     */
    #[Route('/account/password', name: self::ROUTE_PASSWORD_SAVE, methods: [Request::METHOD_POST])]
    #[IsCsrfTokenValid(self::CSRF_PASSWORD)]
    public function save(Request $request, #[CurrentUser] User $user): Response
    {
        $isAccepted = $this->consumeAttempt($user);
        $limitedError = sprintf(self::ERROR_LIMITED, $this->limitInterval);

        return match ($isAccepted) {
            true => $this->savePosted($request, $user),
            false => $this->renderPage($user, [AccountFormParser::FIELD_CURRENT_PASSWORD => $limitedError], Response::HTTP_TOO_MANY_REQUESTS),
        };
    }

    /**
     * Renders the form with the field errors; a forced change says why the page opened.
     *
     * @param User $user
     * @param array<string, string> $errors
     * @param int $status
     *
     * @return Response
     */
    private function renderPage(User $user, array $errors, int $status): Response
    {
        $response = new Response(status: $status);
        $mustChange = $user->mustChangePassword();

        return $this->render(
            self::TEMPLATE,
            [
                'must_change' => $mustChange,
                'errors' => $errors,
                'csrf_id' => self::CSRF_PASSWORD,
                'password_min_length' => AccountRules::PASSWORD_MIN_LENGTH,
            ],
            $response,
        );
    }

    /**
     * Counts one "Change password" post of the account; returns false once its limit is used up.
     *
     * @param User $user
     *
     * @return bool
     */
    private function consumeAttempt(User $user): bool
    {
        $userId = (int)$user->getId();
        $limiter = $this->passwordChangeLimiter->create((string)$userId);
        $limit = $limiter->consume();

        return $limit->isAccepted();
    }

    /**
     * Checks the posted form, then changes the password or shows the form again with its errors.
     *
     * @param Request $request
     * @param User $user
     *
     * @return Response
     */
    private function savePosted(Request $request, User $user): Response
    {
        $parsed = $this->formParser->parsePasswordChange($request->request, $user);
        $password = $parsed->password;

        return match (null === $password) {
            true => $this->renderPage($user, $parsed->errors, Response::HTTP_UNPROCESSABLE_ENTITY),
            false => $this->changePassword($user, $password),
        };
    }

    /**
     * Stores the new password, signs the user in again and opens the dashboard with a note.
     *
     * @param User $user
     * @param string $password
     *
     * @return RedirectResponse
     */
    private function changePassword(User $user, #[SensitiveParameter] string $password): RedirectResponse
    {
        $this->accountManager->changePassword($user, $password);
        $this->security->login($user, self::AUTHENTICATOR, self::FIREWALL);
        $this->addFlash(QuizController::FLASH_NOTICE, self::MESSAGE_CHANGED);

        return $this->redirectToRoute(DashboardController::ROUTE_DASHBOARD);
    }
}
