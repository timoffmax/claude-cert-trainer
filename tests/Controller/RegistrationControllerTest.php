<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Tests\DatabaseReadTrait;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\UserFactoryTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class RegistrationControllerTest extends WebTestCase
{
    use DatabaseReadTrait;
    use MigratedDatabaseTrait;
    use UserFactoryTrait;

    private const string SWITCH = 'REGISTRATION_ENABLED';

    private const string LIMITER_POOL = 'cache.registration_limiter';

    private const string NEW_PASSWORD = 'a long enough password';

    private const int LIMIT = 5;

    private KernelBrowser $client;

    private Connection $connection;

    private ?string $savedSwitch = null;

    protected function setUp(): void
    {
        $value = $_ENV[self::SWITCH] ?? null;
        $this->savedSwitch = is_string($value) ? $value : null;
    }

    protected function tearDown(): void
    {
        $this->setSwitch($this->savedSwitch);
        parent::tearDown();
    }

    public function testFormHasTheFieldsAndTheToken(): void
    {
        $this->open();

        $this->client->request('GET', '/register');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form.register-form input[name="username"]');
        self::assertSelectorExists('form.register-form input[name="password"][type="password"]');
        self::assertSelectorExists('form.register-form input[name="password_repeat"][type="password"]');
        self::assertSelectorExists('form.register-form input[name="_token"]');
        self::assertSelectorNotExists('form.register-form input[aria-invalid]');
    }

    public function testLoginPageLinksToTheSignUpPage(): void
    {
        $this->open();

        $this->client->request('GET', '/login');

        self::assertSelectorExists('.register-link a[href="/register"]');
    }

    public function testNewAccountIsStoredLowerCaseAndSignedIn(): void
    {
        $this->open();

        $this->register(' New.User_1 ', self::NEW_PASSWORD, self::NEW_PASSWORD);

        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.signed-in-as', 'new.user_1');
        self::assertSelectorTextContains('.alert-notice', 'Your account is ready.');
        $user = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['username' => 'new.user_1']);
        self::assertNotNull($user);
        self::assertSame([User::ROLE_USER], $user->getRoles());
        self::assertSame('[]', $this->connection->fetchOne("SELECT roles FROM app_user WHERE username = 'new.user_1'"));
        self::assertFalse($user->mustChangePassword());
        self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, self::NEW_PASSWORD));
    }

    public function testEachFieldShowsItsError(): void
    {
        $this->open();
        $this->client->request('GET', '/register');
        self::assertSelectorExists('#username[aria-describedby="username-hint"]');

        $this->register('No', 'short', 'other');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('#username-error', 'The user name needs 3 to 32 characters');
        self::assertSelectorExists('#username[aria-invalid="true"][aria-describedby="username-error"]');
        self::assertSelectorNotExists('#username-hint');
        self::assertSelectorTextContains('#password-error', 'The password needs at least 12 characters.');
        self::assertSelectorTextContains('#password_repeat-error', 'The two passwords differ.');
        self::assertInputValueSame('username', 'No');
        self::assertSame('', $this->client->getCrawler()->filter('input[name="password"]')->attr('value') ?? '');
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM app_user'));
    }

    public function testTakenUserNameIsRefusedInAnyCase(): void
    {
        $this->open();
        $this->testUser(self::getContainer()->get(EntityManagerInterface::class));

        $this->register('TESTER', self::NEW_PASSWORD, self::NEW_PASSWORD);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('#username-error', 'This user name is taken.');
        self::assertSame(1, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM app_user'));
    }

    public function testPostWithoutTheTokenIsRefused(): void
    {
        $this->open();

        $this->client->request('POST', '/register', ['username' => 'someone', 'password' => self::NEW_PASSWORD, 'password_repeat' => self::NEW_PASSWORD]);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM app_user'));
    }

    public function testSixthPostOfAnHourIsLimited(): void
    {
        $this->open();

        for ($post = 1; $post <= self::LIMIT; ++$post) {
            $this->register('x', 'short', 'short');
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->register('valid-name', self::NEW_PASSWORD, self::NEW_PASSWORD);

        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
        self::assertSelectorTextContains('#username-error', 'Too many sign-up attempts from this address. Try again later (the limit counts per 1 hour).');
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM app_user'));
    }

    public function testIpv6AddressesOfOneNetworkShareTheLimit(): void
    {
        $this->open();

        for ($post = 1; $post <= self::LIMIT; ++$post) {
            $this->register('x', 'short', 'short', "2001:db8:1:2::{$post}");
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->register('valid-name', self::NEW_PASSWORD, self::NEW_PASSWORD, '2001:db8:1:2:aaaa:bbbb:cccc:dddd');
        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);

        $this->register('x', 'short', 'short', '2001:db8:1:3::1');
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM app_user'));
    }

    public function testNameTakenByAnotherSignUpAfterTheCheckIsShownAsTaken(): void
    {
        $this->open();
        $this->client->disableReboot();
        $connection = $this->connection;
        $racer = new readonly class($connection) {
            public function __construct(private Connection $connection)
            {
            }

            public function prePersist(PrePersistEventArgs $args): void
            {
                if ($args->getObject() instanceof User) {
                    $this->connection->executeStatement("INSERT INTO app_user (username, password, roles, must_change_password, created_at) VALUES ('racer', 'hash', '[]', 0, '2026-12-08 09:00:00')");
                }
            }
        };
        self::getContainer()->get(EntityManagerInterface::class)->getEventManager()->addEventListener([Events::prePersist], $racer);

        $this->register('Racer', self::NEW_PASSWORD, self::NEW_PASSWORD);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('#username-error', 'This user name is taken.');
        self::assertInputValueSame('username', 'Racer');
        self::assertSelectorNotExists('.signed-in-as');
        self::assertSame(1, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM app_user'));
    }

    public function testSignedInUserGoesToTheDashboard(): void
    {
        $this->open();
        $this->client->loginUser($this->testUser(self::getContainer()->get(EntityManagerInterface::class)));

        $this->client->request('GET', '/register');
        self::assertResponseRedirects('/');

        $this->client->request('POST', '/register', ['username' => 'someone', 'password' => self::NEW_PASSWORD, 'password_repeat' => self::NEW_PASSWORD]);
        self::assertResponseRedirects('/');
        self::assertSame(1, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM app_user'));
    }

    public function testSwitchedOffSignUpIsNotFoundAndNotLinked(): void
    {
        $this->open(enabled: false);

        $this->client->request('GET', '/register');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->client->request('POST', '/register', ['username' => 'someone', 'password' => self::NEW_PASSWORD, 'password_repeat' => self::NEW_PASSWORD]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.register-link');
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM app_user'));
    }

    private function open(bool $enabled = true): void
    {
        $this->setSwitch($enabled ? '1' : '0');
        $this->client = self::createClient();
        $this->connection = $this->resetDatabase($this->client->getKernel());
        self::getContainer()->get(self::LIMITER_POOL)->clear();
    }

    private function setSwitch(?string $value): void
    {
        if (null === $value) {
            unset($_ENV[self::SWITCH], $_SERVER[self::SWITCH]);
        }

        if (null !== $value) {
            $_ENV[self::SWITCH] = $value;
            $_SERVER[self::SWITCH] = $value;
        }
    }

    private function register(string $username, string $password, string $repeat, string $clientIp = '127.0.0.1'): void
    {
        $this->client->request('POST', '/register', [
            '_token' => $this->registerToken(),
            'username' => $username,
            'password' => $password,
            'password_repeat' => $repeat,
        ], server: ['REMOTE_ADDR' => $clientIp]);
    }

    private function registerToken(): string
    {
        $crawler = $this->client->request('GET', '/register');

        return (string)$crawler->filter('form.register-form input[name="_token"]')->attr('value');
    }
}
