<?php

declare(strict_types=1);

namespace App\Tests\Fix;

use App\Bank\ImportedQuestion;
use App\Entity\Question;
use App\Entity\QuestionFix;
use App\Enum\Bank;
use App\Enum\ExamTopic;
use App\Enum\FixStatus;
use App\Enum\Relevance;
use App\Fix\FixInput;
use App\Fix\FixSaver;
use App\Repository\QuestionFixRepository;
use App\Tests\AttemptFactoryTrait;
use App\Tests\DatabaseReadTrait;
use App\Tests\MigratedDatabaseTrait;
use App\Tests\QuestionFactoryTrait;
use App\Tests\TempDirectoryTrait;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class FixExportImportTest extends KernelTestCase
{
    use AttemptFactoryTrait;
    use ClockSensitiveTrait;
    use DatabaseReadTrait;
    use MigratedDatabaseTrait;
    use QuestionFactoryTrait;
    use TempDirectoryTrait;

    private Connection $connection;

    private EntityManagerInterface $entityManager;

    private string $directory;

    /** @var array<string, Question> */
    private array $questions = [];

    protected function setUp(): void
    {
        $kernel = self::bootKernel();
        $this->connection = $this->resetDatabase($kernel);
        self::mockTime(new DateTimeImmutable('2026-12-07 12:00:00'));
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->directory = $this->createTempDirectory('fixes');

        foreach (['over', 'disputed', 'excluded', 'stale', 'plain'] as $name) {
            $this->questions[$name] = $this->makeQuestion($name, [true, false, true, false]);
            $this->entityManager->persist($this->questions[$name]);
        }

        $this->entityManager->flush();
        $saver = self::getContainer()->get(FixSaver::class);
        $saver->save($this->questions['over'], new FixInput(FixStatus::Overridden, ['over-b', 'over-c'], 'B and C', null));
        $saver->save($this->questions['disputed'], new FixInput(FixStatus::Disputed, [], 'Ambiguous', 'https://platform.claude.com/docs/en/agents-and-tools/tool-use/overview'));
        $saver->save($this->questions['excluded'], new FixInput(FixStatus::Excluded, [], null, null));
        $saver->save($this->questions['stale'], new FixInput(FixStatus::Overridden, ['stale-d'], null, null));
        $this->connection->executeStatement("UPDATE question_fix SET based_on_hash = 'an-older-hash' WHERE question_id = ?", [$this->questions['stale']->getId()]);
        $this->entityManager->clear();
    }

    protected function tearDown(): void
    {
        $this->removeTempDirectory($this->directory);
        parent::tearDown();
    }

    public function testExportIsKeyedByStableKeyAndAnswerText(): void
    {
        $file = $this->export();

        $data = $this->decodeFile((string)file_get_contents($file));
        self::assertSame('claude-cert-trainer-fixes', $data['format']);
        self::assertSame(1, $data['version']);
        self::assertSame(['claude-architect:disputed', 'claude-architect:excluded', 'claude-architect:over', 'claude-architect:stale'], array_column($data['fixes'], 'stable_key'));
        $over = $data['fixes'][2];
        self::assertSame(['overridden', ['Answer b of over', 'Answer c of over'], [], 'B and C'], [$over['status'], $over['correct_answers'], $over['correct_keys'], $over['note']]);
        self::assertSame('https://platform.claude.com/docs/en/agents-and-tools/tool-use/overview', $data['fixes'][0]['doc_url']);
        self::assertSame('2026-12-07T12:00:00+00:00', $over['updated_at']);
        self::assertStringEndsWith("\n", (string)file_get_contents($file));
    }

    public function testRoundTripRestoresEveryFixAndAReimportChangesNothing(): void
    {
        $file = $this->export();
        $before = $this->fixRows();
        $this->connection->executeStatement('DELETE FROM question_fix');

        $tester = $this->import($file);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('4 created, 0 updated, 0 unchanged, 0 skipped', $tester->getDisplay());
        self::assertSame($this->withoutIds($before), $this->withoutIds($this->fixRows()));
        $secondFile = "{$this->directory}/second.json";
        $this->export($secondFile);
        self::assertFileEquals($file, $secondFile);
        $stale = self::getContainer()->get(QuestionFixRepository::class)->findStale();
        self::assertCount(1, $stale);

        $again = $this->import($file);

        self::assertStringContainsString('0 created, 0 updated, 4 unchanged, 0 skipped', $again->getDisplay());
    }

    public function testImportFindsAnswersByTextAfterAReorderAndRegrades(): void
    {
        $file = $this->export();
        $this->connection->executeStatement('DELETE FROM question_fix');
        $attempt = $this->storeAttempt($this->entityManager, [[$this->reload('over'), ['over-b', 'over-c']]]);
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT correct_count FROM attempt WHERE id = ?', [$attempt->getId()]));
        $this->entityManager->clear();

        $this->import($file);

        self::assertSame(1, $this->fetchInt($this->connection, 'SELECT correct_count FROM attempt WHERE id = ?', [$attempt->getId()]));
        self::assertSame(1, $this->fetchInt($this->connection, 'SELECT was_scored FROM attempt_item'));
    }

    public function testChangedEntryIsUpdatedAndAMissingFixStays(): void
    {
        $file = $this->export();
        $data = $this->decodeFile((string)file_get_contents($file));
        $data['fixes'][2]['correct_answers'] = ['Answer a of over'];
        unset($data['fixes'][1]);
        $data['fixes'] = array_values($data['fixes']);
        file_put_contents($file, json_encode($data, JSON_THROW_ON_ERROR));

        $tester = $this->import($file);

        self::assertStringContainsString('0 created, 1 updated, 2 unchanged, 0 skipped', $tester->getDisplay());
        self::assertSame(4, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM question_fix'));
        $keys = $this->connection->fetchOne('SELECT f.correct_keys FROM question_fix f JOIN question q ON q.id = f.question_id WHERE q.stable_key = ?', ['claude-architect:over']);
        self::assertSame('["over-a"]', $keys);
    }

    public function testBadEntriesAreSkippedWithTheirReasonAndTheRestIsImported(): void
    {
        $this->connection->executeStatement('DELETE FROM question_fix');
        $entry = static fn (string $stableKey, string $status, array $answers, ?string $docUrl = null): array => [
            'stable_key' => $stableKey,
            'status' => $status,
            'correct_answers' => $answers,
            'correct_keys' => [],
            'note' => null,
            'doc_url' => $docUrl,
            // Current entries: the hash of the question's text key.
            'based_on_hash' => hash('sha256', substr($stableKey, strlen('claude-architect:'))),
            'updated_at' => '2026-12-01T08:00:00+00:00',
        ];
        $file = $this->writeFile([
            $entry('claude-architect:plain', 'overridden', ['Answer b of plain']),
            $entry('claude-architect:gone', 'disputed', []),
            $entry('claude-architect:over', 'overridden', ['No such answer']),
            $entry('claude-architect:disputed', 'maybe', []),
            $entry('claude-architect:excluded', 'disputed', [], 'javascript:alert(1)'),
            $entry('claude-architect:stale', 'overridden', []),
            'not an object',
        ]);

        $tester = $this->import($file);

        $display = $tester->getDisplay();
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('1 created, 0 updated, 0 unchanged, 6 skipped', $display);
        self::assertStringContainsString('Entry 2 (claude-architect:gone): no question has this stable key', $display);
        self::assertStringContainsString('Entry 3 (claude-architect:over): 0 answers have the text "No such answer"', $display);
        self::assertStringContainsString('Entry 4: unknown status', $display);
        self::assertStringContainsString('Entry 5: the doc link is not an http(s) URL', $display);
        self::assertStringContainsString('Entry 6 (claude-architect:stale): an override needs at least one correct answer', $display);
        self::assertStringContainsString('Entry 7: the entry is not an object', $display);
        self::assertSame('["plain-b"]', $this->connection->fetchOne('SELECT correct_keys FROM question_fix'));
    }

    public function testEveryEntryOfARepeatedStableKeyIsSkipped(): void
    {
        $this->connection->executeStatement('DELETE FROM question_fix');
        $entry = fn (string $name, string $status): array => [
            'stable_key' => "claude-architect:{$name}",
            'status' => $status,
            'correct_answers' => [],
            'correct_keys' => [],
            'note' => null,
            'doc_url' => null,
            'based_on_hash' => $this->reload($name)->getContentHash(),
            'updated_at' => '2026-12-01T08:00:00+00:00',
        ];
        $file = $this->writeFile([
            $entry('plain', 'disputed'),
            $entry('over', 'excluded'),
            $entry('plain', 'excluded'),
            $entry('excluded', 'excluded'),
            $entry('excluded', 'maybe'),
        ]);

        $tester = $this->import($file);

        $display = $tester->getDisplay();
        self::assertStringContainsString('1 created, 0 updated, 0 unchanged, 4 skipped', $display);
        self::assertStringContainsString('Entry 1 (claude-architect:plain): the stable key appears more than once', $display);
        self::assertStringContainsString('Entry 3 (claude-architect:plain): the stable key appears more than once', $display);
        self::assertStringContainsString('Entry 4 (claude-architect:excluded): the stable key appears more than once', $display);
        self::assertStringContainsString('Entry 5: unknown status', $display);
        $stableKeys = $this->connection->fetchFirstColumn('SELECT q.stable_key FROM question_fix f JOIN question q ON q.id = f.question_id');
        self::assertSame(['claude-architect:over'], $stableKeys);
    }

    public function testStaleEntryWithGoneAnswerTextsIsStoredStaleForReview(): void
    {
        $this->connection->executeStatement('DELETE FROM question_fix');
        $entry = static fn (string $name, array $answers, string $note): array => [
            'stable_key' => "claude-architect:{$name}",
            'status' => 'overridden',
            'correct_answers' => $answers,
            'correct_keys' => [],
            'note' => $note,
            'doc_url' => null,
            'based_on_hash' => 'an-older-hash',
            'updated_at' => '2026-12-01T08:00:00+00:00',
        ];
        $file = $this->writeFile([
            $entry('over', ['Answer b of over', 'A text the bank changed'], 'B, and the old text'),
            $entry('stale', ['Only a text the bank changed'], 'The old text'),
        ]);

        $tester = $this->import($file);

        $display = $tester->getDisplay();
        self::assertStringContainsString('2 created, 0 updated, 0 unchanged, 0 skipped', $display);
        self::assertStringContainsString('Note: Entry 1 (claude-architect:over): the answer text "A text the bank changed" matches no single answer of the changed question; the note keeps it', $display);
        self::assertStringContainsString('Note: Entry 2 (claude-architect:stale): the answer text "Only a text the bank changed" matches no single answer of the changed question; the note keeps it', $display);
        self::assertStringContainsString('Note: Entry 2 (claude-architect:stale): the override keeps no correct answer of the changed question: stored as disputed for review', $display);
        $rows = $this->connection->fetchAllAssociative('SELECT q.stable_key, f.status, f.correct_keys, f.note, f.based_on_hash FROM question_fix f JOIN question q ON q.id = f.question_id ORDER BY q.stable_key');
        self::assertSame([
            ['stable_key' => 'claude-architect:over', 'status' => 'overridden', 'correct_keys' => '["over-b"]', 'note' => "B, and the old text\nUnresolved answer texts from import: \"A text the bank changed\"", 'based_on_hash' => 'an-older-hash'],
            ['stable_key' => 'claude-architect:stale', 'status' => 'disputed', 'correct_keys' => '[]', 'note' => "The old text\nUnresolved answer texts from import: \"Only a text the bank changed\"", 'based_on_hash' => 'an-older-hash'],
        ], $rows);
        $needsReview = self::getContainer()->get(QuestionFixRepository::class)->findNeedsReview();
        self::assertCount(2, $needsReview);

        $again = $this->import($file);

        self::assertStringContainsString('0 created, 0 updated, 2 unchanged, 0 skipped', $again->getDisplay());
        $exported = (string)file_get_contents($this->export());
        self::assertStringContainsString('Unresolved answer texts from import: \\"A text the bank changed\\"', $exported);
    }

    public function testUnresolvedTextsAreJsonEncodedOnceAndEscapedInTheReport(): void
    {
        $this->connection->executeStatement('DELETE FROM question_fix');
        $file = $this->writeFile([
            [
                'stable_key' => 'claude-architect:over',
                'status' => 'overridden',
                'correct_answers' => ['Answer b of over', 'Say "hi", then', "two\nlines", 'Say "hi", then', '<info>tag</info> and </>'],
                'correct_keys' => [],
                'note' => null,
                'doc_url' => null,
                'based_on_hash' => 'an-older-hash',
                'updated_at' => '2026-12-01T08:00:00+00:00',
            ],
        ]);

        $tester = $this->import($file);

        $display = $tester->getDisplay();
        self::assertStringContainsString('1 created, 0 updated, 0 unchanged, 0 skipped', $display);
        self::assertSame(1, substr_count($display, 'the answer text "Say \\"hi\\", then" matches'));
        self::assertStringContainsString('Note: Entry 1 (claude-architect:over): the answer text "<info>tag</info> and </>" matches', $display);
        $note = $this->connection->fetchOne('SELECT note FROM question_fix');
        self::assertSame('Unresolved answer texts from import: "Say \\"hi\\", then", "two\\nlines", "<info>tag</info> and </>"', $note);
    }

    public function testANoteWithoutRoomKeepsTheFixAndLeavesOutTheAddedLine(): void
    {
        $this->connection->executeStatement('DELETE FROM question_fix');
        $ownNote = str_repeat('n', 1990);
        $file = $this->writeFile([
            [
                'stable_key' => 'claude-architect:over',
                'status' => 'overridden',
                'correct_answers' => ['Answer b of over', 'A text the bank changed'],
                'correct_keys' => [],
                'note' => $ownNote,
                'doc_url' => null,
                'based_on_hash' => 'an-older-hash',
                'updated_at' => '2026-12-01T08:00:00+00:00',
            ],
        ]);

        $tester = $this->import($file);

        $display = $tester->getDisplay();
        self::assertStringContainsString('1 created, 0 updated, 0 unchanged, 0 skipped', $display);
        self::assertStringContainsString('Note: Entry 1 (claude-architect:over): the answer text "A text the bank changed" matches no single answer of the changed question; the note has no room for the line of unresolved answer texts, so the note does not keep it', $display);
        self::assertStringNotContainsString('the note keeps it', $display);
        $row = $this->connection->fetchAssociative('SELECT status, correct_keys, note FROM question_fix');
        self::assertSame(['status' => 'overridden', 'correct_keys' => '["over-b"]', 'note' => $ownNote], $row);
    }

    public function testRepeatedAnswerTextOrAGoneAnswerIsKeptAsItsKeyAndComesBack(): void
    {
        $answers = [
            ['key' => 'dup-a', 'label' => 'A', 'text' => 'Yes', 'correct' => true],
            ['key' => 'dup-a#2', 'label' => 'B', 'text' => 'Yes', 'correct' => false],
            ['key' => 'dup-c', 'label' => 'C', 'text' => 'No', 'correct' => false],
        ];
        $duplicate = new Question(new ImportedQuestion('claude-architect:dup', Bank::ClaudeArchitect, '1.1 Agentic loops', ExamTopic::AgenticArchitecture, Relevance::Current, 'Twice?', $answers, shuffleAnswers: true, docPath: null, docUrl: null, help: null, contentHash: hash('sha256', 'dup')));
        $this->entityManager->persist($duplicate);
        $this->entityManager->persist(new QuestionFix($duplicate, FixStatus::Overridden, ['dup-a#2', 'dup-c'], null, null, new DateTimeImmutable('2026-12-07 12:00:00')));
        $this->entityManager->persist(new QuestionFix($this->reload('plain'), FixStatus::Overridden, ['plain-gone'], null, null, new DateTimeImmutable('2026-12-07 12:00:00')));
        $this->entityManager->flush();
        $this->connection->executeStatement("UPDATE question_fix SET based_on_hash = 'an-older-hash' WHERE question_id = ?", [$this->questions['plain']->getId()]);
        $this->entityManager->clear();
        $file = $this->export();
        $data = $this->decodeFile((string)file_get_contents($file));
        $byKey = array_column($data['fixes'], null, 'stable_key');

        self::assertSame([['No'], ['dup-a#2']], [$byKey['claude-architect:dup']['correct_answers'], $byKey['claude-architect:dup']['correct_keys']]);
        self::assertSame([[], ['plain-gone']], [$byKey['claude-architect:plain']['correct_answers'], $byKey['claude-architect:plain']['correct_keys']]);

        $this->connection->executeStatement('DELETE FROM question_fix');
        $this->import($file);

        $keys = $this->fetchNullableString($this->connection, 'SELECT f.correct_keys FROM question_fix f JOIN question q ON q.id = f.question_id WHERE q.stable_key = ?', ['claude-architect:dup']);
        self::assertSame(['dup-c', 'dup-a#2'], json_decode((string)$keys, associative: true, flags: JSON_THROW_ON_ERROR));
        $plainKeys = $this->connection->fetchOne('SELECT f.correct_keys FROM question_fix f JOIN question q ON q.id = f.question_id WHERE q.stable_key = ?', ['claude-architect:plain']);
        self::assertSame('["plain-gone"]', $plainKeys);
    }

    public function testKeysThatLookNumericAreUnchangedInEveryOrder(): void
    {
        $keys = ['1e1111111111', '5f0000000000', '900000000000'];
        $answers = array_map(static fn (string $key): array => ['key' => $key, 'label' => $key, 'text' => "Text {$key}", 'correct' => true], $keys);
        $hex = new Question(new ImportedQuestion('claude-architect:hex', Bank::ClaudeArchitect, '1.1 Agentic loops', ExamTopic::AgenticArchitecture, Relevance::Current, 'Hex?', $answers, shuffleAnswers: true, docPath: null, docUrl: null, help: null, contentHash: hash('sha256', 'hex')));
        $this->entityManager->persist($hex);
        $this->entityManager->persist(new QuestionFix($hex, FixStatus::Overridden, $keys, null, null, new DateTimeImmutable('2026-12-07 12:00:00')));
        $this->entityManager->flush();

        foreach ([[0, 1, 2], [0, 2, 1], [1, 0, 2], [1, 2, 0], [2, 0, 1], [2, 1, 0]] as $order) {
            $file = $this->writeFile([
                [
                    'stable_key' => 'claude-architect:hex',
                    'status' => 'overridden',
                    'correct_answers' => [],
                    'correct_keys' => array_map(static fn (int $index): string => $keys[$index], $order),
                    'note' => null,
                    'doc_url' => null,
                    'based_on_hash' => hash('sha256', 'hex'),
                    'updated_at' => '2026-12-07T12:00:00+00:00',
                ],
            ]);

            $tester = $this->import($file, dryRun: true);

            self::assertStringContainsString('0 created, 0 updated, 1 unchanged, 0 skipped', $tester->getDisplay(), implode(',', $order));
        }
    }

    public function testCurrentOverrideWithAKeyTheQuestionLacksIsSkipped(): void
    {
        $this->connection->executeStatement('DELETE FROM question_fix');
        $file = $this->writeFile([
            [
                'stable_key' => 'claude-architect:plain',
                'status' => 'overridden',
                'correct_answers' => [],
                'correct_keys' => ['zzz'],
                'note' => null,
                'doc_url' => null,
                'based_on_hash' => $this->reload('plain')->getContentHash(),
                'updated_at' => '2026-12-01T08:00:00+00:00',
            ],
        ]);

        $tester = $this->import($file);

        self::assertStringContainsString('0 created, 0 updated, 0 unchanged, 1 skipped', $tester->getDisplay());
        self::assertStringContainsString('Entry 1 (claude-architect:plain): a correct key does not belong to the question', $tester->getDisplay());
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM question_fix'));
    }

    public function testDocLinkEndingInANewlineIsSkipped(): void
    {
        $this->connection->executeStatement('DELETE FROM question_fix');
        $file = $this->writeFile([
            [
                'stable_key' => 'claude-architect:plain',
                'status' => 'disputed',
                'correct_answers' => [],
                'correct_keys' => [],
                'note' => null,
                'doc_url' => "https://platform.claude.com/docs\n",
                'based_on_hash' => $this->reload('plain')->getContentHash(),
                'updated_at' => '2026-12-01T08:00:00+00:00',
            ],
        ]);

        $tester = $this->import($file);

        self::assertStringContainsString('Entry 1: the doc link is not an http(s) URL', $tester->getDisplay());
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM question_fix'));
    }

    public function testOlderEntryKeepsAFixSavedLaterUnlessOverwriteNewerIsPassed(): void
    {
        $file = $this->export();
        self::mockTime(new DateTimeImmutable('2026-12-08 09:30:00'));
        $saver = self::getContainer()->get(FixSaver::class);
        $saver->save($this->reload('over'), new FixInput(FixStatus::Overridden, ['over-a'], 'Only A', null));
        $this->entityManager->clear();
        $before = $this->fixRows();

        $tester = $this->import($file);

        $display = $tester->getDisplay();
        self::assertStringContainsString('0 created, 0 updated, 3 unchanged, 1 skipped', $display);
        self::assertStringContainsString('Entry 3 (claude-architect:over): the stored fix was saved later, at 2026-12-08 09:30 UTC', $display);
        self::assertStringContainsString('1 stored fixes were saved after their entry and stay; --overwrite-newer replaces them.', $display);
        self::assertSame($before, $this->fixRows());

        $overwrite = $this->import($file, overwriteNewer: true);

        self::assertStringContainsString('0 created, 1 updated, 3 unchanged, 0 skipped', $overwrite->getDisplay());
        $keys = $this->connection->fetchOne('SELECT f.correct_keys FROM question_fix f JOIN question q ON q.id = f.question_id WHERE q.stable_key = ?', ['claude-architect:over']);
        self::assertSame('["over-b","over-c"]', $keys);
    }

    public function testDryRunWritesNothing(): void
    {
        $file = $this->export();
        $this->connection->executeStatement('DELETE FROM question_fix');

        $tester = $this->import($file, dryRun: true);

        self::assertStringContainsString('4 created, 0 updated, 0 unchanged, 0 skipped (dry run, nothing written)', $tester->getDisplay());
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM question_fix'));
    }

    public function testFileOfAnotherFormatFailsAndWritesNothing(): void
    {
        $this->connection->executeStatement('DELETE FROM question_fix');
        $file = "{$this->directory}/bad.json";

        foreach (['{"format": "other", "version": 1, "fixes": []}', '{"format": "claude-cert-trainer-fixes", "version": 2, "fixes": []}', 'not json', '[1, 2]'] as $content) {
            file_put_contents($file, $content);
            $tester = $this->import($file);
            self::assertSame(Command::FAILURE, $tester->getStatusCode(), $content);
        }

        $missing = $this->import("{$this->directory}/missing.json");
        self::assertSame(Command::FAILURE, $missing->getStatusCode());
        self::assertSame(0, $this->fetchInt($this->connection, 'SELECT COUNT(*) FROM question_fix'));
    }

    public function testExportWithoutFileWritesToStdout(): void
    {
        $tester = $this->tester('app:fixes:export');

        $tester->execute([]);

        $data = $this->decodeFile($tester->getDisplay());
        self::assertCount(4, $data['fixes']);
    }

    private function export(?string $file = null): string
    {
        $path = $file ?? "{$this->directory}/fixes.json";
        $tester = $this->tester('app:fixes:export');
        self::assertSame(Command::SUCCESS, $tester->execute(['file' => $path]));
        self::assertFileDoesNotExist("{$path}.tmp");

        return $path;
    }

    private function import(string $file, bool $dryRun = false, bool $overwriteNewer = false): CommandTester
    {
        $this->entityManager->clear();
        $tester = $this->tester('app:fixes:import');
        $tester->execute(['file' => $file, '--dry-run' => $dryRun, '--overwrite-newer' => $overwriteNewer]);

        return $tester;
    }

    /**
     * @param list<mixed> $fixes
     */
    private function writeFile(array $fixes): string
    {
        $file = "{$this->directory}/hand.json";
        file_put_contents($file, json_encode(['format' => 'claude-cert-trainer-fixes', 'version' => 1, 'fixes' => $fixes], JSON_THROW_ON_ERROR));

        return $file;
    }

    private function tester(string $command): CommandTester
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);
        $application = new Application($kernel);

        return new CommandTester($application->find($command));
    }

    /**
     * @return array{format: mixed, version: mixed, fixes: list<array<mixed>>}
     */
    private function decodeFile(string $json): array
    {
        $data = json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        $fixes = $data['fixes'] ?? null;
        self::assertIsList($fixes);
        $result = ['format' => $data['format'] ?? null, 'version' => $data['version'] ?? null, 'fixes' => []];

        foreach ($fixes as $fix) {
            self::assertIsArray($fix);
            $result['fixes'][] = $fix;
        }

        return $result;
    }

    private function reload(string $name): Question
    {
        $question = $this->entityManager->find(Question::class, $this->questions[$name]->getId());
        self::assertInstanceOf(Question::class, $question);

        return $question;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fixRows(): array
    {
        return $this->connection->fetchAllAssociative('SELECT * FROM question_fix ORDER BY question_id');
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function withoutIds(array $rows): array
    {
        return array_map(static function (array $row): array {
            unset($row['id']);

            return $row;
        }, $rows);
    }
}
