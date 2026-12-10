<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Tests\MigratedDatabaseTrait;
use App\Tests\UserFactoryTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class SecurityControllerTest extends WebTestCase
{
    use MigratedDatabaseTrait;
    use UserFactoryTrait;

    private const string WRONG_PASSWORD = 'wrong horse battery staple';

    private const string LOGOUT_BUTTON = 'Log out';

    private const string THROTTLING_POOL = 'cache.login_throttling';

    private const int MAX_ATTEMPTS = 5;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->resetDatabase($this->client->getKernel());
        $pool = self::getContainer()->get(self::THROTTLING_POOL);
        $pool->clear();
        $this->testUser(self::getContainer()->get(EntityManagerInterface::class));
    }

    public function testAnonymousRequestRedirectsToLogin(): void
    {
        $this->client->request('GET', '/');

        self::assertResponseRedirects('/login');
    }

    public function testLoginPageShowsTheForm(): void
    {
        $this->client->request('GET', '/login');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form.login-form input[name="_csrf_token"]');
        self::assertSelectorNotExists('form.logout-form');
    }

    public function testBadPasswordShowsErrorAndKeepsLoginRequired(): void
    {
        $this->logInWithTheForm($this->client, self::TEST_USERNAME, self::WRONG_PASSWORD);

        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-error', 'Invalid credentials.');
        self::assertInputValueSame('_username', self::TEST_USERNAME);

        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login');
    }

    public function testUnknownUserIsRefusedLikeBadPassword(): void
    {
        $this->logInWithTheForm($this->client, 'someone-else', self::TEST_PASSWORD);

        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-error', 'Invalid credentials.');
    }

    public function testGoodLoginOpensDashboard(): void
    {
        $this->logInWithTheForm($this->client, self::TEST_USERNAME, self::TEST_PASSWORD);

        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Dashboard');
        self::assertSelectorTextContains('.signed-in-as', self::TEST_USERNAME);
    }

    public function testLoginIgnoresTheCaseOfTheUserName(): void
    {
        $this->logInWithTheForm($this->client, '  TeStEr ', self::TEST_PASSWORD);

        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.signed-in-as', self::TEST_USERNAME);
    }

    public function testHeaderLinksToTheChangePasswordPage(): void
    {
        $this->logInWithTheForm($this->client, self::TEST_USERNAME, self::TEST_PASSWORD);
        $this->client->followRedirect();

        self::assertSelectorExists('.site-header a[href="/account/password"]');
    }

    public function testLoginPageRedirectsSignedInUserToDashboard(): void
    {
        $this->logInWithTheForm($this->client, self::TEST_USERNAME, self::TEST_PASSWORD);

        $this->client->request('GET', '/login');

        self::assertResponseRedirects('/');
    }

    public function testLoginWithoutCsrfTokenIsRefused(): void
    {
        $this->client->request('POST', '/login', [
            '_username' => self::TEST_USERNAME,
            '_password' => self::TEST_PASSWORD,
        ]);

        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-error', 'Invalid CSRF token.');
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login');
    }

    public function testLogoutByGetIsNotAllowed(): void
    {
        $this->logInWithTheForm($this->client, self::TEST_USERNAME, self::TEST_PASSWORD);

        $this->client->request('GET', '/logout');

        self::assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED);
        $this->assertStillSignedIn();
    }

    public function testLogoutByGetWithValidTokenIsNotAllowed(): void
    {
        $this->logInWithTheForm($this->client, self::TEST_USERNAME, self::TEST_PASSWORD);
        $crawler = $this->client->request('GET', '/');
        $token = $crawler->filter('form.logout-form input[name="_csrf_token"]')->attr('value');

        $this->client->request('GET', '/logout', ['_csrf_token' => $token]);

        self::assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED);
        $this->assertStillSignedIn();
    }

    public function testLogoutPostWithoutCsrfTokenIsRefused(): void
    {
        $this->logInWithTheForm($this->client, self::TEST_USERNAME, self::TEST_PASSWORD);

        $this->client->request('POST', '/logout');

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertStillSignedIn();
    }

    public function testLogoutPostWithWrongCsrfTokenIsRefused(): void
    {
        $this->logInWithTheForm($this->client, self::TEST_USERNAME, self::TEST_PASSWORD);

        $this->client->request('POST', '/logout', ['_csrf_token' => 'not-the-token']);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertStillSignedIn();
    }

    public function testLogoutPostWithCsrfTokenEndsSession(): void
    {
        $this->logInWithTheForm($this->client, self::TEST_USERNAME, self::TEST_PASSWORD);
        $this->client->request('GET', '/');

        $this->client->submitForm(self::LOGOUT_BUTTON);

        self::assertResponseRedirects('/login');
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login');
    }

    public function testSixthAttemptIsThrottledEvenWithGoodPassword(): void
    {
        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; ++$attempt) {
            $this->logInWithTheForm($this->client, self::TEST_USERNAME, self::WRONG_PASSWORD);
            $this->client->followRedirect();
            self::assertSelectorTextContains('.alert-error', 'Invalid credentials.');
        }

        $this->logInWithTheForm($this->client, self::TEST_USERNAME, self::TEST_PASSWORD);

        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-error', 'Too many failed login attempts, please try again in 15 minutes.');
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login');
    }

    public function testGoodLoginResetsFailedAttempts(): void
    {
        for ($attempt = 1; $attempt < self::MAX_ATTEMPTS; ++$attempt) {
            $this->logInWithTheForm($this->client, self::TEST_USERNAME, self::WRONG_PASSWORD);
        }

        $this->logInWithTheForm($this->client, self::TEST_USERNAME, self::TEST_PASSWORD);
        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        $this->client->submitForm(self::LOGOUT_BUTTON);

        $this->logInWithTheForm($this->client, self::TEST_USERNAME, self::WRONG_PASSWORD);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-error', 'Invalid credentials.');
    }

    private function assertStillSignedIn(): void
    {
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form.logout-form');
    }
}
