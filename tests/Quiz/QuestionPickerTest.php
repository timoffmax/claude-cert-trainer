<?php

declare(strict_types=1);

namespace App\Tests\Quiz;

use App\Enum\Bank;
use App\Enum\Certification;
use App\Enum\ExamTopic;
use App\Quiz\PickCandidate;
use App\Quiz\PickedQuestion;
use App\Quiz\PickRequest;
use App\Quiz\QuestionPicker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QuestionPickerTest extends TestCase
{
    private const int SEED = 42;

    private const int EXAM_LENGTH = 60;

    private const int DEVELOPER_EXAM_LENGTH = 70;

    private const array SEEDS = [1, 2, 3, 4, 5, 6, 7, 8];

    /** The first candidate id of each domain in the pools of this class, in domain order. */
    private const array FIRST_IDS = [
        ExamTopic::AgenticArchitecture->value => 1,
        ExamTopic::ToolDesignMcp->value => 1001,
        ExamTopic::ClaudeCode->value => 2001,
        ExamTopic::PromptEngineering->value => 3001,
        ExamTopic::ContextManagement->value => 4001,
    ];

    private QuestionPicker $picker;

    protected function setUp(): void
    {
        $this->picker = new QuestionPicker();
    }

    /**
     * @return iterable<string, array{int, list<int>}>
     */
    public static function weightedLengths(): iterable
    {
        yield 'the exam length' => [self::EXAM_LENGTH, [16, 11, 12, 12, 9]];
        yield '40 questions' => [40, [11, 7, 8, 8, 6]];
        yield '20 questions' => [20, [5, 4, 4, 4, 3]];
        yield '10 questions' => [10, [3, 2, 2, 2, 1]];
        yield '5 questions' => [5, [1, 1, 1, 1, 1]];
        yield '1 question' => [1, [1, 0, 0, 0, 0]];
    }

    /**
     * @param list<int> $expected
     */
    #[DataProvider('weightedLengths')]
    public function testDomainQuotasAreTheWeightSharesRoundedByLargestRemainder(int $length, array $expected): void
    {
        $quotas = $this->picker->domainQuotas($length, Certification::ClaudeArchitect);

        self::assertSame(array_keys(self::FIRST_IDS), array_keys($quotas));
        self::assertSame($expected, array_values($quotas));
        self::assertSame($length, array_sum($quotas));
    }

    /**
     * @return iterable<string, array{int, list<int>}>
     */
    public static function developerLengths(): iterable
    {
        yield 'the exam length' => [self::DEVELOPER_EXAM_LENGTH, [12, 14, 6, 7, 8, 10, 6, 7]];
        yield '40 questions' => [40, [7, 8, 3, 4, 5, 6, 3, 4]];
        yield '10 questions' => [10, [2, 2, 1, 1, 1, 1, 1, 1]];
        yield '1 question' => [1, [0, 1, 0, 0, 0, 0, 0, 0]];
    }

    /**
     * @param list<int> $expected
     */
    #[DataProvider('developerLengths')]
    public function testDomainQuotasFollowTheWeightsOfTheDeveloperExam(int $length, array $expected): void
    {
        $quotas = $this->picker->domainQuotas($length, Certification::ClaudeDeveloper);

        self::assertSame(array_column(ExamTopic::of(Certification::ClaudeDeveloper), 'value'), array_keys($quotas));
        self::assertSame($expected, array_values($quotas));
        self::assertSame($length, array_sum($quotas));
    }

    public function testWeightedPickOfTheDeveloperExamTakesTheQuotaOfEachOfItsDomains(): void
    {
        $candidates = [];
        $firstId = 1;

        foreach (ExamTopic::of(Certification::ClaudeDeveloper) as $topic) {
            array_push($candidates, ...$this->candidates($firstId, 20, $topic));
            $firstId += 1000;
        }

        $quotas = $this->picker->domainQuotas(self::DEVELOPER_EXAM_LENGTH, Certification::ClaudeDeveloper);

        foreach (self::SEEDS as $seed) {
            $picked = $this->picker->pick(new PickRequest(Certification::ClaudeDeveloper, $candidates, self::DEVELOPER_EXAM_LENGTH, isWeighted: true, prefersUnseen: false, seenQuestionIds: [], seed: $seed));
            $counts = array_fill_keys(array_keys($quotas), 0);
            $topics = array_column($candidates, 'examTopic', 'questionId');

            foreach ($picked as $pick) {
                ++$counts[$topics[$pick->questionId]->value];
            }

            self::assertSame($quotas, $counts);
        }
    }

    /**
     * @param list<int> $expected
     */
    #[DataProvider('weightedLengths')]
    public function testWeightedPickTakesTheQuotaOfEachDomain(int $length, array $expected): void
    {
        $candidates = $this->domainPool([100, 100, 100, 100, 100]);

        foreach (self::SEEDS as $seed) {
            $picked = $this->picker->pick(new PickRequest(Certification::ClaudeArchitect, $candidates, $length, isWeighted: true, prefersUnseen: false, seenQuestionIds: [], seed: $seed));

            self::assertCount($length, array_unique($this->ids($picked)));
            self::assertSame($expected, $this->countsPerDomain($picked, $candidates));
        }
    }

    public function testAShortDomainGivesAllItHasAndPassesItsOpenPlacesToTheOtherDomains(): void
    {
        $candidates = $this->domainPool([30, 3, 30, 30, 30]);

        foreach (self::SEEDS as $seed) {
            $picked = $this->picker->pick(new PickRequest(Certification::ClaudeArchitect, $candidates, self::EXAM_LENGTH, isWeighted: true, prefersUnseen: false, seenQuestionIds: [], seed: $seed));
            [$agentic, $tools, $claudeCode, $prompt, $context] = $this->countsPerDomain($picked, $candidates);

            self::assertCount(self::EXAM_LENGTH, array_unique($this->ids($picked)));
            self::assertSame(3, $tools);
            self::assertGreaterThanOrEqual(16, $agentic);
            self::assertGreaterThanOrEqual(12, $claudeCode);
            self::assertGreaterThanOrEqual(12, $prompt);
            self::assertGreaterThanOrEqual(9, $context);
        }
    }

    public function testADomainWithoutQuestionsPassesAllItsPlacesOn(): void
    {
        $candidates = $this->domainPool([40, 40, 40, 40, 0]);

        $picked = $this->picker->pick(new PickRequest(Certification::ClaudeArchitect, $candidates, self::EXAM_LENGTH, isWeighted: true, prefersUnseen: false, seenQuestionIds: [], seed: self::SEED));
        [$agentic, $tools, $claudeCode, $prompt, $context] = $this->countsPerDomain($picked, $candidates);

        self::assertCount(self::EXAM_LENGTH, array_unique($this->ids($picked)));
        self::assertSame(0, $context);
        self::assertGreaterThanOrEqual(16, $agentic);
        self::assertGreaterThanOrEqual(11, $tools);
        self::assertGreaterThanOrEqual(12, $claudeCode);
        self::assertGreaterThanOrEqual(12, $prompt);
    }

    public function testWeightedPickOfAPoolSmallerThanTheLengthTakesEveryQuestionOnce(): void
    {
        $candidates = $this->domainPool([2, 2, 2, 2, 2]);

        $picked = $this->picker->pick(new PickRequest(Certification::ClaudeArchitect, $candidates, self::EXAM_LENGTH, isWeighted: true, prefersUnseen: false, seenQuestionIds: [], seed: self::SEED));

        $ids = $this->ids($picked);
        sort($ids);
        self::assertSame([1, 2, 1001, 1002, 2001, 2002, 3001, 3002, 4001, 4002], $ids);
    }

    public function testWeightedPickTakesTheUnseenQuestionsOfADomainFirst(): void
    {
        $candidates = $this->domainPool([30, 30, 30, 30, 30]);
        $seenAgentic = range(1, 14);
        $seenContext = range(4001, 4021);
        $seen = [...$seenAgentic, ...$seenContext];

        foreach (self::SEEDS as $seed) {
            $picked = $this->picker->pick(new PickRequest(Certification::ClaudeArchitect, $candidates, self::EXAM_LENGTH, isWeighted: true, prefersUnseen: true, seenQuestionIds: $seen, seed: $seed));
            $ids = $this->ids($picked);

            self::assertSame([], array_intersect($seen, $ids));
            self::assertSame([], array_diff(range(15, 30), $ids));
            self::assertSame([], array_diff(range(4022, 4030), $ids));
            self::assertSame([16, 11, 12, 12, 9], $this->countsPerDomain($picked, $candidates));
        }
    }

    public function testADomainWithTooFewUnseenQuestionsTopsItsQuotaUpWithItsSeenOnes(): void
    {
        $candidates = $this->domainPool([30, 30, 30, 30, 30]);
        $seenTools = range(1001, 1025);
        $unseenTools = range(1026, 1030);

        foreach (self::SEEDS as $seed) {
            $picked = $this->picker->pick(new PickRequest(Certification::ClaudeArchitect, $candidates, self::EXAM_LENGTH, isWeighted: true, prefersUnseen: true, seenQuestionIds: $seenTools, seed: $seed));
            $ids = $this->ids($picked);

            self::assertSame([], array_diff($unseenTools, $ids));
            self::assertCount(6, array_intersect($seenTools, $ids));
            self::assertSame([16, 11, 12, 12, 9], $this->countsPerDomain($picked, $candidates));
        }
    }

    public function testTheOpenPlacesOfAShortDomainGoToUnseenQuestionsFirst(): void
    {
        $candidates = $this->domainPool([30, 3, 30, 30, 30]);
        $seenClaudeCode = range(2013, 2030);

        foreach (self::SEEDS as $seed) {
            $picked = $this->picker->pick(new PickRequest(Certification::ClaudeArchitect, $candidates, self::EXAM_LENGTH, isWeighted: true, prefersUnseen: true, seenQuestionIds: $seenClaudeCode, seed: $seed));
            $ids = $this->ids($picked);
            [, $tools, $claudeCode] = $this->countsPerDomain($picked, $candidates);

            self::assertCount(self::EXAM_LENGTH, array_unique($ids));
            self::assertSame([], array_intersect($seenClaudeCode, $ids));
            self::assertSame(3, $tools);
            self::assertSame(12, $claudeCode);
        }
    }

    public function testWeightedPickGivesTheSamePickForTheSameSeed(): void
    {
        $candidates = $this->domainPool([30, 3, 30, 30, 30]);
        $seen = [3, 1001, 2005];

        $first = $this->picker->pick(new PickRequest(Certification::ClaudeArchitect, $candidates, self::EXAM_LENGTH, isWeighted: true, prefersUnseen: true, seenQuestionIds: $seen, seed: self::SEED));
        $again = $this->picker->pick(new PickRequest(Certification::ClaudeArchitect, array_reverse($candidates), self::EXAM_LENGTH, isWeighted: true, prefersUnseen: true, seenQuestionIds: $seen, seed: self::SEED));
        $other = $this->picker->pick(new PickRequest(Certification::ClaudeArchitect, $candidates, self::EXAM_LENGTH, isWeighted: true, prefersUnseen: true, seenQuestionIds: $seen, seed: self::SEED + 1));

        self::assertEquals($first, $again);
        self::assertNotEquals($first, $other);
    }

    public function testAPickThatIsNotWeightedIgnoresTheDomainQuotas(): void
    {
        $candidates = $this->domainPool([30, 30, 0, 0, 0]);
        $seenTools = range(1001, 1030);
        $toolsQuota = $this->picker->domainQuotas(30, Certification::ClaudeArchitect)[ExamTopic::ToolDesignMcp->value];

        foreach (self::SEEDS as $seed) {
            $plain = $this->picker->pick(new PickRequest(Certification::ClaudeArchitect, $candidates, 30, isWeighted: false, prefersUnseen: true, seenQuestionIds: $seenTools, seed: $seed));
            $weighted = $this->picker->pick(new PickRequest(Certification::ClaudeArchitect, $candidates, 30, isWeighted: true, prefersUnseen: true, seenQuestionIds: $seenTools, seed: $seed));
            $plainIds = $this->ids($plain);
            sort($plainIds);

            self::assertSame(range(1, 30), $plainIds);
            self::assertSame(5, $toolsQuota);
            self::assertSame([25, 5, 0, 0, 0], $this->countsPerDomain($weighted, $candidates));
        }
    }

    public function testAPickOfTickedDomainsTakesOnlyThePoolItGets(): void
    {
        $candidates = [...$this->candidates(2001, 4, ExamTopic::ClaudeCode), ...$this->candidates(4001, 50, ExamTopic::ContextManagement)];

        $picked = $this->picker->pick(new PickRequest(Certification::ClaudeArchitect, $candidates, 40, isWeighted: false, prefersUnseen: false, seenQuestionIds: [], seed: self::SEED));
        [$agentic, $tools, $claudeCode, $prompt, $context] = $this->countsPerDomain($picked, $candidates);

        self::assertCount(40, array_unique($this->ids($picked)));
        self::assertSame([0, 0, 0], [$agentic, $tools, $prompt]);
        self::assertSame(40, $claudeCode + $context);
        self::assertGreaterThanOrEqual(36, $context);
    }

    public function testSameSeedGivesTheSamePickAndAnotherSeedAnother(): void
    {
        $candidates = $this->candidates(1, 200);

        $first = $this->picker->pick(new PickRequest(Certification::ClaudeArchitect, $candidates, 20, isWeighted: false, prefersUnseen: false, seenQuestionIds: [], seed: self::SEED));
        $again = $this->picker->pick(new PickRequest(Certification::ClaudeArchitect, array_reverse($candidates), 20, isWeighted: false, prefersUnseen: false, seenQuestionIds: [], seed: self::SEED));
        $other = $this->picker->pick(new PickRequest(Certification::ClaudeArchitect, $candidates, 20, isWeighted: false, prefersUnseen: false, seenQuestionIds: [], seed: self::SEED + 1));

        self::assertEquals($first, $again);
        self::assertNotEquals($first, $other);
    }

    public function testPicksEachQuestionOnceAndNeverMoreThanThePool(): void
    {
        $candidates = $this->candidates(1, 7);

        $picked = $this->picker->pick(new PickRequest(Certification::ClaudeArchitect, $candidates, 10, isWeighted: false, prefersUnseen: false, seenQuestionIds: [], seed: self::SEED));

        $ids = $this->ids($picked);
        sort($ids);
        self::assertSame([1, 2, 3, 4, 5, 6, 7], $ids);
    }

    public function testThePrivateCopyOfAPublicBankTextIsDropped(): void
    {
        $candidates = [
            new PickCandidate(1, 'key-1', Bank::ClaudeArchitect, ExamTopic::ToolDesignMcp, 'what is a tool?', ['s-a', 's-b'], shuffleAnswers: true),
            new PickCandidate(2, 'key-2', Bank::Private, ExamTopic::ToolDesignMcp, 'what is a tool?', ['c-a', 'c-b'], shuffleAnswers: true),
            new PickCandidate(3, 'key-3', Bank::Private, ExamTopic::ToolDesignMcp, 'what is a hook?', ['r-a', 'r-b'], shuffleAnswers: true),
        ];

        $picked = $this->picker->pick(new PickRequest(Certification::ClaudeArchitect, $candidates, 10, isWeighted: false, prefersUnseen: false, seenQuestionIds: [], seed: self::SEED));

        $ids = $this->ids($picked);
        sort($ids);
        self::assertSame([1, 3], $ids);
    }

    public function testATextOfBothBanksIsKeptOnlyInTheFirstBankOfPackOrderWhateverTheIds(): void
    {
        $candidates = [
            new PickCandidate(1, 'key-1', Bank::Private, ExamTopic::ToolDesignMcp, 'what is a tool?', ['p-a', 'p-b'], shuffleAnswers: true),
            new PickCandidate(2, 'key-2', Bank::ClaudeArchitect, ExamTopic::ToolDesignMcp, 'what is a tool?', ['m-a', 'm-b'], shuffleAnswers: true),
            new PickCandidate(3, 'key-3', Bank::ClaudeArchitect, ExamTopic::ClaudeCode, 'what is a hook?', ['t-a', 't-b'], shuffleAnswers: true),
            new PickCandidate(4, 'key-4', Bank::Private, ExamTopic::ClaudeCode, 'what is a hook?', ['u-a', 'u-b'], shuffleAnswers: true),
            new PickCandidate(5, 'key-5', Bank::Private, ExamTopic::ClaudeCode, 'what is a skill?', ['x-a', 'x-b'], shuffleAnswers: true),
        ];

        $picked = $this->picker->pick(new PickRequest(Certification::ClaudeArchitect, $candidates, 20, isWeighted: false, prefersUnseen: false, seenQuestionIds: [], seed: self::SEED));
        $reversed = $this->picker->pick(new PickRequest(Certification::ClaudeArchitect, array_reverse($candidates), 20, isWeighted: false, prefersUnseen: false, seenQuestionIds: [], seed: self::SEED));

        $ids = $this->ids($picked);
        sort($ids);
        self::assertSame([2, 3, 5], $ids);
        self::assertEquals($picked, $reversed);
    }

    public function testWeightedPickDropsTheDuplicatesBeforeItFillsTheQuotas(): void
    {
        $candidates = [
            ...$this->domainPool([30, 30, 30, 30, 30]),
            new PickCandidate(5001, 'private:a:q1', Bank::Private, ExamTopic::ToolDesignMcp, 'question 1001', ['a', 'b'], shuffleAnswers: true),
            new PickCandidate(5002, 'private:a:q2', Bank::Private, ExamTopic::ToolDesignMcp, 'question 1002', ['a', 'b'], shuffleAnswers: true),
        ];
        $seenTools = range(1001, 1030);

        foreach (self::SEEDS as $seed) {
            $picked = $this->picker->pick(new PickRequest(Certification::ClaudeArchitect, $candidates, self::EXAM_LENGTH, isWeighted: true, prefersUnseen: true, seenQuestionIds: $seenTools, seed: $seed));
            $ids = $this->ids($picked);

            self::assertSame([], array_intersect([5001, 5002], $ids));
            self::assertCount(11, array_intersect($seenTools, $ids));
        }
    }

    public function testSameTextInsideOneBankIsKept(): void
    {
        $candidates = [
            new PickCandidate(1, 'key-1', Bank::ClaudeArchitect, ExamTopic::ToolDesignMcp, 'same?', ['a'], shuffleAnswers: true),
            new PickCandidate(2, 'key-2', Bank::ClaudeArchitect, ExamTopic::ToolDesignMcp, 'same?', ['b'], shuffleAnswers: true),
        ];

        $picked = $this->picker->pick(new PickRequest(Certification::ClaudeArchitect, $candidates, 10, isWeighted: false, prefersUnseen: false, seenQuestionIds: [], seed: self::SEED));

        self::assertCount(2, $picked);
    }

    public function testSameTextInsidePrivateBankKeepsOnlyTheCopyOfTheFirstFolder(): void
    {
        $candidates = [
            new PickCandidate(1, 'private:b-pack:q1', Bank::Private, ExamTopic::ToolDesignMcp, 'same?', ['a'], shuffleAnswers: true),
            new PickCandidate(2, 'private:a-pack:q9', Bank::Private, ExamTopic::ToolDesignMcp, 'same?', ['b'], shuffleAnswers: true),
            new PickCandidate(3, 'private:c-pack:q1', Bank::Private, ExamTopic::ToolDesignMcp, 'same?', ['c'], shuffleAnswers: true),
            new PickCandidate(4, 'private:b-pack:q2', Bank::Private, ExamTopic::ToolDesignMcp, 'other?', ['d'], shuffleAnswers: true),
        ];

        $picked = $this->picker->pick(new PickRequest(Certification::ClaudeArchitect, $candidates, 10, isWeighted: false, prefersUnseen: false, seenQuestionIds: [], seed: self::SEED));

        $ids = $this->ids($picked);
        sort($ids);
        self::assertSame([2, 4], $ids);
    }

    public function testFolderOrderDecidesThePrivateCopyNotTheKeyBytes(): void
    {
        $candidates = [
            new PickCandidate(1, 'private:pack-2:q1', Bank::Private, ExamTopic::ToolDesignMcp, 'same?', ['a'], shuffleAnswers: true),
            new PickCandidate(2, 'private:pack:q9', Bank::Private, ExamTopic::ToolDesignMcp, 'same?', ['b'], shuffleAnswers: true),
        ];

        $picked = $this->picker->pick(new PickRequest(Certification::ClaudeArchitect, $candidates, 10, isWeighted: false, prefersUnseen: false, seenQuestionIds: [], seed: self::SEED));

        self::assertSame([2], $this->ids($picked));
    }

    public function testKeptCopyCountsAsSeenWhenTheOwnerAnsweredTheDroppedCopy(): void
    {
        $candidates = [];
        $seen = [];

        foreach (range(1, 5) as $index) {
            $candidates[] = new PickCandidate($index, "private:b:q{$index}", Bank::Private, ExamTopic::ToolDesignMcp, "text {$index}?", ['a'], shuffleAnswers: true);
            $candidates[] = new PickCandidate(10 + $index, "private:a:q{$index}", Bank::Private, ExamTopic::ToolDesignMcp, "text {$index}?", ['b'], shuffleAnswers: true);
            $seen[] = $index;
        }

        $candidates[] = new PickCandidate(99, 'private:a:fresh', Bank::Private, ExamTopic::ToolDesignMcp, 'fresh?', ['c'], shuffleAnswers: true);

        foreach ([1, 2, 3, 4, 5] as $seed) {
            $picked = $this->picker->pick(new PickRequest(Certification::ClaudeArchitect, $candidates, 1, isWeighted: false, prefersUnseen: true, seenQuestionIds: $seen, seed: $seed));
            self::assertSame([99], $this->ids($picked));
        }
    }

    public function testAnsweredRepeatInsideAPublicBankLeavesTheOtherRepeatUnseen(): void
    {
        $candidates = [
            new PickCandidate(7, 'claude-architect:a', Bank::ClaudeArchitect, ExamTopic::ToolDesignMcp, 'same?', ['a'], shuffleAnswers: true),
            new PickCandidate(8, 'claude-architect:b', Bank::ClaudeArchitect, ExamTopic::ToolDesignMcp, 'same?', ['b'], shuffleAnswers: true),
            ...$this->candidates(20, 5),
        ];

        foreach ([1, 2, 3, 4, 5] as $seed) {
            $picked = $this->picker->pick(new PickRequest(Certification::ClaudeArchitect, $candidates, 6, isWeighted: false, prefersUnseen: true, seenQuestionIds: [7], seed: $seed));
            self::assertContains(8, $this->ids($picked));
        }
    }

    public function testPrivateIdsInOneFolderAreComparedInNaturalOrder(): void
    {
        $candidates = [
            new PickCandidate(1, 'private:a:q10', Bank::Private, ExamTopic::ToolDesignMcp, 'same?', ['a'], shuffleAnswers: true),
            new PickCandidate(2, 'private:a:q9', Bank::Private, ExamTopic::ToolDesignMcp, 'same?', ['b'], shuffleAnswers: true),
        ];

        $picked = $this->picker->pick(new PickRequest(Certification::ClaudeArchitect, $candidates, 10, isWeighted: false, prefersUnseen: false, seenQuestionIds: [], seed: self::SEED));

        self::assertSame([2], $this->ids($picked));
    }

    public function testPrivateIdsThatAreNaturallyEqualFallBackToByteOrder(): void
    {
        $candidates = [
            new PickCandidate(1, 'private:a:7', Bank::Private, ExamTopic::ToolDesignMcp, 'same?', ['a'], shuffleAnswers: true),
            new PickCandidate(2, 'private:a:007', Bank::Private, ExamTopic::ToolDesignMcp, 'same?', ['b'], shuffleAnswers: true),
        ];

        $picked = $this->picker->pick(new PickRequest(Certification::ClaudeArchitect, $candidates, 10, isWeighted: false, prefersUnseen: false, seenQuestionIds: [], seed: self::SEED));

        self::assertSame([2], $this->ids($picked));
    }

    public function testPreferUnseenTakesUnseenQuestionsFirst(): void
    {
        $candidates = $this->candidates(1, 30);
        $seen = range(1, 20);

        $picked = $this->picker->pick(new PickRequest(Certification::ClaudeArchitect, $candidates, 10, isWeighted: false, prefersUnseen: true, seenQuestionIds: $seen, seed: self::SEED));

        $ids = $this->ids($picked);
        sort($ids);
        self::assertSame(range(21, 30), $ids);
    }

    public function testUnseenFirstTopsUpWithSeenQuestions(): void
    {
        $candidates = $this->candidates(1, 30);
        $seen = range(1, 25);

        $picked = $this->picker->pick(new PickRequest(Certification::ClaudeArchitect, $candidates, 10, isWeighted: false, prefersUnseen: true, seenQuestionIds: $seen, seed: self::SEED));

        $ids = $this->ids($picked);
        self::assertCount(10, $ids);
        self::assertSame([], array_diff(range(26, 30), $ids));
    }

    public function testShufflesAnswersOnlyWhenTheQuestionAllowsIt(): void
    {
        $keys = ['k1', 'k2', 'k3', 'k4', 'k5', 'k6'];
        $fixed = new PickCandidate(1, 'key-1', Bank::ClaudeArchitect, ExamTopic::ToolDesignMcp, 'fixed', $keys, shuffleAnswers: false);
        $shuffledOnes = [];

        for ($seed = 1; $seed <= 5; ++$seed) {
            $picked = $this->picker->pick(new PickRequest(Certification::ClaudeArchitect, [$fixed, new PickCandidate(2, 'key-2', Bank::ClaudeArchitect, ExamTopic::ToolDesignMcp, 'free', $keys, shuffleAnswers: true)], 2, isWeighted: false, prefersUnseen: false, seenQuestionIds: [], seed: $seed));

            foreach ($picked as $pick) {
                if (1 === $pick->questionId) {
                    self::assertSame($keys, $pick->answerOrder);
                }

                if (2 === $pick->questionId) {
                    $sorted = $pick->answerOrder;
                    sort($sorted);
                    self::assertSame($keys, $sorted);
                    $shuffledOnes[] = $pick->answerOrder;
                }
            }
        }

        self::assertNotSame([$keys, $keys, $keys, $keys, $keys], $shuffledOnes);
    }

    /**
     * @param list<int> $counts the number of questions per domain, in domain order
     *
     * @return list<PickCandidate>
     */
    private function domainPool(array $counts): array
    {
        $result = [];
        $index = 0;

        foreach (self::FIRST_IDS as $topicValue => $firstId) {
            array_push($result, ...$this->candidates($firstId, $counts[$index], ExamTopic::from($topicValue)));
            ++$index;
        }

        return $result;
    }

    /**
     * @return list<PickCandidate>
     */
    private function candidates(int $firstId, int $count, ExamTopic $topic = ExamTopic::AgenticArchitecture): array
    {
        $result = [];

        for ($id = $firstId; $id < $firstId + $count; ++$id) {
            $result[] = new PickCandidate($id, "key-{$id}", Bank::ClaudeArchitect, $topic, "question {$id}", ["{$id}-a", "{$id}-b", "{$id}-c"], shuffleAnswers: true);
        }

        return $result;
    }

    /**
     * @param list<PickedQuestion> $picked
     * @param list<PickCandidate> $candidates
     *
     * @return list<int> the number of picked questions per domain, in domain order
     */
    private function countsPerDomain(array $picked, array $candidates): array
    {
        $result = array_fill_keys(array_keys(self::FIRST_IDS), 0);
        $topics = [];

        foreach ($candidates as $candidate) {
            $topics[$candidate->questionId] = $candidate->examTopic;
        }

        foreach ($picked as $pick) {
            $topicValue = $topics[$pick->questionId]->value;
            $result[$topicValue] = ($result[$topicValue] ?? 0) + 1;
        }

        return array_values($result);
    }

    /**
     * @param list<PickedQuestion> $picked
     *
     * @return list<int>
     */
    private function ids(array $picked): array
    {
        return array_map(static fn (PickedQuestion $pick): int => $pick->questionId, $picked);
    }
}
