<?php

declare(strict_types=1);

namespace App\Tests\Fix;

use App\Entity\Question;
use App\Fix\FixFileEntry;
use App\Fix\FixFormParser;
use App\Tests\QuestionFactoryTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use UnexpectedValueException;

final class DocUrlLengthTest extends TestCase
{
    use QuestionFactoryTrait;

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function links(): iterable
    {
        $prefix = 'https://platform.claude.com/docs/';
        // "é" is two bytes: these links hold more bytes than characters.
        yield 'at the limit in characters' => [$prefix . str_repeat('é', Question::URL_LENGTH - strlen($prefix)), true];
        yield 'one character over' => [$prefix . str_repeat('é', Question::URL_LENGTH - strlen($prefix) + 1), false];
    }

    #[DataProvider('links')]
    public function testFormAndFileCountTheLinkInCharacters(string $docUrl, bool $isAccepted): void
    {
        $input = Request::create('/', Request::METHOD_POST, ['status' => 'disputed', 'note' => '', 'doc_url' => $docUrl])->request;
        $formResult = new FixFormParser()->parse($input, $this->makeQuestion('q'));

        self::assertSame($isAccepted, null !== $formResult->input, implode(' ', $formResult->errors));
        self::assertSame($isAccepted, $this->fileAccepts($docUrl));
    }

    private function fileAccepts(string $docUrl): bool
    {
        $raw = [
            'stable_key' => 'claude-architect:q',
            'status' => 'disputed',
            'correct_answers' => [],
            'correct_keys' => [],
            'note' => null,
            'doc_url' => $docUrl,
            'based_on_hash' => hash('sha256', 'q'),
            'updated_at' => '2026-12-01T08:00:00+00:00',
        ];

        try {
            FixFileEntry::fromArray($raw);
            $result = true;
        } catch (UnexpectedValueException) {
            $result = false;
        }

        return $result;
    }
}
