<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Enum\ExamTopic;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Seeds the small bank of the exam-run tests: five questions of the first exam domain and one of another domain, so
 * that a timed exam has six. The class also uses QuestionFactoryTrait.
 */
trait ExamSeedTrait
{
    private const int FIRST_DOMAIN_QUESTION_COUNT = 5;

    private function seedQuestions(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $questions = [];

        for ($index = 1; self::FIRST_DOMAIN_QUESTION_COUNT >= $index; ++$index) {
            $questions[] = $this->makeQuestion("agentic{$index}", [true, false, true, false]);
        }

        $questions[] = $this->makeQuestion('tools1', category: '2.1 Tool interfaces', examTopic: ExamTopic::ToolDesignMcp);

        foreach ($questions as $question) {
            $entityManager->persist($question);
        }

        $entityManager->flush();
    }
}
