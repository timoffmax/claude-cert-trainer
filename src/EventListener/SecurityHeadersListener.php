<?php

declare(strict_types=1);

namespace App\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Adds the security headers of deploy/templates/Caddyfile to every response in every environment, so the dev server
 * sends them too. A header that the response already has stays as it is.
 */
final readonly class SecurityHeadersListener
{
    public const string CONTENT_SECURITY_POLICY = "default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'";

    public const string CONTENT_TYPE_OPTIONS = 'nosniff';

    public const string REFERRER_POLICY = 'no-referrer';

    public const array HEADERS = [
        'Content-Security-Policy' => self::CONTENT_SECURITY_POLICY,
        'X-Content-Type-Options' => self::CONTENT_TYPE_OPTIONS,
        'Referrer-Policy' => self::REFERRER_POLICY,
    ];

    /**
     * Sets each security header that the response does not have yet.
     *
     * @param ResponseEvent $event
     *
     * @return void
     */
    #[AsEventListener(event: KernelEvents::RESPONSE)]
    public function onKernelResponse(ResponseEvent $event): void
    {
        $headers = $event->getResponse()->headers;

        foreach (self::HEADERS as $name => $value) {
            if (false === $headers->has($name)) {
                $headers->set($name, $value);
            }
        }
    }
}
