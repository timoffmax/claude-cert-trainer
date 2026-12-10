<?php

declare(strict_types=1);

namespace App\Tests\Bank;

use App\Bank\DocLinkMapper;
use App\Bank\SourceTopicMap;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Checks the committed public bank as data, whatever its questions are: the import does not check these rules for a
 * public pack (a repeated id would only get a "#2" key).
 */
final class CommittedBankTest extends TestCase
{
    private const string BANK_PATTERN = __DIR__ . '/../../banks/claude-architect/*.{yml,yaml}';

    public function testEveryFileNameIsAKnownDomainFile(): void
    {
        $files = $this->files();

        self::assertNotSame([], $files);

        foreach ($files as $file) {
            self::assertArrayHasKey(pathinfo($file, PATHINFO_FILENAME), SourceTopicMap::FILE_TOPICS, $file);
        }
    }

    public function testEveryIdIsUniqueAcrossTheFiles(): void
    {
        $ids = array_map(static fn (array $question): string => $question['id'], $this->questions());

        self::assertNotSame([], $ids);
        self::assertSame([], array_values(array_diff_key($ids, array_unique($ids))));
    }

    public function testEveryQuestionHasACorrectAnswerAnExplanationAndADocLink(): void
    {
        $mapper = new DocLinkMapper();

        foreach ($this->questions() as $question) {
            $id = $question['id'];
            $correct = array_filter($question['answers'], static fn (array $answer): bool => (true === $answer['correct']));

            self::assertNotSame('', $id);
            self::assertNotSame([], $correct, "{$id} has no correct answer");
            self::assertNotSame('', trim($question['explanation']), "{$id} has no explanation");
            self::assertNotNull($mapper->bankUrl($question['documentation']), "{$id} has no usable documentation URL");
        }
    }

    /**
     * @return list<string>
     */
    private function files(): array
    {
        $files = glob(self::BANK_PATTERN, GLOB_BRACE);
        self::assertIsArray($files);

        return $files;
    }

    /**
     * @return list<array{id: string, answers: list<array{correct: mixed}>, explanation: string, documentation: string|null}>
     */
    private function questions(): array
    {
        $result = [];

        foreach ($this->files() as $file) {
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
