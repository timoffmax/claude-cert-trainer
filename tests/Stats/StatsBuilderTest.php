<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Bank\ImportedQuestion;
use App\Entity\Question;
use App\Enum\AttemptMode;
use App\Enum\AttemptStatus;
use App\Enum\Bank;
use App\Enum\Certification;
use App\Enum\ExamTopic;
use App\Enum\FixStatus;
use App\Enum\ReadinessState;
use App\Fix\FixInput;
use App\Fix\FixSaver;
use App\Fix\Regrader;
use App\Repository\QuestionFixRepository;
use App\Stats\ExamScore;
use App\Stats\GroupStats;
use App\Stats\ReviewQueue;
use App\Stats\StatsBuilder;
use App\Stats\StatsReport;
use App\Stats\TopicStats;
use App\Stats\WeakQuestion;
use App\Stats\WeakQuestions;
use App\Tests\AttemptFactoryTrait;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\QuestionFactoryTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class StatsBuilderTest extends KernelTestCase
{
    use AccuracyTotalsTrait;
    use AttemptFactoryTrait;
    use ClockSensitiveTrait;
    use MigratedDatabaseTrait;
    use QuestionFactoryTrait;

    private const string NOW = '2026-12-07 12:00:00';

    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $kernel = self::bootKernel();
        $this->resetDatabase($kernel);
        self::mockTime(new DateTimeImmutable(self::NOW));
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testOnlyScoredItemsOfFinishedOrExpiredAttemptsCount(): void
    {
        $right = $this->question('right');
        $wrong = $this->question('wrong');
        $skipped = $this->question('skipped');
        $disputed = $this->question('disputed');
        $this->storeAttempt($this->entityManager, [[$right, ['right-a']], [$wrong, ['wrong-b']], [$skipped, null], [$disputed, ['disputed-a']]]);
        $this->storeAttempt($this->entityManager, [[$right, ['right-a']]], AttemptMode::Training, AttemptStatus::Expired);
        $this->storeAttempt($this->entityManager, [[$right, ['right-a']], [$wrong, ['wrong-a']]], AttemptMode::Training, AttemptStatus::Abandoned);
        $this->storeAttempt($this->entityManager, [[$right, ['right-a']], [$wrong, ['wrong-a']]], AttemptMode::Training, AttemptStatus::Active);
        self::getContainer()->get(FixSaver::class)->save($disputed, new FixInput(FixStatus::Disputed, [], null, null));

        $report = $this->build();

        $agentic = $this->topic($report, ExamTopic::AgenticArchitecture);
        self::assertSame([4, 2], $this->totals($agentic->allTime));
        self::assertSame([4, 2], $this->totals($report->overall));
        self::assertSame([[Bank::ClaudeArchitect->label(), 4, 2]], $this->groupTotals($report->banks));
        self::assertSame([['1.1 Agentic loops', 4, 2]], $this->groupTotals($report->banks[0]->children));
        self::assertSame([3, 2], [$agentic->poolCount, $agentic->seenCount]);
    }

    public function testStaleFixQuestionLeavesThePoolAndCountsInNoAccuracy(): void
    {
        $plain = $this->question('plain');
        $stale = $this->question('stale');
        $this->storeAttempt($this->entityManager, [[$plain, ['plain-a']], [$stale, ['stale-b']]]);
        self::getContainer()->get(FixSaver::class)->save($stale, new FixInput(FixStatus::Overridden, ['stale-b'], null, null));
        $fix = self::getContainer()->get(QuestionFixRepository::class)->findOneBy(['question' => $stale]);
        self::assertNotNull($fix);
        $stale->applyImport(new ImportedQuestion($stale->getStableKey(), Bank::ClaudeArchitect, $stale->getCategory(), ExamTopic::AgenticArchitecture, $stale->getRelevance(), 'Edited question?', $stale->getAnswers(), shuffleAnswers: true, docPath: null, docUrl: null, help: null, contentHash: hash('sha256', 'edited')));
        $this->entityManager->flush();
        self::assertTrue($fix->isStale());
        self::getContainer()->get(Regrader::class)->regrade($stale, $fix);
        $this->entityManager->flush();

        $report = $this->build();

        $agentic = $this->topic($report, ExamTopic::AgenticArchitecture);
        self::assertSame([1, 1], [$agentic->poolCount, $agentic->seenCount]);
        self::assertSame([1, 1], $this->totals($agentic->allTime));
        self::assertSame([1, 1], $this->totals($agentic->recent));
        self::assertSame([1, 1], $this->totals($report->overall));
        self::assertSame([[Bank::ClaudeArchitect->label(), 1, 1]], $this->groupTotals($report->banks));
        self::assertSame([['Single answer', 1, 1]], $this->groupTotals($report->answerKinds));
    }

    public function testThirtyDayWindowsTrendAndLocalWeekCells(): void
    {
        $question = $this->question('q', topic: ExamTopic::ClaudeCode);
        $this->storeAttempt($this->entityManager, [[$question, ['q-b']]], AttemptMode::Training, at: new DateTimeImmutable('2026-10-20 10:00:00'));
        $this->storeAttempt($this->entityManager, [[$question, ['q-a']], [$this->question('r', topic: ExamTopic::ClaudeCode), ['r-b']]], AttemptMode::Training, at: new DateTimeImmutable('2026-11-20 10:00:00'));
        $this->storeAttempt($this->entityManager, [[$question, ['q-a']]], AttemptMode::Training, at: new DateTimeImmutable('2026-12-06 22:30:00'));

        $report = $this->build();

        $claudeCode = $this->topic($report, ExamTopic::ClaudeCode);
        self::assertSame([4, 2], $this->totals($claudeCode->allTime));
        self::assertSame([3, 2], $this->totals($claudeCode->recent));
        self::assertSame([1, 0], $this->totals($claudeCode->previous));
        self::assertSame(66, $claudeCode->trend());
        self::assertCount(StatsBuilder::GRID_WEEKS, $report->weeks);
        self::assertSame(['2026-W39', '2026-W50'], [$report->weeks[0], $report->weeks[StatsBuilder::GRID_WEEKS - 1]]);
        self::assertSame(['2026-W43', '2026-W47', '2026-W50'], array_keys($claudeCode->weekCells));
        self::assertSame([1, 1], $this->totals($claudeCode->weekCells['2026-W50']));
        self::assertNull($this->topic($report, ExamTopic::AgenticArchitecture)->trend());
    }

    public function testReadinessCountsTheLatestAnswerOfEachQuestionOnceWithTheTopicsCoverage(): void
    {
        $repeated = $this->question('repeated', topic: ExamTopic::ClaudeCode);
        $once = $this->question('once', topic: ExamTopic::ClaudeCode);
        $this->question('unseen', topic: ExamTopic::ClaudeCode);
        $this->storeAttempt($this->entityManager, [[$repeated, ['repeated-b']], [$once, ['once-b']]], AttemptMode::Training, at: new DateTimeImmutable('2026-12-01 10:00:00'));
        $this->storeAttempt($this->entityManager, [[$repeated, ['repeated-b']]], AttemptMode::Drill, at: new DateTimeImmutable('2026-12-02 10:00:00'));
        $this->storeAttempt($this->entityManager, [[$repeated, ['repeated-a']]], AttemptMode::Drill, at: new DateTimeImmutable('2026-12-03 10:00:00'));
        $this->storeAttempt($this->entityManager, [[$once, ['once-a']]], AttemptMode::Drill, AttemptStatus::Active, new DateTimeImmutable('2026-12-04 10:00:00'));

        $claudeCode = $this->topic($this->build(), ExamTopic::ClaudeCode);

        self::assertSame([4, 1], $this->totals($claudeCode->allTime));
        self::assertSame([2, 1], $this->totals($claudeCode->readiness->latest));
        self::assertSame([ExamTopic::ClaudeCode, 3, 2], [$claudeCode->readiness->topic, $claudeCode->readiness->poolCount, $claudeCode->readiness->seenCount]);
        self::assertSame(ReadinessState::NotEnoughData, $claudeCode->readiness->state);
    }

    public function testRetiredQuestionLeavesTheLatestAnswerAccuracyButStaysInTheAllTimeAccuracy(): void
    {
        $live = $this->question('live', topic: ExamTopic::ClaudeCode);
        $retired = $this->question('retired', topic: ExamTopic::ClaudeCode);
        $this->storeAttempt($this->entityManager, [[$live, ['live-a']], [$retired, ['retired-b']]], AttemptMode::Training, at: new DateTimeImmutable('2026-12-01 10:00:00'));
        $retired->retire(new DateTimeImmutable('2026-12-02 10:00:00'));
        $this->entityManager->flush();

        $claudeCode = $this->topic($this->build(), ExamTopic::ClaudeCode);

        self::assertSame([2, 1], $this->totals($claudeCode->allTime));
        self::assertSame([1, 1], $this->totals($claudeCode->readiness->latest));
        self::assertSame([1, 1], [$claudeCode->readiness->poolCount, $claudeCode->readiness->seenCount]);
    }

    public function testTimedExamScoresAndAnswerKinds(): void
    {
        $single = $this->question('single');
        $multi = $this->question('multi', [true, true, false, false]);
        $this->storeAttempt($this->entityManager, [[$single, ['single-a']], [$multi, ['multi-a']]], AttemptMode::TimedExam, at: new DateTimeImmutable('2026-12-01 10:00:00'));
        $this->storeAttempt($this->entityManager, [[$single, ['single-a']], [$multi, ['multi-a', 'multi-b']]], AttemptMode::TimedExam, AttemptStatus::Expired, new DateTimeImmutable('2026-12-02 10:00:00'));
        $this->storeAttempt($this->entityManager, [[$single, ['single-a']]], AttemptMode::TimedExam, AttemptStatus::Abandoned);
        $this->storeAttempt($this->entityManager, [[$multi, ['multi-a', 'multi-b']]], AttemptMode::Exam);

        $report = $this->build();

        $scores = array_map(static fn (ExamScore $score): array => [$score->finishedAt->format('Y-m-d'), $score->accuracy->percent()], $report->examScores);
        self::assertSame([['2026-12-01', 50], ['2026-12-02', 100]], $scores);
        self::assertSame([['Single answer', 2, 2], ['Multiple answers', 3, 2]], $this->groupTotals($report->answerKinds));
    }

    public function testEachBankListsItsTaskStatementsAndAPrivatePackKeepsItsOwnGroup(): void
    {
        $loops = $this->question('loops');
        $interfaces = $this->makeQuestion('interfaces', category: '2.1 Tool interfaces', examTopic: ExamTopic::ToolDesignMcp);
        $private = $this->makeQuestion('private', bank: Bank::Private, category: '1.1 Agentic loops');
        $this->entityManager->persist($interfaces);
        $this->entityManager->persist($private);
        $this->entityManager->flush();
        $this->storeAttempt($this->entityManager, [[$loops, ['loops-a']], [$interfaces, ['interfaces-b']], [$private, ['private-a']]]);
        $this->storeAttempt($this->entityManager, [[$loops, ['loops-b']]], AttemptMode::Training);

        $report = $this->build();
        $banks = [];

        foreach ($report->banks as $bank) {
            $banks[$bank->label] = $this->groupTotals($bank->children);
        }

        self::assertSame(
            [
                'Claude Architect' => [['1.1 Agentic loops', 2, 1], ['2.1 Tool interfaces', 1, 0]],
                'Private packs' => [['1.1 Agentic loops', 1, 1]],
            ],
            $banks,
        );
        self::assertSame([4, 2], $this->totals($report->overall));
    }

    public function testWeakQuestionsUseOnlyScoredAnswersOfClosedAttemptsAndSkipExcludedOnes(): void
    {
        $weak = $this->question('weak', topic: ExamTopic::ToolDesignMcp);
        $recovered = $this->question('recovered');
        $abandonedOnly = $this->question('abandoned');
        $excluded = $this->question('excluded');
        $this->storeAttempt($this->entityManager, [[$weak, ['weak-b']], [$recovered, ['recovered-b']], [$excluded, ['excluded-b']]], at: new DateTimeImmutable('2026-12-01 10:00:00'));
        $this->storeAttempt($this->entityManager, [[$weak, ['weak-a']], [$recovered, ['recovered-a']]], AttemptMode::Drill, at: new DateTimeImmutable('2026-12-02 10:00:00'));
        $this->storeAttempt($this->entityManager, [[$recovered, ['recovered-a']]], AttemptMode::Drill, AttemptStatus::Expired, new DateTimeImmutable('2026-12-03 10:00:00'));
        $this->storeAttempt($this->entityManager, [[$weak, ['weak-a']]], AttemptMode::Drill, AttemptStatus::Active, new DateTimeImmutable('2026-12-04 10:00:00'));
        $this->storeAttempt($this->entityManager, [[$abandonedOnly, ['abandoned-b']]], AttemptMode::Training, AttemptStatus::Abandoned);
        self::getContainer()->get(FixSaver::class)->save($excluded, new FixInput(FixStatus::Excluded, [], null, null));
        $weakQuestions = self::getContainer()->get(WeakQuestions::class);

        $all = $weakQuestions->find($this->testUser($this->entityManager), Certification::ClaudeArchitect, null);

        self::assertSame(['weak'], $this->keys($all));
        self::assertSame(1, $all[0]->spot->rightStreak);
        self::assertSame('2026-12-01 10:00', $all[0]->lastWrongAt->format('Y-m-d H:i'));
        self::assertSame(['weak'], $this->keys($weakQuestions->find($this->testUser($this->entityManager), Certification::ClaudeArchitect, ExamTopic::ToolDesignMcp)));
        self::assertSame([], $weakQuestions->find($this->testUser($this->entityManager), Certification::ClaudeArchitect, ExamTopic::AgenticArchitecture));
    }

    public function testStatsAndWeakQuestionsCountOnlyTheUsersOwnAttempts(): void
    {
        $mine = $this->question('mine', topic: ExamTopic::ClaudeCode);
        $theirs = $this->question('theirs', topic: ExamTopic::ClaudeCode);
        $other = $this->testUser($this->entityManager, 'other');
        $this->storeAttempt($this->entityManager, [[$mine, ['mine-a']]], AttemptMode::TimedExam, at: new DateTimeImmutable('2026-12-01 10:00:00'));
        $this->storeAttempt($this->entityManager, [[$theirs, ['theirs-b']], [$mine, ['mine-b']]], AttemptMode::TimedExam, at: new DateTimeImmutable('2026-12-02 10:00:00'), user: $other);

        $report = $this->build();
        $claudeCode = $this->topic($report, ExamTopic::ClaudeCode);

        self::assertSame([1, 1], $this->totals($report->overall));
        self::assertSame(1, $claudeCode->seenCount);
        self::assertCount(1, $report->examScores);
        self::assertSame([], self::getContainer()->get(WeakQuestions::class)->find($this->testUser($this->entityManager), Certification::ClaudeArchitect, null));
        self::assertSame(['theirs', 'mine'], $this->keys(self::getContainer()->get(WeakQuestions::class)->find($other, Certification::ClaudeArchitect, null)));
    }

    public function testUnansweredExamQuestionCountsAsWrongButIsNeitherWeakNorScheduledNorInTheReadiness(): void
    {
        $skipped = $this->question('skipped');
        $notKnown = $this->question('not-known');
        $answered = $this->question('answered');
        $user = $this->testUser($this->entityManager);
        $this->storeAttempt($this->entityManager, [[$skipped, null], [$notKnown, []], [$answered, ['answered-a']]], AttemptMode::Exam, at: new DateTimeImmutable('2026-12-03 10:00:00'));

        $weak = self::getContainer()->get(WeakQuestions::class)->find($user, Certification::ClaudeArchitect, null);
        $schedule = self::getContainer()->get(ReviewQueue::class)->scheduleOf($user, Certification::ClaudeArchitect);
        $report = $this->build();
        $agentic = $this->topic($report, ExamTopic::AgenticArchitecture);

        self::assertSame(['not-known'], $this->keys($weak));
        self::assertSame('2026-12-03 10:00', $weak[0]->lastWrongAt->format('Y-m-d H:i'));
        self::assertSame([(int)$notKnown->getId(), (int)$answered->getId()], $schedule->questionIds());
        self::assertSame([2, 1], $this->totals($agentic->readiness->latest));
        self::assertSame([3, 1], $this->totals($report->overall));
        self::assertSame([3, 1], $this->totals($agentic->allTime));
        self::assertSame(2, $agentic->seenCount);
    }

    public function testUnansweredExamQuestionKeepsTheStateOfItsEarlierAnswers(): void
    {
        $known = $this->question('known');
        $missed = $this->question('missed');
        $user = $this->testUser($this->entityManager);
        $this->storeAttempt($this->entityManager, [[$known, ['known-a']], [$missed, ['missed-b']]], AttemptMode::Training, at: new DateTimeImmutable('2026-12-01 10:00:00'));
        $this->storeAttempt($this->entityManager, [[$known, null], [$missed, null]], AttemptMode::TimedExam, AttemptStatus::Expired, new DateTimeImmutable('2026-12-03 10:00:00'));

        $weak = self::getContainer()->get(WeakQuestions::class)->find($user, Certification::ClaudeArchitect, null);
        $report = $this->build();

        self::assertSame(['missed'], $this->keys($weak));
        self::assertSame('2026-12-01 10:00', $weak[0]->lastWrongAt->format('Y-m-d H:i'));
        self::assertSame([2, 1], $this->totals($this->topic($report, ExamTopic::AgenticArchitecture)->readiness->latest));
        self::assertSame([4, 1], $this->totals($report->overall));
        self::assertSame([2, 0], $this->totals($report->examScores[0]->accuracy));
    }

    /**
     * @param list<bool> $correctFlags
     */
    private function question(string $key, array $correctFlags = [true, false, false, false], ExamTopic $topic = ExamTopic::AgenticArchitecture): Question
    {
        $question = $this->makeQuestion($key, $correctFlags, examTopic: $topic);
        $this->entityManager->persist($question);
        $this->entityManager->flush();

        return $question;
    }

    private function build(): StatsReport
    {
        return self::getContainer()->get(StatsBuilder::class)->build($this->testUser($this->entityManager), Certification::ClaudeArchitect);
    }

    private function topic(StatsReport $report, ExamTopic $topic): TopicStats
    {
        $rows = array_values(array_filter($report->topics, static fn (TopicStats $row): bool => $topic === $row->topic));
        self::assertCount(1, $rows);

        return $rows[0];
    }

    /**
     * @param list<GroupStats> $groups
     *
     * @return list<array{string, int, int}>
     */
    private function groupTotals(array $groups): array
    {
        return array_map(static fn (GroupStats $group): array => [$group->label, $group->accuracy->total, $group->accuracy->correct], $groups);
    }

    /**
     * @param list<WeakQuestion> $weakQuestions
     *
     * @return list<string>
     */
    private function keys(array $weakQuestions): array
    {
        return array_map(static fn (WeakQuestion $weak): string => substr($weak->question->getStableKey(), strlen('claude-architect:')), $weakQuestions);
    }
}
