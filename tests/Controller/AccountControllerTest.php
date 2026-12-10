<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\UserFactoryTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class AccountControllerTest extends WebTestCase
{
    use MigratedDatabaseTrait;
    use UserFactoryTrait;

    private const string WRONG_PASSWORD = 'wrong horse battery staple';

    private const string NEW_PASSWORD = 'a brand new password';

    private const string FORCED = 'first-login';

    private const string LIMITER_POOL = 'cache.password_change_limiter';

    private const int LIMIT = 5;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->resetDatabase($this->client->getKernel());
        self::getContainer()->get('cache.login_throttling')->clear();
        self::getContainer()->get(self::LIMITER_POOL)->clear();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function blockedRequests(): iterable
    {
        yield 'dashboard' => ['GET', '/'];
        yield 'quiz setup' => ['GET', '/quiz/new'];
        yield 'attempts' => ['GET', '/attempts'];
        yield 'stats' => ['GET', '/stats'];
        yield 'quiz start' => ['POST', '/quiz'];
        yield 'login page' => ['GET', '/login'];
    }

    #[DataProvider('blockedRequests')]
    public function testForcedChangeRedirectsEveryOtherPage(string $method, string $path): void
    {
        $this->signInForced();

        $this->client->request($method, $path);

        self::assertResponseRedirects('/account/password');
    }

    public function testForcedChangePageSaysWhyItOpened(): void
    {
        $this->signInForced();

        $this->client->request('GET', '/account/password');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.must-change');
        self::assertSelectorExists('form.password-form input[name="_token"]');
    }

    public function testForcedChangeLeavesTheLogoutOpen(): void
    {
        $this->signInForced();
        $crawler = $this->client->request('GET', '/account/password');

        $this->client->submit($crawler->filter('form.logout-form')->form());

        self::assertResponseRedirects('/login');
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login');
    }

    public function testChangeClearsTheFlagAndKeepsTheUserSignedIn(): void
    {
        $this->signInForced();

        $this->change(self::TEST_PASSWORD, self::NEW_PASSWORD, self::NEW_PASSWORD);

        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.alert-notice', 'Your password was changed.');
        $user = $this->storedUser(self::FORCED);
        self::assertFalse($user->mustChangePassword());
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($hasher->isPasswordValid($user, self::NEW_PASSWORD));
        self::assertFalse($hasher->isPasswordValid($user, self::TEST_PASSWORD));
        $this->client->request('GET', '/stats');
        self::assertResponseIsSuccessful();
    }

    public function testChangeEndsTheOtherSessionsOfTheUser(): void
    {
        $this->testUser($this->entityManager());
        $this->logInWithTheForm($this->client, self::TEST_USERNAME);
        $firstSession = $this->client->getCookieJar()->all();
        $this->client->getCookieJar()->clear();
        $this->logInWithTheForm($this->client, self::TEST_USERNAME);

        $this->change(self::TEST_PASSWORD, self::NEW_PASSWORD, self::NEW_PASSWORD);
        self::assertResponseRedirects('/');
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        $this->client->getCookieJar()->clear();

        foreach ($firstSession as $cookie) {
            $this->client->getCookieJar()->set($cookie);
        }

        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login');
    }

    public function testNormalChangePageHasNoForcedNotice(): void
    {
        $this->client->loginUser($this->testUser($this->entityManager()));

        $this->client->request('GET', '/account/password');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.must-change');
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
    }

    public function testEachFieldShowsItsError(): void
    {
        $this->client->loginUser($this->testUser($this->entityManager()));

        $this->change(self::WRONG_PASSWORD, 'short', 'other');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('#current_password-error', 'The current password is wrong.');
        self::assertSelectorTextContains('#password-error', 'The password needs at least 12 characters.');
        self::assertSelectorTextContains('#password_repeat-error', 'The two passwords differ.');
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($hasher->isPasswordValid($this->storedUser(self::TEST_USERNAME), self::TEST_PASSWORD));
    }

    public function testTheCurrentPasswordIsNoNewPassword(): void
    {
        $this->signInForced();

        $this->change(self::TEST_PASSWORD, self::TEST_PASSWORD, self::TEST_PASSWORD);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('#password-error', 'Choose a new password, not the current one.');
        self::assertTrue($this->storedUser(self::FORCED)->mustChangePassword());
    }

    public function testSixthPostOfAnAccountIn15MinutesIsRefusedWithoutAnyCheck(): void
    {
        $this->client->loginUser($this->testUser($this->entityManager()));

        for ($post = 1; $post <= self::LIMIT; ++$post) {
            $this->change(self::WRONG_PASSWORD, self::NEW_PASSWORD, self::NEW_PASSWORD);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->change(self::TEST_PASSWORD, self::NEW_PASSWORD, self::NEW_PASSWORD);

        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
        self::assertSelectorTextContains('#current_password-error', 'Too many password change attempts. Try again later (the limit counts per 15 minutes).');
        self::assertSelectorExists('#current_password[aria-invalid="true"][aria-describedby="current_password-error"]');
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($hasher->isPasswordValid($this->storedUser(self::TEST_USERNAME), self::TEST_PASSWORD));
        $this->client->loginUser($this->testUser($this->entityManager(), 'other'));
        $this->change(self::TEST_PASSWORD, self::NEW_PASSWORD, self::NEW_PASSWORD);
        self::assertResponseRedirects('/');
    }

    public function testPostWithoutTheTokenIsRefused(): void
    {
        $this->signInForced();

        $this->client->request('POST', '/account/password', [
            'current_password' => self::TEST_PASSWORD,
            'password' => self::NEW_PASSWORD,
            'password_repeat' => self::NEW_PASSWORD,
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertTrue($this->storedUser(self::FORCED)->mustChangePassword());
    }

    private function signInForced(): void
    {
        $this->testUser($this->entityManager(), self::FORCED, mustChangePassword: true);
        $this->logInWithTheForm($this->client, self::FORCED);
        self::assertResponseRedirects('/');
    }

    private function change(string $current, string $password, string $repeat): void
    {
        $crawler = $this->client->request('GET', '/account/password');
        $token = (string)$crawler->filter('form.password-form input[name="_token"]')->attr('value');
        $this->client->request('POST', '/account/password', [
            '_token' => $token,
            'current_password' => $current,
            'password' => $password,
            'password_repeat' => $repeat,
        ]);
    }

    private function storedUser(string $username): User
    {
        $entityManager = $this->entityManager();
        $entityManager->clear();
        $user = $entityManager->getRepository(User::class)->findOneBy(['username' => $username]);
        self::assertNotNull($user);

        return $user;
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
