<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Controller\AccountController;
use App\Controller\SecurityController;
use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Sends an account that must change its password to the "Change password" page from every other route; the logout
 * stays open. Static files never reach the kernel: the web server serves them from public/.
 */
final readonly class PasswordChangeListener
{
    /** After the firewall (priority 8), so that the signed-in user is known. */
    public const int PRIORITY = 0;

    private const string ROUTE_ATTRIBUTE = '_route';

    private const array OPEN_ROUTES = [
        AccountController::ROUTE_PASSWORD,
        AccountController::ROUTE_PASSWORD_SAVE,
        SecurityController::ROUTE_LOGOUT,
    ];

    /**
     * Takes the security helper and the URL generator.
     *
     * @param Security $security
     * @param UrlGeneratorInterface $urlGenerator
     */
    public function __construct(
        private Security $security,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * Redirects a main request to the password page while the signed-in user must change the password.
     *
     * @param RequestEvent $event
     *
     * @return void
     */
    #[AsEventListener(event: KernelEvents::REQUEST, priority: self::PRIORITY)]
    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $route = $request->attributes->get(self::ROUTE_ATTRIBUTE);
        $isOpenRoute = in_array($route, self::OPEN_ROUTES, strict: true);
        $isChecked = $event->isMainRequest() && (false === $isOpenRoute);

        if ($isChecked && $this->mustChangePassword()) {
            $url = $this->urlGenerator->generate(AccountController::ROUTE_PASSWORD);
            $response = new RedirectResponse($url);
            $event->setResponse($response);
        }
    }

    /**
     * Tells whether a user is signed in whose account must change its password.
     *
     * @return bool
     */
    private function mustChangePassword(): bool
    {
        $user = $this->security->getUser();

        return (($user instanceof User) && $user->mustChangePassword());
    }
}
