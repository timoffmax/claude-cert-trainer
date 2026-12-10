<?php

declare(strict_types=1);

namespace App\Tests\Quiz;

use App\Enum\AttemptMode;
use App\Enum\ExamTopic;
use App\Quiz\ExamRules;
use App\Quiz\QuizSetup;
use App\Quiz\QuizSetupParser;
use App\Quiz\QuizSetupResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class QuizSetupParserTest extends TestCase
{
    public function testEmptyLengthDefaultsToTenForTraining(): void
    {
        $result = $this->parse(['mode' => 'training', 'length' => '']);

        self::assertSame([], $result->messages());
        self::assertSame(10, $result->setup?->length);
        self::assertSame(AttemptMode::Training, $result->setup->mode);
        self::assertSame([], $result->setup->topics);
    }

    public function testEmptyLengthDefaultsToTheRealExamLengthForAnExam(): void
    {
        $exam = $this->parse(['mode' => 'exam']);

        self::assertSame(ExamRules::TIMED_EXAM_LENGTH, $exam->setup?->length);
        self::assertTrue($exam->setup->isWeighted());
    }

    public function testASetupWithoutTickedDomainsIsWeightedAndOneWithThemIsNot(): void
    {
        $training = $this->parse(['mode' => 'training']);
        $ticked = $this->parse(['mode' => 'training', 'topics' => ['claude_code']]);
        $tickedExam = $this->parse(['mode' => 'exam', 'topics' => ['claude_code', 'context_management']]);

        self::assertTrue($training->setup?->isWeighted());
        self::assertFalse($ticked->setup?->isWeighted());
        self::assertFalse($tickedExam->setup?->isWeighted());
    }

    public function testKeysEachErrorByItsField(): void
    {
        $result = $this->parse(['mode' => 'drill', 'topics' => ['nope'], 'length' => 'ten']);

        self::assertSame([
            'mode' => ['Choose training or exam.'],
            'topics' => ['A ticked domain does not exist.'],
            'length' => ['Choose one of the offered lengths.'],
        ], $result->errors);
    }

    public function testAnEmptyLengthWithNoModeIsNoLengthError(): void
    {
        $empty = $this->parse(['length' => '']);
        $typed = $this->parse(['length' => 'abc']);

        self::assertSame(['mode' => ['Choose training or exam.']], $empty->errors);
        self::assertArrayHasKey('length', $typed->errors);
    }

    public function testRefusesUnknownValues(): void
    {
        $result = $this->parse(['mode' => 'drill', 'length' => '201']);
        $review = $this->parse(['mode' => 'review', 'length' => '10']);

        self::assertNull($result->setup);
        self::assertSame(['Choose training or exam.', 'Choose one of the offered lengths.'], $result->messages());
        self::assertNull($review->setup);
        self::assertSame(['mode' => ['Choose training or exam.']], $review->errors);
    }

    public function testTimedExamTakesItsFixedSetupWhateverElseIsPosted(): void
    {
        $result = $this->parse(['mode' => 'timed_exam', 'topics' => ['nope'], 'length' => '500']);

        self::assertSame([], $result->messages());
        self::assertSame(AttemptMode::TimedExam, $result->setup?->mode);
        self::assertSame([], $result->setup->topics);
        self::assertSame(60, $result->setup->length);
        self::assertSame(ExamRules::TIMED_EXAM_LENGTH, $result->setup->length);
    }

    #[DataProvider('doubtRules')]
    public function testTheSkipDoubtedBoxDecidesAndNoValueTakesTheDefaultOfTheMode(string $mode, ?string $posted, bool $expected): void
    {
        $fields = ['mode' => $mode];

        if (null !== $posted) {
            $fields['skip_doubted'] = $posted;
        }

        $result = $this->parse($fields);

        self::assertSame([], $result->messages());
        self::assertSame($expected, $result->setup?->skipsDoubted);
        self::assertSame($posted ?? '', $result->values['skip_doubted']);
    }

    /**
     * @return iterable<string, array{string, string|null, bool}>
     */
    public static function doubtRules(): iterable
    {
        yield 'an exam without the field' => ['exam', null, true];
        yield 'an exam with the box unticked' => ['exam', '0', false];
        yield 'an exam with the box ticked' => ['exam', '1', true];
        yield 'an exam with an unknown value' => ['exam', 'on', true];
        yield 'a training without the field' => ['training', null, false];
        yield 'a training with the box ticked' => ['training', '1', true];
        yield 'a training with an unknown value' => ['training', 'on', false];
        yield 'the timed exam with the box unticked' => ['timed_exam', '0', true];
    }

    #[DataProvider('refusedLengths')]
    public function testRefusesALengthThatIsNoPreset(string $length): void
    {
        $result = $this->parse(['mode' => 'training', 'length' => $length]);

        self::assertNull($result->setup);
        self::assertSame(['length' => ['Choose one of the offered lengths.']], $result->errors);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedLengths(): iterable
    {
        yield 'between two presets' => ['17'];
        yield 'above the longest preset' => ['500'];
        yield 'the old minimum' => ['1'];
        yield 'the old maximum' => ['200'];
        yield 'zero' => ['0'];
        yield 'negative' => ['-5'];
        yield 'not whole' => ['2.5'];
        yield 'a preset with a leading zero' => ['05'];
        yield 'not a number' => ['ten'];
    }

    public function testAcceptsEveryPreset(): void
    {
        foreach (QuizSetup::LENGTH_PRESETS as $preset) {
            $result = $this->parse(['mode' => 'training', 'length' => (string)$preset]);

            self::assertSame($preset, $result->setup?->length);
        }
    }

    public function testAnEmptyOrMissingLengthTakesTheDefault(): void
    {
        $empty = $this->parse(['mode' => 'training', 'length' => '']);
        $missing = $this->parse(['mode' => 'training']);
        $exam = $this->parse(['mode' => 'exam']);

        self::assertSame(10, $empty->setup?->length);
        self::assertSame(10, $missing->setup?->length);
        self::assertSame(60, $exam->setup?->length);
    }

    public function testTickedTopicsComeInTheOrderOfTheExamPageOnceEach(): void
    {
        $result = $this->parse(['mode' => 'exam', 'topics' => ['claude_code', 'agentic_architecture', 'claude_code']]);
        $none = $this->parse(['mode' => 'exam']);

        self::assertSame([ExamTopic::AgenticArchitecture, ExamTopic::ClaudeCode], $result->setup?->topics);
        self::assertSame(['claude_code', 'agentic_architecture'], $result->values['topics']);
        self::assertTrue($result->setup->hasTopics());
        self::assertSame([], $none->setup?->topics);
        self::assertSame([], $none->values['topics']);
    }

    public function testAnUnknownTopicIsAnErrorOfTheTopicsFieldAndAMalformedOneIsDropped(): void
    {
        $unknown = $this->parse(['mode' => 'training', 'topics' => ['claude_code', 'nope']]);
        $malformed = new QuizSetupParser()->parse(Request::create('/', Request::METHOD_POST, ['mode' => 'training', 'topics' => [['claude_code']]])->request);

        self::assertNull($unknown->setup);
        self::assertSame(['topics' => ['A ticked domain does not exist.']], $unknown->errors);
        self::assertSame(['claude_code', 'nope'], $unknown->values['topics']);
        self::assertSame([], $malformed->setup?->topics);
    }

    public function testATextFieldSentAsAListReadsAsEmpty(): void
    {
        $fields = ['mode' => ['training'], 'length' => ['10'], 'skip_doubted' => ['1']];
        $input = Request::create('/', Request::METHOD_POST, $fields)->request;

        $result = new QuizSetupParser()->parse($input);

        self::assertNull($result->setup);
        self::assertSame(['mode' => '', 'length' => '', 'skip_doubted' => '', 'topics' => []], $result->values);
        self::assertSame(['mode'], array_keys($result->errors));
    }

    public function testTickedDomainsKeepTheDefaultLengthOfTheMode(): void
    {
        $training = $this->parse(['mode' => 'training', 'topics' => ['prompt_engineering']]);
        $exam = $this->parse(['mode' => 'exam', 'topics' => ['prompt_engineering']]);

        self::assertSame(10, $training->setup?->length);
        self::assertSame(60, $exam->setup?->length);
    }

    public function testTheTimedExamIgnoresTheTopics(): void
    {
        $result = $this->parse(['mode' => 'timed_exam', 'topics' => ['claude_code', 'nope']]);

        self::assertSame([], $result->errors);
        self::assertSame([], $result->setup?->topics);
        self::assertTrue($result->setup->isWeighted());
    }

    /**
     * @param array<string, string|list<string>> $fields
     */
    private function parse(array $fields): QuizSetupResult
    {
        return new QuizSetupParser()->parse(Request::create('/', Request::METHOD_POST, $fields)->request);
    }
}
