<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\EventListener\SecurityHeadersListener;
use App\Tests\MigratedDatabaseTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class SecurityHeadersTest extends WebTestCase
{
    use MigratedDatabaseTrait;

    private const string OWN_POLICY = "default-src 'self'";

    public function testLoginPageSendsTheSecurityHeaders(): void
    {
        $client = self::createClient();
        $this->resetDatabase($client->getKernel());

        $client->request('GET', '/login');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Security-Policy', SecurityHeadersListener::CONTENT_SECURITY_POLICY);
        self::assertResponseHeaderSame('X-Content-Type-Options', SecurityHeadersListener::CONTENT_TYPE_OPTIONS);
        self::assertResponseHeaderSame('Referrer-Policy', SecurityHeadersListener::REFERRER_POLICY);
    }

    public function testDebugErrorPageHasNoContentSecurityPolicyButKeepsNosniff(): void
    {
        $client = self::createClient();
        $client->request('GET', '/no-such-page');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertFalse($client->getResponse()->headers->has('Content-Security-Policy'));
        self::assertResponseHeaderSame('X-Content-Type-Options', SecurityHeadersListener::CONTENT_TYPE_OPTIONS);
    }

    public function testHeaderThatTheResponseSetStays(): void
    {
        $response = new Response();
        $response->headers->set('Content-Security-Policy', self::OWN_POLICY);
        $kernel = self::createStub(HttpKernelInterface::class);
        $event = new ResponseEvent($kernel, new Request(), HttpKernelInterface::MAIN_REQUEST, $response);

        new SecurityHeadersListener()->onKernelResponse($event);

        self::assertSame(self::OWN_POLICY, $response->headers->get('Content-Security-Policy'));
        self::assertSame(SecurityHeadersListener::CONTENT_TYPE_OPTIONS, $response->headers->get('X-Content-Type-Options'));
        self::assertSame(SecurityHeadersListener::REFERRER_POLICY, $response->headers->get('Referrer-Policy'));
    }
}
