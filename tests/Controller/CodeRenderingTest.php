<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Enum\Bank;
use App\Enum\ExamTopic;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\QuestionFactoryTrait;
use App\Tests\QuizBrowserTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class CodeRenderingTest extends WebTestCase
{
    use MigratedDatabaseTrait;
    use QuestionFactoryTrait;
    use QuizBrowserTrait;

    private const int QUESTION_COUNT = 5;

    private const string CODE = "if (\$a < 1) {\n    echo '<b>`x`</b>';\n}";

    private const string CODE_HTML = "<pre class=\"code-block\" tabindex=\"0\" role=\"region\" aria-label=\"Code, scrolls sideways\"><code>if (\$a &lt; 1) {\n    echo &#039;&lt;b&gt;`x`&lt;/b&gt;&#039;;\n}</code></pre>";

    private const string APPENDED_CODE = "<?php\n\necho <<<EOT\n    a\nEOT;";

    private const array ANSWER_TEXTS = ["The `<i>int</i>` 1\nand a second line", 'A lone ` mark'];

    private const array TRAINING = ['mode' => 'training', 'length' => '5', 'topics' => ['agentic_architecture']];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->connection = $this->resetDatabase($this->client->getKernel());
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $code = self::CODE;

        for ($index = 1; $index <= self::QUESTION_COUNT; ++$index) {
            $text = "Given `snippet {$index}`:\n```php\n{$code}\n```\nWhat does it print?";
            $question = $this->makeQuestion("code{$index}", [true, false, false], text: $text, answerTexts: self::ANSWER_TEXTS);
            $entityManager->persist($question);
        }

        $appendedCode = self::APPENDED_CODE;
        $appended = $this->makeQuestion('appended', bank: Bank::Private, text: "What is the output ?\n\n{$appendedCode}", examTopic: ExamTopic::ToolDesignMcp);
        $plain = $this->makeQuestion('plain', text: "First line\n\nSecond `line`", examTopic: ExamTopic::ToolDesignMcp);
        $entityManager->persist($appended);
        $entityManager->persist($plain);
        $entityManager->flush();
        $this->logIn();
    }

    public function testQuestionPageShowsTheFencedBlockAsCodeAndBackticksAsInlineCode(): void
    {
        $this->startQuiz(self::TRAINING);

        $crawler = $this->client->request('GET', '/quiz/q/1');

        self::assertResponseIsSuccessful();
        self::assertSame(self::CODE, $crawler->filter('.question-text pre.code-block code')->text(normalizeWhitespace: false));
        self::assertMatchesRegularExpression('/^snippet \d$/', $crawler->filter('.question-text .question-prose code')->text());
        $prose = $crawler->filter('.question-text .question-prose');
        self::assertCount(2, $prose);
        self::assertMatchesRegularExpression('/^Given snippet \d:$/', $prose->first()->text());
        self::assertSame('What does it print?', $prose->last()->text());
        $html = (string)$this->client->getResponse()->getContent();
        self::assertStringContainsString(self::CODE_HTML, $html);
        self::assertStringNotContainsString('```', $html);
        self::assertStringContainsString("<span class=\"answer-text\">The <code>&lt;i&gt;int&lt;/i&gt;</code> 1\nand a second line</span>", $html);
        self::assertStringContainsString('<span class="answer-text">A lone ` mark</span>', $html);
    }

    public function testFeedbackAndReviewShowTheSameCodeInTheItem(): void
    {
        $attemptId = $this->startQuiz(self::TRAINING);
        $this->answer(1, $this->wrongKeys(1));

        $crawler = $this->client->followRedirect();

        self::assertSame(self::CODE, $crawler->filter('.item-review .question-text pre.code-block code')->text(normalizeWhitespace: false));
        self::assertSame('<i>int</i>', $crawler->filter('.answers-graded .answer-text code')->text());
        self::assertStringContainsString(self::CODE_HTML, (string)$this->client->getResponse()->getContent());

        $this->client->submit($crawler->filter('.quiz-controls form')->first()->form());

        self::assertResponseRedirects("/attempts/{$attemptId}");
        $crawler = $this->client->followRedirect();
        self::assertSame(self::CODE, $crawler->filter('.item-review .question-text pre.code-block code')->first()->text(normalizeWhitespace: false));
    }

    public function testQuestionBrowserShowsTheCodeAndKeepsTheListTextPlain(): void
    {
        $id = $this->fetchInt($this->connection, "SELECT id FROM question WHERE stable_key LIKE '%:code1'");

        $crawler = $this->client->request('GET', "/questions/{$id}");

        self::assertResponseIsSuccessful();
        self::assertSame(self::CODE, $crawler->filter('.question-text pre.code-block code')->text(normalizeWhitespace: false));
        self::assertSame('snippet 1', $crawler->filter('.question-text .question-prose code')->text());
        self::assertSame('<i>int</i>', $crawler->filter('.answers-review .answer-text code')->text());
        self::assertStringContainsString(self::CODE_HTML, (string)$this->client->getResponse()->getContent());

        $crawler = $this->client->request('GET', '/questions?q=snippet+1');

        self::assertStringContainsString('Given `snippet 1`:', $crawler->filter('main')->text());
        self::assertCount(0, $crawler->filter('pre'));
    }

    public function testTheCodeThatABankReaderAppendsShowsAsACodeBlockOnlyForThatBank(): void
    {
        $appendedId = $this->fetchInt($this->connection, "SELECT id FROM question WHERE stable_key LIKE '%:appended'");
        $plainId = $this->fetchInt($this->connection, "SELECT id FROM question WHERE stable_key LIKE '%:plain'");

        $crawler = $this->client->request('GET', "/questions/{$appendedId}");

        self::assertSame(['What is the output ?'], $crawler->filter('.question-prose')->extract(['_text']));
        self::assertSame(self::APPENDED_CODE, $crawler->filter('pre.code-block code')->text(normalizeWhitespace: false));

        $crawler = $this->client->request('GET', "/questions/{$plainId}");

        self::assertCount(0, $crawler->filter('pre'));
        self::assertSame(["First line\n\nSecond line"], $crawler->filter('.question-prose')->extract(['_text']));
        self::assertSame('line', $crawler->filter('.question-prose code')->text());
    }
}
