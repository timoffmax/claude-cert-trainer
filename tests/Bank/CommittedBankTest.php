<?php

declare(strict_types=1);

namespace App\Tests\Bank;

use App\Bank\DocLinkMapper;
use App\Bank\SourceTopicMap;
use App\Enum\ExamTopic;
use App\Enum\Pack;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Checks each committed public bank as data, whatever its questions are: the import does not check these rules for a
 * public pack (a repeated id would only get a "#2" key).
 */
final class CommittedBankTest extends TestCase
{
    private const string BANKS = __DIR__ . '/../../banks';

    private const string FILE_PATTERN = '*.{yml,yaml}';

    /**
     * @return iterable<string, array{Pack}>
     */
    public static function publicPacks(): iterable
    {
        foreach (Pack::publicPacks() as $pack) {
            yield $pack->value => [$pack];
        }
    }

    #[DataProvider('publicPacks')]
    public function testEveryFileNameIsADomainFileOfThePacksCertification(Pack $pack): void
    {
        $map = new SourceTopicMap();

        foreach ($this->files($pack) as $file) {
            $name = pathinfo($file, PATHINFO_FILENAME);

            self::assertArrayHasKey($name, SourceTopicMap::FILE_TOPICS, $file);
            self::assertSame($pack->certification(), $map->fileTopic($name)->topic->certification(), $file);
        }
    }

    #[DataProvider('publicPacks')]
    public function testEveryDomainOfTheCertificationHasAFileWithAQuestion(Pack $pack): void
    {
        $map = new SourceTopicMap();
        $certification = $pack->certification();
        self::assertNotNull($certification);
        $withQuestions = [];

        foreach ($this->files($pack) as $file) {
            $topic = $map->fileTopic(pathinfo($file, PATHINFO_FILENAME))->topic;

            if ([] !== $this->questionsOf($file)) {
                $withQuestions[$topic->value] = true;
            }
        }

        $missing = array_filter(ExamTopic::of($certification), static fn (ExamTopic $topic): bool => (false === isset($withQuestions[$topic->value])));

        self::assertSame([], array_map(static fn (ExamTopic $topic): string => $topic->value, array_values($missing)));
    }

    #[DataProvider('publicPacks')]
    public function testEveryIdIsUniqueAcrossTheFiles(Pack $pack): void
    {
        $ids = array_map(static fn (array $question): string => $question['id'], $this->questions($pack));

        self::assertNotSame([], $ids);
        self::assertSame([], array_values(array_diff_key($ids, array_unique($ids))));
    }

    #[DataProvider('publicPacks')]
    public function testEveryQuestionHasACorrectAnswerAnExplanationAndADocLink(Pack $pack): void
    {
        $mapper = new DocLinkMapper();

        foreach ($this->questions($pack) as $question) {
            $id = $question['id'];
            $correct = array_filter($question['answers'], static fn (array $answer): bool => (true === $answer['correct']));

            self::assertNotSame('', $id);
            self::assertNotSame([], $correct, "{$id} has no correct answer");
            self::assertNotSame('', trim($question['explanation']), "{$id} has no explanation");
            self::assertNotNull($mapper->bankUrl($question['documentation']), "{$id} has no usable documentation URL");
        }
    }

    /**
     * @return non-empty-list<string>
     */
    private function files(Pack $pack): array
    {
        $files = glob(self::BANKS . "/{$pack->value}/" . self::FILE_PATTERN, GLOB_BRACE);
        self::assertIsArray($files);
        self::assertNotSame([], $files, "banks/{$pack->value}/ holds no domain file");

        return $files;
    }

    /**
     * @return list<array{id: string, answers: list<array{correct: mixed}>, explanation: string, documentation: string|null}>
     */
    private function questions(Pack $pack): array
    {
        $result = [];

        foreach ($this->files($pack) as $file) {
            array_push($result, ...$this->questionsOf($file));
        }

        return $result;
    }

    /**
     * @return list<array{id: string, answers: list<array{correct: mixed}>, explanation: string, documentation: string|null}>
     */
    private function questionsOf(string $file): array
    {
        $result = [];
        $data = Yaml::parseFile($file);
        self::assertIsArray($data, $file);
        self::assertIsArray($data['categories'] ?? null, $file);

        foreach ($data['categories'] as $category) {
            self::assertIsArray($category, $file);
            self::assertIsArray($category['questions'] ?? null, $file);

            foreach ($category['questions'] as $question) {
                $result[] = $this->question($question, $file);
            }
        }

        return $result;
    }

    /**
     * @return array{id: string, answers: list<array{correct: mixed}>, explanation: string, documentation: string|null}
     */
    private function question(mixed $question, string $file): array
    {
        self::assertIsArray($question, $file);
        $id = $question['id'] ?? null;
        $answers = $question['answers'] ?? null;
        $explanation = $question['explanation'] ?? '';
        $rawDocumentation = $question['documentation'] ?? null;
        $documentation = is_string($rawDocumentation) ? $rawDocumentation : null;
        self::assertIsString($id, $file);
        self::assertIsArray($answers, $id);
        self::assertIsString($explanation, $id);
        $answerList = [];

        foreach ($answers as $answer) {
            self::assertIsArray($answer, $id);
            $answerList[] = ['correct' => $answer['correct'] ?? false];
        }

        return ['id' => $id, 'answers' => $answerList, 'explanation' => $explanation, 'documentation' => $documentation];
    }
}
