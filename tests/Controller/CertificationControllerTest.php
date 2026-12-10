<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\CertificationController;
use App\Enum\Certification;
use App\Tests\DatabaseReadTrait;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\UserFactoryTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\RouterInterface;

final class CertificationControllerTest extends WebTestCase
{
    use DatabaseReadTrait;
    use MigratedDatabaseTrait;
    use UserFactoryTrait;

    /** A page of this area that every signed-in user can open; it carries the header. */
    private const string PAGE = '/questions';

    private const string OTHER_USERNAME = 'other';

    private const string MENU_FORM = 'header details.certification-menu form.certification-form';

    private KernelBrowser $client;

    private Connection $connection;

    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->connection = $this->resetDatabase($this->client->getKernel());
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->testUser($this->entityManager, self::OTHER_USERNAME);
        $this->client->loginUser($this->testUser($this->entityManager));
    }

    public function testHeaderOffersEveryCertificationAsAButtonOfOnePostFormWithoutAScript(): void
    {
        $crawler = $this->client->request('GET', self::PAGE);

        self::assertResponseIsSuccessful();
        $form = $crawler->filter(self::MENU_FORM);
        self::assertCount(1, $form);
        self::assertSame('post', $form->attr('method'));
        self::assertSame('/certification', $form->attr('action'));
        self::assertSame('app_questions', $form->filter('input[type="hidden"][name="return_to"]')->attr('value'));
        self::assertSame(['ccar-f', 'ccdv-f'], $form->filter('button[type="submit"][name="certification"]')->extract(['value']));
        self::assertSame(['ccar-f'], $form->filter('button[aria-current="true"]')->extract(['value']));
        self::assertSame('CCAR-F', trim($crawler->filter('details.certification-menu summary span')->first()->text()));
        self::assertSame(['Architect - Foundations CCAR-F', 'Developer - Foundations CCDV-F'], $form->filter('button')->each(static fn (Crawler $button): string => $button->text()));
        self::assertCount(1, $crawler->filter('header details.site-menu .certification-inline form.certification-form'));
        self::assertSelectorNotExists('header script');
        self::assertSelectorNotExists('[style]');
        self::assertSelectorNotExists('script:not([src])');
        self::assertSelectorTextContains('.certification-note', 'Architect - Foundations (CCAR-F)');
    }

    public function testSignedOutPageHasNoSwitch(): void
    {
        $this->client->getCookieJar()->clear();

        $this->client->request('GET', '/login');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('form.certification-form');
    }

    public function testSwitchStoresTheChoiceAndTheNextPageOfTheSameSessionShowsIt(): void
    {
        $this->postSwitch(['certification' => 'ccdv-f', 'return_to' => 'app_questions']);

        self::assertResponseStatusCodeSame(Response::HTTP_SEE_OTHER);
        self::assertResponseRedirects('/questions');
        self::assertSame('ccdv-f', $this->storedCertification(self::TEST_USERNAME));
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSame(['ccdv-f'], $crawler->filter(self::MENU_FORM . ' button[aria-current="true"]')->extract(['value']));
        self::assertSelectorTextContains('.certification-note', 'Developer - Foundations (CCDV-F)');
        self::assertSelectorNotExists('.alert-error');
    }

    public function testSwitchLeavesTheOtherUsersRowAlone(): void
    {
        $this->postSwitch(['certification' => 'ccdv-f']);

        self::assertSame('ccdv-f', $this->storedCertification(self::TEST_USERNAME));
        self::assertSame('ccar-f', $this->storedCertification(self::OTHER_USERNAME));
    }

    public function testGetIsNotAllowedAndWritesNothing(): void
    {
        $this->client->request('GET', '/certification', ['certification' => 'ccdv-f']);

        self::assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED);
        self::assertSame('ccar-f', $this->storedCertification(self::TEST_USERNAME));
    }

    public function testPostWithoutItsTokenIsRefusedAndWritesNothing(): void
    {
        $this->client->request('POST', '/certification', ['certification' => 'ccdv-f']);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', '/certification', ['certification' => 'ccdv-f', '_token' => 'nonsense']);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        self::assertSame('ccar-f', $this->storedCertification(self::TEST_USERNAME));
    }

    public function testSignedOutPostGoesToTheLoginAndWritesNothing(): void
    {
        $this->client->getCookieJar()->clear();

        $this->client->request('POST', '/certification', ['certification' => 'ccdv-f']);

        self::assertResponseRedirects('/login');
        self::assertSame('ccar-f', $this->storedCertification(self::TEST_USERNAME));
    }

    /**
     * @return iterable<string, array{string|list<string>}>
     */
    public static function unknownCodes(): iterable
    {
        yield 'unknown code' => ['ccxx-f'];
        yield 'upper case' => ['CCDV-F'];
        yield 'case name' => ['ClaudeDeveloper'];
        yield 'empty' => [''];
        yield 'a list' => [['ccdv-f']];
    }

    /**
     * @param string|list<string> $code
     */
    #[DataProvider('unknownCodes')]
    public function testUnknownCodeWritesNothingAndSaysSo(string|array $code): void
    {
        $this->postSwitch(['certification' => $code, 'return_to' => 'app_questions']);

        self::assertResponseRedirects('/questions');
        self::assertSame('ccar-f', $this->storedCertification(self::TEST_USERNAME));
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-error', Certification::MESSAGE_UNKNOWN);
    }

    /**
     * @return iterable<string, array{string|list<string>}>
     */
    public static function foreignReturnTargets(): iterable
    {
        yield 'a URL' => ['https://evil.example/'];
        yield 'a scheme-relative URL' => ['//evil.example'];
        yield 'a path' => ['/questions'];
        yield 'a route outside the list' => ['app_logout'];
        yield 'a route with a parameter' => ['app_question_show'];
        yield 'empty' => [''];
        yield 'a list' => [['app_questions']];
    }

    /**
     * @param string|list<string> $returnTo
     */
    #[DataProvider('foreignReturnTargets')]
    public function testReturnTargetOutsideTheListGoesToTheDashboard(string|array $returnTo): void
    {
        $this->postSwitch(['certification' => 'ccdv-f', 'return_to' => $returnTo]);

        self::assertResponseStatusCodeSame(Response::HTTP_SEE_OTHER);
        self::assertResponseRedirects('/');
        self::assertSame('ccdv-f', $this->storedCertification(self::TEST_USERNAME));
    }

    public function testEveryReturnRouteThatExistsIsAPageWithoutParameters(): void
    {
        $routes = self::getContainer()->get(RouterInterface::class)->getRouteCollection();
        $paths = [];

        foreach (CertificationController::RETURN_ROUTES as $name) {
            $route = $routes->get($name);

            if (null !== $route) {
                self::assertSame([], $route->compile()->getPathVariables(), $name);
                self::assertContains('GET', $route->getMethods(), $name);
                $this->postSwitch(['certification' => 'ccar-f', 'return_to' => $name]);
                self::assertResponseRedirects($route->getPath());
                $paths[] = $route->getPath();
            }
        }

        self::assertContains('/', $paths);
        self::assertContains('/quiz/new', $paths);
        self::assertContains('/questions', $paths);
    }

    public function testHeaderFormOfThePageReturnsToThatPage(): void
    {
        $crawler = $this->client->request('GET', self::PAGE);
        $form = $crawler->filter(self::MENU_FORM . ' button[value="ccdv-f"]')->form();

        $this->client->submit($form);

        self::assertResponseRedirects('/questions');
        self::assertSame('ccdv-f', $this->storedCertification(self::TEST_USERNAME));
    }

    /**
     * Posts the switch with the token of the header form.
     *
     * @param array<string, string|list<string>> $fields
     */
    private function postSwitch(array $fields): void
    {
        $crawler = $this->client->request('GET', self::PAGE);
        $token = (string)$crawler->filter(self::MENU_FORM . ' input[name="_token"]')->attr('value');
        $this->client->request('POST', '/certification', ['_token' => $token] + $fields);
    }

    private function storedCertification(string $username): string
    {
        $value = $this->connection->fetchOne('SELECT certification FROM app_user WHERE username = ?', [$username]);
        self::assertIsString($value);

        return $value;
    }
}
