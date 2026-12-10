<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Bank\ImportedQuestion;
use App\Entity\Question;
use App\Entity\QuestionFix;
use App\Enum\Bank;
use App\Enum\ExamTopic;
use App\Enum\FixStatus;
use App\Enum\Relevance;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QuestionFixTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedUrls(): iterable
    {
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'data' => ['data:text/html,x'];
        yield 'relative' => ['/docs/en/build-with-claude/overview'];
        yield 'with space' => ['https://platform.claude.com/a b'];
        yield 'trailing newline' => ["https://platform.claude.com/docs\n"];
    }

    #[DataProvider('refusedUrls')]
    public function testRefusesADocLinkThatIsNotHttp(string $url): void
    {
        $this->expectException(InvalidArgumentException::class);

        new QuestionFix($this->question('h1'), FixStatus::Disputed, [], note: null, docUrl: $url, now: new DateTimeImmutable());
    }

    public function testAcceptsHttpsLinkAndGoesStaleWhenTheContentChanges(): void
    {
        $question = $this->question('h1');
        $fix = new QuestionFix($question, FixStatus::Overridden, ['abc'], 'note', 'https://platform.claude.com/docs/en/build-with-claude/overview', new DateTimeImmutable());

        self::assertFalse($fix->isStale());
        $question->applyImport($this->imported('h2'));
        self::assertTrue($fix->isStale());
    }

    private function question(string $hash): Question
    {
        return new Question($this->imported($hash));
    }

    private function imported(string $hash): ImportedQuestion
    {
        return new ImportedQuestion(
            'claude-architect:x',
            Bank::ClaudeArchitect,
            '1.1 Agentic loops',
            ExamTopic::AgenticArchitecture,
            Relevance::Current,
            'Q?',
            [['key' => 'abc', 'label' => 'A', 'text' => 'a', 'correct' => true]],
            shuffleAnswers: true,
            docPath: null,
            docUrl: null,
            help: null,
            contentHash: $hash,
        );
    }
}
