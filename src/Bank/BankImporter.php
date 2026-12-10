<?php

declare(strict_types=1);

namespace App\Bank;

use App\Check\CheckCounts;
use App\Check\CheckSync;
use App\Entity\BankImport;
use App\Entity\Question;
use App\Enum\Pack;
use App\Fix\Regrader;
use App\Kernel;
use App\Repository\BankImportRepository;
use App\Repository\QuestionFixRepository;
use App\Repository\QuestionRepository;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use UnexpectedValueException;

/**
 * Upserts each pack's questions by stable key: inserts, updates, retires missing rows and revives returning ones, and
 * attaches the answer checks. It never deletes a question or writes a fix; a changed question with a fix is regraded.
 */
final readonly class BankImporter
{
    /**
     * Takes the pack reader, the duplicate filter, the row builder, the entity manager, the repositories, the regrader,
     * the check writer and the clock.
     *
     * @param PackReader $packReader
     * @param DuplicateFilter $duplicateFilter
     * @param QuestionBuilder $questionBuilder
     * @param EntityManagerInterface $entityManager
     * @param QuestionRepository $questionRepository
     * @param BankImportRepository $bankImportRepository
     * @param QuestionFixRepository $questionFixRepository
     * @param Regrader $regrader
     * @param CheckSync $checkSync
     * @param ClockInterface $clock
     */
    public function __construct(
        private PackReader $packReader,
        private DuplicateFilter $duplicateFilter,
        private QuestionBuilder $questionBuilder,
        private EntityManagerInterface $entityManager,
        private QuestionRepository $questionRepository,
        private BankImportRepository $bankImportRepository,
        private QuestionFixRepository $questionFixRepository,
        private Regrader $regrader,
        private CheckSync $checkSync,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Imports the packs in order, one transaction each; a private pack leaves out the texts of the earlier packs. $ifChanged skips a pack whose input hash matches its last import; $dryRun only counts.
     *
     * @param list<Pack> $packs
     * @param BankFolders $folders
     * @param bool $ifChanged
     * @param bool $dryRun
     *
     * @return list<ImportReport>
     */
    public function import(array $packs, BankFolders $folders, bool $ifChanged, bool $dryRun): array
    {
        $result = [];
        $earlierTexts = [];
        $earlierHashes = [];

        foreach ($packs as $pack) {
            $read = $this->packReader->read($pack, $folders);

            if (null !== $read) {
                $contents = $this->duplicateFilter->withoutEarlier($read, $earlierTexts, $earlierHashes);
                $result[] = $this->importPack($contents, $ifChanged, $dryRun);
                $texts = $this->duplicateFilter->texts($contents);
                $earlierTexts += $texts;
                $earlierHashes[] = $contents->filesHash;
            }
        }

        return $result;
    }

    /**
     * Imports one read pack, or skips it when "--if-changed" finds its input hash unchanged.
     *
     * @param PackContents $contents
     * @param bool $ifChanged
     * @param bool $dryRun
     *
     * @return ImportReport
     */
    private function importPack(PackContents $contents, bool $ifChanged, bool $dryRun): ImportReport
    {
        $isSkipped = ($ifChanged && $this->isAlreadyImported($contents));

        return match ($isSkipped) {
            true => $this->skippedReport($contents, $dryRun),
            false => $this->importContents($contents, $dryRun),
        };
    }

    /**
     * Tells whether the last written import of the pack had the same input hash.
     *
     * @param PackContents $contents
     *
     * @return bool
     */
    private function isAlreadyImported(PackContents $contents): bool
    {
        $latest = $this->bankImportRepository->findLatest($contents->pack);
        $latestHash = $latest?->getFilesHash();

        return ($contents->filesHash === $latestHash);
    }

    /**
     * Returns the report of a pack that "--if-changed" skipped.
     *
     * @param PackContents $contents
     * @param bool $dryRun
     *
     * @return ImportReport
     */
    private function skippedReport(PackContents $contents, bool $dryRun): ImportReport
    {
        $questionCount = count($contents->questions);

        return new ImportReport(
            $contents->pack,
            $contents->version,
            $contents->filesHash,
            $questionCount,
            insertedCount: 0,
            updatedCount: 0,
            retiredCount: 0,
            revivedCount: 0,
            unchangedCount: $questionCount,
            isSkipped: true,
            isDryRun: $dryRun,
            duplicateCount: $contents->duplicateCount,
            outOfScopeCount: $contents->outOfScopeCount,
            invalidCount: $contents->invalidCount,
            skippedFolders: $contents->skippedFolders,
            refusedChecks: $contents->checks->refused,
        );
    }

    /**
     * Builds the rows, then counts the changes (dry run) or writes them with a bank_import row in one transaction.
     *
     * @param PackContents $contents
     * @param bool $dryRun
     *
     * @return ImportReport
     */
    private function importContents(PackContents $contents, bool $dryRun): ImportReport
    {
        $imported = $this->questionBuilder->build($contents);
        $result = null;

        if (true === $dryRun) {
            $changes = $this->changes($contents, $imported);
            $checkCounts = $this->checkSync->counts($contents->checks, $imported);
            $result = $this->report($contents, $changes, $checkCounts, isDryRun: true);
        }

        if (false === $dryRun) {
            $writeChanges = fn (): ImportReport => $this->write($contents, $imported);
            $result = $this->entityManager->wrapInTransaction($writeChanges);
        }

        return $result;
    }

    /**
     * Plans one change per imported row, plus a retirement for each live row the pack no longer holds (a row of a
     * skipped private folder stays).
     *
     * @param PackContents $contents
     * @param list<ImportedQuestion> $imported
     *
     * @return list<QuestionChange>
     */
    private function changes(PackContents $contents, array $imported): array
    {
        $result = [];
        $existing = $this->questionRepository->findByPackKeyed($contents->pack);
        $keptPrefixes = $this->skippedKeyPrefixes($contents);
        $importedKeys = [];

        foreach ($imported as $importedQuestion) {
            $stableKey = $importedQuestion->stableKey;
            $importedKeys[$stableKey] = true;
            $question = $existing[$stableKey] ?? null;
            $kind = $this->kind($importedQuestion, $question);
            $result[] = new QuestionChange($kind, $importedQuestion, $question);
        }

        foreach ($existing as $stableKey => $question) {
            $isGone = ((false === isset($importedKeys[$stableKey])) && (false === $question->isRetired()));
            $isKept = $this->startsWithAny($stableKey, $keptPrefixes);

            if ($isGone && (false === $isKept)) {
                $result[] = new QuestionChange(ChangeKind::Retire, imported: null, existing: $question);
            }
        }

        return $result;
    }

    /**
     * Returns the stable key prefixes of the private folders the read skipped.
     *
     * @param PackContents $contents
     *
     * @return list<string>
     */
    private function skippedKeyPrefixes(PackContents $contents): array
    {
        $result = [];
        $bank = $contents->pack->bank();

        foreach ($contents->skippedFolders as $skippedFolder) {
            $result[] = $this->questionBuilder->keyPrefix($bank, $skippedFolder->idPrefix);
        }

        return $result;
    }

    /**
     * Decides what the import does with one imported row and its stored row, if any.
     *
     * @param ImportedQuestion $imported
     * @param Question|null $question
     *
     * @return ChangeKind
     */
    private function kind(ImportedQuestion $imported, ?Question $question): ChangeKind
    {
        return match (true) {
            (null === $question) => ChangeKind::Insert,
            $question->isRetired() => ChangeKind::Revive,
            $question->matchesImport($imported) => ChangeKind::Unchanged,
            default => ChangeKind::Update,
        };
    }

    /**
     * Tells whether the key starts with one of the prefixes.
     *
     * @param string $stableKey
     * @param list<string> $prefixes
     *
     * @return bool
     */
    private function startsWithAny(string $stableKey, array $prefixes): bool
    {
        $result = false;

        foreach ($prefixes as $prefix) {
            $result = $result || str_starts_with($stableKey, $prefix);
        }

        return $result;
    }

    /**
     * Counts the planned changes and the answer checks into the pack's report.
     *
     * @param PackContents $contents
     * @param list<QuestionChange> $changes
     * @param CheckCounts $checkCounts
     * @param bool $isDryRun
     *
     * @return ImportReport
     */
    private function report(PackContents $contents, array $changes, CheckCounts $checkCounts, bool $isDryRun): ImportReport
    {
        $counts = [];

        foreach ($changes as $change) {
            $kindName = $change->kind->name;
            $counts[$kindName] = ($counts[$kindName] ?? 0) + 1;
        }

        $questionCount = count($contents->questions);

        return new ImportReport(
            $contents->pack,
            $contents->version,
            $contents->filesHash,
            $questionCount,
            insertedCount: $counts[ChangeKind::Insert->name] ?? 0,
            updatedCount: $counts[ChangeKind::Update->name] ?? 0,
            retiredCount: $counts[ChangeKind::Retire->name] ?? 0,
            revivedCount: $counts[ChangeKind::Revive->name] ?? 0,
            unchangedCount: $counts[ChangeKind::Unchanged->name] ?? 0,
            isSkipped: false,
            isDryRun: $isDryRun,
            duplicateCount: $contents->duplicateCount,
            outOfScopeCount: $contents->outOfScopeCount,
            invalidCount: $contents->invalidCount,
            skippedFolders: $contents->skippedFolders,
            checkCount: $checkCounts->attachedCount,
            staleCheckCount: $checkCounts->staleCount,
            unmatchedCheckCount: $checkCounts->unmatchedCount,
            unknownKeyCheckCount: $checkCounts->unknownKeyCount,
            refusedChecks: $contents->checks->refused,
        );
    }

    /**
     * Applies the planned changes, attaches the answer checks and records the import; runs inside the transaction.
     *
     * @param PackContents $contents
     * @param list<ImportedQuestion> $imported
     *
     * @return ImportReport
     */
    private function write(PackContents $contents, array $imported): ImportReport
    {
        $now = $this->now();
        $changes = $this->changes($contents, $imported);
        $questions = [];

        foreach ($changes as $change) {
            $question = $this->apply($change, $now);

            if ((null !== $question) && (null !== $change->imported)) {
                $questions[$change->imported->stableKey] = $question;
            }
        }

        $this->regradeFixed($changes);
        $this->checkSync->write($contents->checks, $questions);
        $checkCounts = $this->checkSync->counts($contents->checks, $imported);
        $result = $this->report($contents, $changes, $checkCounts, isDryRun: false);
        $bankImport = new BankImport($result, $now);
        $this->entityManager->persist($bankImport);

        return $result;
    }

    /**
     * Returns the current time in UTC.
     *
     * @return DateTimeImmutable
     */
    private function now(): DateTimeImmutable
    {
        $timeZone = new DateTimeZone(Kernel::TIME_ZONE);
        $now = $this->clock->now();

        return $now->setTimezone($timeZone);
    }

    /**
     * Writes one planned change to the entities and returns the row that the pack still holds (none for a retirement).
     *
     * @param QuestionChange $change
     * @param DateTimeImmutable $now
     *
     * @return Question|null
     */
    private function apply(QuestionChange $change, DateTimeImmutable $now): ?Question
    {
        $isRetirement = (ChangeKind::Retire === $change->kind);

        if (true === $isRetirement) {
            $this->retire($change, $now);
        }

        return match ($change->kind) {
            ChangeKind::Insert => $this->insert($change),
            ChangeKind::Update => $this->update($change),
            ChangeKind::Revive => $this->revive($change),
            ChangeKind::Retire => null,
            ChangeKind::Unchanged => $change->existing,
        };
    }

    /**
     * Persists a new row.
     *
     * @param QuestionChange $change
     *
     * @return Question
     */
    private function insert(QuestionChange $change): Question
    {
        $imported = $this->importedOf($change);
        $result = new Question($imported);
        $this->entityManager->persist($result);

        return $result;
    }

    /**
     * Returns the imported values that an insert, update or revival needs.
     *
     * @param QuestionChange $change
     *
     * @return ImportedQuestion
     */
    private function importedOf(QuestionChange $change): ImportedQuestion
    {
        $result = $change->imported;

        if (null === $result) {
            throw new UnexpectedValueException('The change has no imported values.');
        }

        return $result;
    }

    /**
     * Copies the new values into the stored row.
     *
     * @param QuestionChange $change
     *
     * @return Question
     */
    private function update(QuestionChange $change): Question
    {
        $imported = $this->importedOf($change);
        $result = $this->questionOf($change);
        $result->applyImport($imported);

        return $result;
    }

    /**
     * Returns the stored row that an update, revival or retirement needs.
     *
     * @param QuestionChange $change
     *
     * @return Question
     */
    private function questionOf(QuestionChange $change): Question
    {
        $result = $change->existing;

        if (null === $result) {
            throw new UnexpectedValueException('The change has no stored row.');
        }

        return $result;
    }

    /**
     * Brings a retired row back with the new values.
     *
     * @param QuestionChange $change
     *
     * @return Question
     */
    private function revive(QuestionChange $change): Question
    {
        $imported = $this->importedOf($change);
        $result = $this->questionOf($change);
        $result->revive($imported);

        return $result;
    }

    /**
     * Retires a row the pack no longer holds; its check stays with it.
     *
     * @param QuestionChange $change
     * @param DateTimeImmutable $now
     *
     * @return void
     */
    private function retire(QuestionChange $change, DateTimeImmutable $now): void
    {
        $question = $this->questionOf($change);
        $question->retire($now);
    }

    /**
     * Regrades each updated or revived question that has a fix: its new content may make the fix stale (or current).
     *
     * @param list<QuestionChange> $changes
     *
     * @return void
     */
    private function regradeFixed(array $changes): void
    {
        $questionIds = [];

        foreach ($changes as $change) {
            $isContentChange = ((ChangeKind::Update === $change->kind) || (ChangeKind::Revive === $change->kind));

            if ($isContentChange && (null !== $change->existing)) {
                $questionIds[] = (int)$change->existing->getId();
            }
        }

        $fixes = $this->questionFixRepository->findByQuestionIds($questionIds);

        foreach ($fixes as $fix) {
            $question = $fix->getQuestion();
            $this->regrader->regrade($question, $fix);
        }
    }
}
