<?php

declare(strict_types=1);

namespace App\Fix;

use App\Entity\Question;
use App\Entity\QuestionFix;
use App\Enum\FixStatus;
use App\Kernel;
use App\Repository\QuestionFixRepository;
use App\Repository\QuestionRepository;
use App\Support\RawData;
use Doctrine\ORM\EntityManagerInterface;
use JsonException;
use UnexpectedValueException;

/**
 * Reads a fixes JSON file back: each entry finds its question by stable key and its correct answers by text. Every
 * write and its regrading run in one transaction; a skipped entry writes nothing, and a fix missing from the file stays.
 */
final readonly class FixImporter
{
    private const string ERROR_JSON = 'The file is not valid JSON.';

    private const string ERROR_FORMAT = 'The file is not a fixes file of format "' . FixFile::FORMAT . '", version ' . FixFile::VERSION . '.';

    private const string ERROR_DUPLICATE = 'the stable key appears more than once';

    private const string ERROR_UNKNOWN_QUESTION = 'no question has this stable key';

    private const string ERROR_NO_KEYS = 'an override needs at least one correct answer';

    private const string ERROR_UNKNOWN_KEY = 'a correct key does not belong to the question';

    /** The newer stored fix's save time in TIME_FORMAT, then the time zone of every stored time. */
    private const string ERROR_STORED_NEWER = 'the stored fix was saved later, at %s %s';

    /** The unresolved text, JSON-encoded. */
    private const string REMARK_UNRESOLVED_KEPT = 'the answer text %s matches no single answer of the changed question; the note keeps it';

    private const string REMARK_UNRESOLVED_DROPPED = 'the answer text %s matches no single answer of the changed question; the note has no room for the line of unresolved answer texts, so the note does not keep it';

    private const int TEXT_JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    /** A stale override with no key left would grade with no correct answer if its question became current again. */
    private const string REMARK_DISPUTED = 'the override keeps no correct answer of the changed question: stored as disputed for review';

    private const string UNRESOLVED_PREFIX = 'Unresolved answer texts from import: ';

    private const string UNRESOLVED_SEPARATOR = ', ';

    private const string NOTE_LINE_BREAK = "\n";

    private const string TIME_FORMAT = 'Y-m-d H:i';

    /**
     * Takes the entity manager, the repositories and the regrader.
     *
     * @param EntityManagerInterface $entityManager
     * @param QuestionRepository $questionRepository
     * @param QuestionFixRepository $questionFixRepository
     * @param Regrader $regrader
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private QuestionRepository $questionRepository,
        private QuestionFixRepository $questionFixRepository,
        private Regrader $regrader,
    ) {
    }

    /**
     * Decodes the file content and imports it; a dry run only counts, and a stored fix saved after its entry stays
     * unless overwriteNewer is set.
     *
     * @param string $json
     * @param bool $dryRun
     * @param bool $overwriteNewer
     *
     * @return FixImportReport
     *
     * @throws InvalidFixFileException when the content is not a fixes file
     */
    public function importJson(string $json, bool $dryRun, bool $overwriteNewer): FixImportReport
    {
        try {
            $data = json_decode($json, associative: true, depth: FixFile::JSON_DEPTH, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidFixFileException(self::ERROR_JSON, previous: $exception);
        }

        return $this->import($data, $dryRun, $overwriteNewer);
    }

    /**
     * Imports decoded file data; a dry run only counts, and a stored fix saved after its entry stays unless
     * overwriteNewer is set.
     *
     * @param mixed $data
     * @param bool $dryRun
     * @param bool $overwriteNewer
     *
     * @return FixImportReport
     *
     * @throws InvalidFixFileException when the data is not a fixes file
     */
    public function import(mixed $data, bool $dryRun, bool $overwriteNewer): FixImportReport
    {
        $rawEntries = $this->rawEntries($data);
        $keyCounts = $this->stableKeyCounts($rawEntries);
        $skipped = [];
        $entries = [];

        foreach ($rawEntries as $index => $rawEntry) {
            $position = $index + 1;

            try {
                $entries[$position] = FixFileEntry::fromArray($rawEntry);
            } catch (UnexpectedValueException $exception) {
                $skipped[] = "Entry {$position}: {$exception->getMessage()}";
            }
        }

        $plan = $this->plan($entries, $skipped, $keyCounts, $overwriteNewer);
        $planned = $plan['planned'];

        if ((false === $dryRun) && ([] !== $planned)) {
            $this->entityManager->wrapInTransaction(fn () => $this->write($planned));
        }

        $createdCount = count(array_filter($planned, static fn (PlannedFix $fix): bool => null === $fix->existing));
        $updatedCount = count($planned) - $createdCount;

        return new FixImportReport(
            $createdCount,
            $updatedCount,
            $plan['unchanged'],
            $plan['skipped'],
            $plan['keptNewer'],
            $dryRun,
            $plan['remarks'],
        );
    }

    /**
     * Counts each stable key over the raw entries, also those that fail their check, so every copy of a key is skipped.
     *
     * @param list<mixed> $rawEntries
     *
     * @return array<string, int>
     */
    private function stableKeyCounts(array $rawEntries): array
    {
        $result = [];

        foreach ($rawEntries as $rawEntry) {
            $stableKey = $this->rawStableKey($rawEntry);

            if (null !== $stableKey) {
                $result[$stableKey] = ($result[$stableKey] ?? 0) + 1;
            }
        }

        return $result;
    }

    /**
     * Returns the stable key string of a raw entry, or null when it has none.
     *
     * @param mixed $rawEntry
     *
     * @return string|null
     */
    private function rawStableKey(mixed $rawEntry): ?string
    {
        $result = null;
        $value = (true === is_array($rawEntry)) ? ($rawEntry[FixFile::KEY_STABLE_KEY] ?? null) : null;

        if (true === is_string($value)) {
            $result = $value;
        }

        return $result;
    }

    /**
     * Returns the entries of the file; anything but the expected format and version is refused.
     *
     * @param mixed $data
     *
     * @return list<mixed>
     */
    private function rawEntries(mixed $data): array
    {
        $fields = RawData::fields($data);
        $format = $fields[FixFile::KEY_FORMAT] ?? null;
        $version = $fields[FixFile::KEY_VERSION] ?? null;
        $result = $fields[FixFile::KEY_FIXES] ?? null;
        $isFixesFile = ((FixFile::FORMAT === $format) && (FixFile::VERSION === $version));
        $isFixesFile = $isFixesFile && is_array($result) && array_is_list($result);

        if (false === $isFixesFile) {
            throw new InvalidFixFileException(self::ERROR_FORMAT);
        }

        return $result;
    }

    /**
     * Decides each checked entry: a write, unchanged, or skipped with its reason (added to the given skips); every
     * entry of a stable key listed more than once is skipped. Counts the skips that keep a later stored fix.
     *
     * @param array<int, FixFileEntry> $entries keyed by their 1-based position in the file
     * @param list<string> $skipped
     * @param array<string, int> $keyCounts
     * @param bool $overwriteNewer
     *
     * @return array{planned: list<PlannedFix>, unchanged: int, skipped: list<string>, keptNewer: int, remarks: list<string>}
     */
    private function plan(array $entries, array $skipped, array $keyCounts, bool $overwriteNewer): array
    {
        $planned = [];
        $remarks = [];
        $unchanged = 0;
        $keptNewerCount = 0;
        $stableKeys = array_column($entries, 'stableKey');
        $uniqueKeys = array_values(array_unique($stableKeys));
        $questions = $this->questionRepository->findByStableKeysKeyed($uniqueKeys);
        $fixes = $this->fixesOf($questions);

        foreach ($entries as $position => $entry) {
            try {
                $isDuplicate = (1 < ($keyCounts[$entry->stableKey] ?? 0));
                $plannedFix = $this->planEntry($entry, $isDuplicate, $questions, $fixes, $overwriteNewer);

                if (null === $plannedFix) {
                    ++$unchanged;
                }

                if (null !== $plannedFix) {
                    $planned[] = $plannedFix;
                    $remarks = [...$remarks, ...$this->positionedRemarks($position, $plannedFix)];
                }
            } catch (StoredFixNewerException $exception) {
                ++$keptNewerCount;
                $skipped[] = "Entry {$position} ({$entry->stableKey}): {$exception->getMessage()}";
            } catch (UnexpectedValueException $exception) {
                $skipped[] = "Entry {$position} ({$entry->stableKey}): {$exception->getMessage()}";
            }
        }

        return ['planned' => $planned, 'unchanged' => $unchanged, 'skipped' => $skipped, 'keptNewer' => $keptNewerCount, 'remarks' => $remarks];
    }

    /**
     * Returns the remarks of a planned fix, each with its entry's position and stable key.
     *
     * @param int $position
     * @param PlannedFix $plannedFix
     *
     * @return list<string>
     */
    private function positionedRemarks(int $position, PlannedFix $plannedFix): array
    {
        $result = [];
        $stableKey = $plannedFix->entry->stableKey;

        foreach ($plannedFix->remarks as $remark) {
            $result[] = "Entry {$position} ({$stableKey}): {$remark}";
        }

        return $result;
    }

    /**
     * Returns the stored fixes of the questions, keyed by question id.
     *
     * @param array<string, Question> $questions
     *
     * @return array<int, QuestionFix>
     */
    private function fixesOf(array $questions): array
    {
        $questionIds = [];

        foreach ($questions as $question) {
            $questionIds[] = (int)$question->getId();
        }

        return $this->questionFixRepository->findByQuestionIds($questionIds);
    }

    /**
     * Returns the write one entry needs, or null when the stored fix already holds its values. A stale entry keeps its
     * unresolved answer texts in the note, and a stale override left with no key is stored as disputed.
     *
     * @param FixFileEntry $entry
     * @param bool $isDuplicate
     * @param array<string, Question> $questions
     * @param array<int, QuestionFix> $fixes
     * @param bool $overwriteNewer
     *
     * @return PlannedFix|null
     *
     * @throws UnexpectedValueException naming why the entry is skipped
     */
    private function planEntry(
        FixFileEntry $entry,
        bool $isDuplicate,
        array $questions,
        array $fixes,
        bool $overwriteNewer,
    ): ?PlannedFix {
        $question = $questions[$entry->stableKey] ?? null;

        if ($isDuplicate) {
            throw new UnexpectedValueException(self::ERROR_DUPLICATE);
        }

        if (null === $question) {
            throw new UnexpectedValueException(self::ERROR_UNKNOWN_QUESTION);
        }

        $isCurrentEntry = ($entry->basedOnHash === $question->getContentHash());
        $correctKeys = $this->correctKeys($entry, $question, $isCurrentEntry);
        $isOverrideWithoutKeys = ((FixStatus::Overridden === $entry->status) && ([] === $correctKeys));

        if ($isCurrentEntry && $isOverrideWithoutKeys) {
            throw new UnexpectedValueException(self::ERROR_NO_KEYS);
        }

        if ($isCurrentEntry && $this->hasUnknownKey($correctKeys, $question)) {
            throw new UnexpectedValueException(self::ERROR_UNKNOWN_KEY);
        }

        $unresolvedTexts = $this->unresolvedTexts($entry, $question);
        $unresolvedLine = $this->unresolvedLine($unresolvedTexts);
        $addedLine = $this->fittedLine($entry->note, $unresolvedLine);
        $note = $this->noteWith($entry->note, $addedLine);
        $status = $entry->status;
        $remarks = $this->unresolvedRemarks($unresolvedTexts, isKept: ($addedLine === $unresolvedLine));

        if ($isOverrideWithoutKeys) {
            $status = FixStatus::Disputed;
            $remarks[] = self::REMARK_DISPUTED;
        }

        $questionId = (int)$question->getId();
        $existing = $fixes[$questionId] ?? null;
        $result = new PlannedFix($question, $existing, $entry, $correctKeys, $status, $note, $remarks);
        $isUnchanged = ((null !== $existing) && $this->holdsEntry($existing, $result));

        if ($isUnchanged) {
            $result = null;
        }

        $isStoredNewer = ((null !== $result) && (null !== $existing) && ($existing->getUpdatedAt() > $entry->updatedAt));

        if ($isStoredNewer && (false === $overwriteNewer)) {
            $storedAt = $existing->getUpdatedAt()->format(self::TIME_FORMAT);
            $message = sprintf(self::ERROR_STORED_NEWER, $storedAt, Kernel::TIME_ZONE);
            throw new StoredFixNewerException($message);
        }

        return $result;
    }

    /**
     * Resolves the entry's answer texts to the question's keys and adds the keys the file kept as keys. A stale entry
     * leaves out a text that matches no answer or several (unresolvedTexts names them).
     *
     * @param FixFileEntry $entry
     * @param Question $question
     * @param bool $isCurrentEntry
     *
     * @return list<string>
     *
     * @throws UnexpectedValueException when a text of a current entry matches no answer, or more than one
     */
    private function correctKeys(FixFileEntry $entry, Question $question, bool $isCurrentEntry): array
    {
        $result = [];

        foreach ($entry->correctAnswers as $text) {
            $matchingKeys = $this->matchingKeys($text, $question);
            $matchCount = count($matchingKeys);
            $isResolved = (1 === $matchCount);

            if ((false === $isResolved) && $isCurrentEntry) {
                throw new UnexpectedValueException("{$matchCount} answers have the text \"{$text}\"");
            }

            if (true === $isResolved) {
                $result[] = $matchingKeys[0];
            }
        }

        foreach ($entry->correctKeys as $key) {
            $result[] = $key;
        }

        return array_values(array_unique($result));
    }

    /**
     * Returns the keys of the question's answers that have the text.
     *
     * @param string $text
     * @param Question $question
     *
     * @return list<string>
     */
    private function matchingKeys(string $text, Question $question): array
    {
        $answers = $question->getAnswers();
        $matches = array_filter($answers, static fn (array $answer): bool => $text === $answer['text']);

        return array_column($matches, 'key');
    }

    /**
     * Returns the entry's answer texts that match no answer of the question, or more than one, each once.
     *
     * @param FixFileEntry $entry
     * @param Question $question
     *
     * @return list<string>
     */
    private function unresolvedTexts(FixFileEntry $entry, Question $question): array
    {
        $result = [];

        foreach ($entry->correctAnswers as $text) {
            $matchingKeys = $this->matchingKeys($text, $question);

            if (1 !== count($matchingKeys)) {
                $result[] = $text;
            }
        }

        return array_values(array_unique($result));
    }

    /**
     * Returns the line that names the unresolved answer texts (each JSON-encoded), or an empty string for none.
     *
     * @param list<string> $unresolvedTexts
     *
     * @return string
     */
    private function unresolvedLine(array $unresolvedTexts): string
    {
        $result = '';

        if ([] !== $unresolvedTexts) {
            $encodedTexts = array_map($this->encodedText(...), $unresolvedTexts);
            $textList = implode(self::UNRESOLVED_SEPARATOR, $encodedTexts);
            $prefix = self::UNRESOLVED_PREFIX;
            $result = "{$prefix}{$textList}";
        }

        return $result;
    }

    /**
     * Returns the added line when the owner's note, a line break and the line fit the note's length limit; else ''.
     *
     * @param string|null $note
     * @param string $line
     *
     * @return string
     */
    private function fittedLine(?string $note, string $line): string
    {
        $result = $line;
        $usedLength = 0;
        $lineBreak = self::NOTE_LINE_BREAK;

        if (null !== $note) {
            $usedLength = mb_strlen("{$note}{$lineBreak}");
        }

        $roomLength = FixFormParser::NOTE_MAX_LENGTH - $usedLength;
        $lineLength = mb_strlen($line);

        if ($roomLength < $lineLength) {
            $result = '';
        }

        return $result;
    }

    /**
     * Returns the owner's note with the added line under it; an empty line adds nothing.
     *
     * @param string|null $note
     * @param string $line
     *
     * @return string|null
     */
    private function noteWith(?string $note, string $line): ?string
    {
        $lineBreak = self::NOTE_LINE_BREAK;
        $result = match (true) {
            ('' === $line) => $note,
            (null === $note) => $line,
            default => "{$note}{$lineBreak}{$line}",
        };

        return $result;
    }

    /**
     * Returns one report remark per unresolved answer text, saying whether the note keeps it.
     *
     * @param list<string> $unresolvedTexts
     * @param bool $isKept
     *
     * @return list<string>
     */
    private function unresolvedRemarks(array $unresolvedTexts, bool $isKept): array
    {
        $result = [];
        $format = match ($isKept) {
            true => self::REMARK_UNRESOLVED_KEPT,
            false => self::REMARK_UNRESOLVED_DROPPED,
        };

        foreach ($unresolvedTexts as $text) {
            $encodedText = $this->encodedText($text);
            $result[] = sprintf($format, $encodedText);
        }

        return $result;
    }

    /**
     * JSON-encodes an answer text the same way for the note and the report.
     *
     * @param string $text
     *
     * @return string
     */
    private function encodedText(string $text): string
    {
        $result = json_encode($text, self::TEXT_JSON_FLAGS);

        return $result;
    }

    /**
     * Tells whether any of the keys is not an answer of the question.
     *
     * @param list<string> $correctKeys
     * @param Question $question
     *
     * @return bool
     */
    private function hasUnknownKey(array $correctKeys, Question $question): bool
    {
        $answers = $question->getAnswers();
        $knownKeys = array_column($answers, 'key');
        $unknownKeys = array_diff($correctKeys, $knownKeys);

        return ([] !== $unknownKeys);
    }

    /**
     * Tells whether the stored fix already holds the planned values; the time it was saved does not count.
     *
     * @param QuestionFix $fix
     * @param PlannedFix $plannedFix
     *
     * @return bool
     */
    private function holdsEntry(QuestionFix $fix, PlannedFix $plannedFix): bool
    {
        $entry = $plannedFix->entry;
        $storedKeys = $fix->getCorrectKeys();
        $correctKeys = $plannedFix->correctKeys;
        sort($storedKeys, SORT_STRING);
        sort($correctKeys, SORT_STRING);
        $result = ($fix->getStatus() === $plannedFix->status) && ($storedKeys === $correctKeys);
        $result = $result && ($fix->getNote() === $plannedFix->note) && ($fix->getDocUrl() === $entry->docUrl);

        return $result && ($fix->getBasedOnHash() === $entry->basedOnHash);
    }

    /**
     * Writes the planned fixes with their exported content hash and time, and regrades each question; the
     * transaction flushes.
     *
     * @param list<PlannedFix> $planned
     *
     * @return void
     */
    private function write(array $planned): void
    {
        foreach ($planned as $plannedFix) {
            $entry = $plannedFix->entry;
            $question = $plannedFix->question;
            $fix = $plannedFix->existing;

            if (null === $fix) {
                $fix = new QuestionFix($question, $plannedFix->status, $plannedFix->correctKeys, $plannedFix->note, $entry->docUrl, $entry->updatedAt);
                $this->entityManager->persist($fix);
            }

            $fix->restore(
                $plannedFix->status,
                $plannedFix->correctKeys,
                $plannedFix->note,
                $entry->docUrl,
                $entry->basedOnHash,
                $entry->updatedAt,
            );
            $this->regrader->regrade($question, $fix);
        }
    }
}
