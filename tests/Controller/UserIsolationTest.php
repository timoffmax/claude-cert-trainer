<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Question;
use App\Enum\AttemptMode;
use App\Enum\AttemptStatus;
use App\Tests\AttemptFactoryTrait;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\QuestionFactoryTrait;
use App\Tests\QuizBrowserTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class UserIsolationTest extends WebTestCase
{
    use AttemptFactoryTrait;
    use MigratedDatabaseTrait;
    use QuestionFactoryTrait;
    use QuizBrowserTrait;

    private const string OTHER = 'other';

    private const string ACTIVE_ATTEMPT_KEY = 'quiz.active_attempt_id';

    private const array TRAINING = ['mode' => 'training', 'length' => '5'];

    private EntityManagerInterface $entityManager;

    private Question $question;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->connection = $this->resetDatabase($this->client->getKernel());
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->question = $this->makeQuestion('shared');
        $this->entityManager->persist($this->question);
        $this->entityManager->flush();
        $this->logIn();
    }

    public function testAnotherUsersAttemptHasNoReviewAndIsNotListed(): void
    {
        $other = $this->testUser($this->entityManager, self::OTHER);
        $theirs = $this->storeAttempt($this->entityManager, [[$this->question, ['shared-a']]], user: $other);
        $mine = $this->storeAttempt($this->entityManager, [[$this->question, ['shared-b']]]);

        $this->client->request('GET', "/attempts/{$theirs->getId()}");
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $crawler = $this->client->request('GET', '/attempts');
        self::assertResponseIsSuccessful();
        self::assertSame([(string)$mine->getId()], $crawler->filter('.attempt-row td:first-child')->each(static fn ($cell): string => trim($cell->text())));
    }

    public function testAnotherUsersOpenAttemptIsNeitherShownNorResumed(): void
    {
        $other = $this->testUser($this->entityManager, self::OTHER);
        $this->storeAttempt($this->entityManager, [[$this->question, null]], AttemptMode::Training, AttemptStatus::Active, user: $other);

        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('form[action="/quiz/resume"]');
        self::assertSelectorNotExists('form[action="/quiz/expired"]');
    }

    public function testASessionThatHoldsAnotherUsersAttemptIdCannotShowOrAnswerIt(): void
    {
        $other = $this->testUser($this->entityManager, self::OTHER);
        $theirs = $this->storeAttempt($this->entityManager, [[$this->question, null]], AttemptMode::Training, AttemptStatus::Active, user: $other);
        $theirId = (int)$theirs->getId();
        $this->startQuiz(self::TRAINING);
        $crawler = $this->client->request('GET', '/quiz/q/1');
        $fields = $this->hiddenFields($crawler, 'form.question-form');
        $session = $this->client->getRequest()->getSession();
        $session->set(self::ACTIVE_ATTEMPT_KEY, $theirId);
        $session->save();

        $this->client->request('GET', '/quiz/q/1');
        self::assertResponseRedirects('/quiz/new');

        $fields['active_attempt_id'] = (string)$theirId;
        $this->client->request('POST', '/quiz/q/1', $fields + ['answers' => ['shared-a']]);
        self::assertResponseRedirects('/quiz/new');
        $answeredAt = $this->connection->fetchOne('SELECT answered_at FROM attempt_item WHERE attempt_id = ?', [$theirId]);
        self::assertNull($answeredAt);
        self::assertSame('active', $this->connection->fetchOne('SELECT status FROM attempt WHERE id = ?', [$theirId]));
    }

    public function testStartingAQuizLeavesAnotherUsersOpenAttemptOpen(): void
    {
        $other = $this->testUser($this->entityManager, self::OTHER);
        $theirs = $this->storeAttempt($this->entityManager, [[$this->question, ['shared-b']]], AttemptMode::Exam, AttemptStatus::Active, user: $other);

        $attemptId = $this->startQuiz(self::TRAINING);

        self::assertSame('active', $this->connection->fetchOne('SELECT status FROM attempt WHERE id = ?', [$theirs->getId()]));
        self::assertSame((int)$this->testUser($this->entityManager)->getId(), $this->fetchInt($this->connection, 'SELECT user_id FROM attempt WHERE id = ?', [$attemptId]));
    }

    public function testStatsWeakListAndQuestionPageShowNothingOfAnotherUser(): void
    {
        $other = $this->testUser($this->entityManager, self::OTHER);
        $this->storeAttempt($this->entityManager, [[$this->question, ['shared-b']]], AttemptMode::TimedExam, user: $other);

        $this->client->request('GET', '/stats');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.placeholder', 'No scored answers yet.');
        self::assertSelectorNotExists('.exam-score');

        $this->client->request('GET', '/weak');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.placeholder', 'No weak question');
        self::assertSelectorExists('form.drill-form button[disabled]');

        $this->client->request('GET', "/questions/{$this->question->getId()}");
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.attempt-summary', 'Your past answers0');
    }
}
