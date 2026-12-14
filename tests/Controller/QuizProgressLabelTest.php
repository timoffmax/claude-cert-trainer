<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Question;
use App\Enum\AttemptMode;
use App\Enum\ExamTopic;
use App\Tests\AttemptFactoryTrait;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\QuestionFactoryTrait;
use App\Tests\QuizBrowserTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** The line above a question: the mode, and the domain outside an exam run. */
final class QuizProgressLabelTest extends WebTestCase
{
    use AttemptFactoryTrait;
    use MigratedDatabaseTrait;
    use QuestionFactoryTrait;
    use QuizBrowserTrait;

    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->connection = $this->resetDatabase($this->client->getKernel());
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager->persist($this->makeQuestion('tools1', category: '2.1 Tool interfaces', examTopic: ExamTopic::ToolDesignMcp));
        $this->entityManager->flush();
        $this->logIn();
    }

    public function testADrillQuestionNamesItsDomain(): void
    {
        $question = $this->entityManager->getRepository(Question::class)->findOneBy([]);
        self::assertNotNull($question);
        $this->storeAttempt($this->entityManager, [[$question, ['tools1-b']]], AttemptMode::Training);
        $crawler = $this->client->request('GET', '/weak');

        $this->client->submit($crawler->filter('form.drill-form')->form());

        self::assertResponseRedirects('/quiz/q/1');
        $question = $this->client->request('GET', '/quiz/q/1');
        self::assertSame('Drill · Tool Design & MCP Integration', $question->filter('.quiz-progress')->text());
    }

    public function testATrainingQuestionNamesItsDomain(): void
    {
        $this->startQuiz(['mode' => 'training']);

        $crawler = $this->client->request('GET', '/quiz/q/1');

        self::assertSame('Training · Tool Design & MCP Integration', $crawler->filter('.quiz-progress')->text());
    }

    public function testAnExamQuestionHidesItsDomain(): void
    {
        foreach (['exam' => 'Exam', 'timed_exam' => 'Timed exam'] as $mode => $label) {
            $this->startQuiz(['mode' => $mode]);

            $crawler = $this->client->request('GET', '/quiz/q/1');

            self::assertSame($label, $crawler->filter('.quiz-progress')->text(), $mode);
        }
    }
}
