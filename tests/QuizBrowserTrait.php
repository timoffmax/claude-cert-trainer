<?php

declare(strict_types=1);

namespace App\Tests;

use App\Doctrine\DbValue;
use App\Entity\Question;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use DOMElement;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Drives the quiz pages in a WebTestCase and reads the rows they write; the class also uses MigratedDatabaseTrait.
 */
trait QuizBrowserTrait
{
    use DatabaseReadTrait;
    use UserFactoryTrait;

    private KernelBrowser $client;

    private Connection $connection;

    private int $attemptId = 0;

    private function logIn(string $username = self::TEST_USERNAME): void
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->client->loginUser($this->testUser($entityManager, $username));
    }

    /**
     * @param array<string, string|list<string>> $fields
     */
    private function startQuiz(array $fields): int
    {
        $token = $this->tokenFromPage('/quiz/new', 'form.setup-form input[name="_token"]');
        $this->client->request('POST', '/quiz', ['_token' => $token] + $fields);
        self::assertResponseRedirects('/quiz/q/1');
        $this->attemptId = $this->fetchInt($this->connection, 'SELECT MAX(id) FROM attempt');

        return $this->attemptId;
    }

    /**
     * @return array<string, string>
     */
    private function hiddenFields(Crawler $crawler, string $formSelector): array
    {
        $result = [];

        foreach ($crawler->filter("{$formSelector} input[type=\"hidden\"]") as $input) {
            if ($input instanceof DOMElement) {
                $result[$input->getAttribute('name')] = $input->getAttribute('value');
            }
        }

        return $result;
    }

    private function tokenFromPage(string $path, string $selector): string
    {
        $crawler = $this->client->request('GET', $path);

        return (string)$crawler->filter($selector)->attr('value');
    }

    /**
     * @param list<string> $keys
     * @param array<string, string> $extra
     */
    private function answer(int $position, array $keys, array $extra = [], ?int $tokenPosition = null): void
    {
        $tokenPage = $tokenPosition ?? $position;
        $crawler = $this->client->request('GET', "/quiz/q/{$tokenPage}");
        $fields = $this->hiddenFields($crawler, 'form.question-form');
        $this->client->request('POST', "/quiz/q/{$position}", $fields + ['answers' => $keys] + $extra);
    }

    /**
     * @return list<string>
     */
    private function correctKeys(int $position): array
    {
        $answers = $this->itemAnswers($position);

        return array_column(array_filter($answers, static fn (array $answer): bool => $answer['correct']), 'key');
    }

    /**
     * @return list<string>
     */
    private function wrongKeys(int $position): array
    {
        $answers = $this->itemAnswers($position);

        return array_column(array_filter($answers, static fn (array $answer): bool => false === $answer['correct']), 'key');
    }

    /**
     * @return list<array{key: string, correct: bool}>
     */
    private function itemAnswers(int $position): array
    {
        $json = $this->connection->fetchOne(
            'SELECT q.answers FROM attempt_item i JOIN question q ON q.id = i.question_id WHERE i.position = ? AND i.attempt_id = ?',
            [$position, $this->attemptId],
        );
        self::assertIsString($json);
        $answers = json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($answers);
        $result = [];

        foreach ($answers as $answer) {
            self::assertIsArray($answer);
            self::assertIsString($answer['key']);
            self::assertIsBool($answer['correct']);
            $result[] = ['key' => $answer['key'], 'correct' => $answer['correct']];
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function itemRow(int $position): array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM attempt_item WHERE position = ? AND attempt_id = ?', [$position, $this->attemptId]);
        self::assertIsArray($row);
        $row['is_correct'] = $this->nullableIntCell($row, 'is_correct');
        $row['was_scored'] = $this->intCell($row, 'was_scored');

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function attemptRow(int $attemptId): array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM attempt WHERE id = ?', [$attemptId]);
        self::assertIsArray($row);

        foreach (['length', 'scored_count', 'correct_count'] as $column) {
            $row[$column] = $this->intCell($row, $column);
        }

        return $row;
    }

    /**
     * Reads the ids of the questions the attempt picked, lowest first.
     *
     * @return list<int>
     */
    private function pickedQuestionIds(int $attemptId): array
    {
        $ids = $this->connection->fetchFirstColumn('SELECT question_id FROM attempt_item WHERE attempt_id = ? ORDER BY question_id', [$attemptId]);

        return array_map(DbValue::toInt(...), $ids);
    }

    /**
     * Reads the attempt's question count per exam domain, by domain value in alphabetical order.
     *
     * @return array<string, int>
     */
    private function domainCounts(int $attemptId): array
    {
        $rows = $this->connection->fetchAllKeyValue('SELECT q.exam_topic, COUNT(*) FROM attempt_item i JOIN question q ON q.id = i.question_id WHERE i.attempt_id = ? GROUP BY q.exam_topic ORDER BY q.exam_topic', [$attemptId]);
        $result = [];

        foreach ($rows as $domain => $count) {
            $result[(string)$domain] = DbValue::toInt($count);
        }

        return $result;
    }

    /**
     * Returns the ids of the named questions, lowest first.
     *
     * @param array<string, Question> $questions
     * @param list<string> $names
     *
     * @return list<int>
     */
    private function questionIdsOf(array $questions, array $names): array
    {
        $result = array_map(static fn (string $name): int => (int)$questions[$name]->getId(), $names);
        sort($result);

        return $result;
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function snapshot(): array
    {
        $result = [];

        foreach (self::TABLES as $table) {
            $result[$table] = $this->connection->fetchAllAssociative("SELECT * FROM {$table} ORDER BY id");
        }

        return $result;
    }

    /**
     * Reads each graded answer row as "<mark>: <label>" by its answer text.
     *
     * @return array<string, string>
     */
    private function answerMarks(Crawler $crawler): array
    {
        $rows = $crawler->filter('.answers-graded li')->each(static function (Crawler $row): array {
            $mark = str_replace('answer-mark mark-', '', (string)$row->attr('class'));
            $label = $row->filter('.mark-label');
            $labelText = (0 === $label->count()) ? '' : $label->text();

            return [$row->filter('.answer-text')->text(), "{$mark}: {$labelText}"];
        });

        return array_column($rows, 1, 0);
    }
}
