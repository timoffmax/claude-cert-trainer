<?php

declare(strict_types=1);

namespace App\Check;

use App\Bank\BankFolders;
use App\Bank\DuplicateFilter;
use App\Bank\ImportedQuestion;
use App\Bank\PackContents;
use App\Bank\PackReader;
use App\Bank\QuestionBuilder;
use App\Enum\Bank;
use App\Enum\Pack;
use JsonException;
use RuntimeException;
use UnexpectedValueException;

/**
 * Validates every answer check file against its pack as the import reads it: the entry format, the key of a
 * question of the pack, and the suggested answer keys of that question.
 */
final readonly class CheckValidator
{
    private const string FILE_PATTERN = '*';

    private const string ANSWER_KEY = 'key';

    private const string LIST_SEPARATOR = ', ';

    private const string UNREADABLE_PACK = 'the pack of this file cannot be read';

    /**
     * Takes the pack reader, the import's duplicate filter, the row builder and the check file reader.
     *
     * @param PackReader $packReader
     * @param DuplicateFilter $duplicateFilter
     * @param QuestionBuilder $questionBuilder
     * @param CheckFileReader $checkFileReader
     */
    public function __construct(
        private PackReader $packReader,
        private DuplicateFilter $duplicateFilter,
        private QuestionBuilder $questionBuilder,
        private CheckFileReader $checkFileReader,
    ) {
    }

    /**
     * Returns one report per check file of the packs, plus one for each file of banks/checks/ that names no pack.
     *
     * @param list<Pack> $packs
     * @param BankFolders $folders
     *
     * @return list<CheckFileReport>
     */
    public function validate(array $packs, BankFolders $folders): array
    {
        $result = $this->unknownFileReports($packs, $folders);
        $earlierTexts = [];
        $earlierHashes = [];

        foreach ($packs as $pack) {
            $read = null;
            $contents = null;
            $readProblem = self::UNREADABLE_PACK;

            try {
                $read = $this->packReader->read($pack, $folders);
                $contents = (null === $read) ? null : $this->duplicateFilter->withoutEarlier($read, $earlierTexts, $earlierHashes);
            } catch (RuntimeException|JsonException $exception) {
                $readProblem = $exception->getMessage();
            }

            $files = $this->packFiles($pack, $folders);

            foreach ($files as $file => $keyPrefix) {
                $result[] = $this->fileReport($file, $keyPrefix, $read, $contents, $readProblem);
            }

            if (null !== $contents) {
                $texts = $this->duplicateFilter->texts($contents);
                $earlierTexts += $texts;
                $earlierHashes[] = $contents->filesHash;
            }
        }

        return $result;
    }

    /**
     * Returns a report for each .json file of banks/checks/ whose name is no public pack.
     *
     * @param list<Pack> $packs
     * @param BankFolders $folders
     *
     * @return list<CheckFileReport>
     */
    private function unknownFileReports(array $packs, BankFolders $folders): array
    {
        $result = [];
        $knownFiles = [];

        foreach ($packs as $pack) {
            $knownFile = $this->checkFileReader->publicFile($folders, $pack);
            $knownFiles[$knownFile] = true;
        }

        $checksFolder = CheckFileReader::PUBLIC_FOLDER;
        $pattern = self::FILE_PATTERN;
        $suffix = CheckFileReader::FILE_SUFFIX;
        $files = glob("{$folders->publicDirectory}/{$checksFolder}/{$pattern}{$suffix}");
        $fileList = (false === $files) ? [] : $files;

        foreach ($fileList as $file) {
            if (false === isset($knownFiles[$file])) {
                $result[] = new CheckFileReport($file, entryCount: 0, staleCount: 0, problems: ['the file name is no public pack']);
            }
        }

        return $result;
    }

    /**
     * Returns the pack's existing check files with the start of their keys.
     *
     * @param Pack $pack
     * @param BankFolders $folders
     *
     * @return array<string, string>
     */
    private function packFiles(Pack $pack, BankFolders $folders): array
    {
        $publicFile = $this->checkFileReader->publicFile($folders, $pack);
        $bank = $pack->bank();
        $files = match ($pack) {
            Pack::Private => $this->checkFileReader->privateFiles($folders->privateDirectory),
            default => [$publicFile => $this->questionBuilder->keyPrefix($bank, '')],
        };

        return array_filter($files, is_file(...), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Validates one check file against the pack's questions; a skipped private folder gets one problem, its reason.
     *
     * @param string $file
     * @param string $keyPrefix
     * @param PackContents|null $read the pack as read
     * @param PackContents|null $contents the pack without the questions the import leaves out as duplicates
     * @param string $readProblem the problem to name when the pack could not be read
     *
     * @return CheckFileReport
     */
    private function fileReport(
        string $file,
        string $keyPrefix,
        ?PackContents $read,
        ?PackContents $contents,
        string $readProblem,
    ): CheckFileReport {
        $result = new CheckFileReport($file, entryCount: 0, staleCount: 0, problems: [$readProblem]);
        $skipReason = (null === $contents) ? null : $this->skipReason($contents, $keyPrefix);

        if (null !== $skipReason) {
            $result = new CheckFileReport($file, entryCount: 0, staleCount: 0, problems: ["the import skips this pack folder: {$skipReason}"]);
        }

        if ((null !== $read) && (null !== $contents) && (null === $skipReason)) {
            try {
                $checks = $this->checkFileReader->read($file, $keyPrefix);
                $result = $this->setReport($file, $checks, $read, $contents);
            } catch (UnexpectedValueException $exception) {
                $problem = $exception->getMessage();
                $result = new CheckFileReport($file, entryCount: 0, staleCount: 0, problems: [$problem]);
            }
        }

        return $result;
    }

    /**
     * Returns the reason the import skips the private folder of these keys, or null when it reads that folder.
     *
     * @param PackContents $contents
     * @param string $keyPrefix
     *
     * @return string|null
     */
    private function skipReason(PackContents $contents, string $keyPrefix): ?string
    {
        $result = null;

        foreach ($contents->skippedFolders as $skipped) {
            $folderPrefix = $this->questionBuilder->keyPrefix(Bank::Private, $skipped->idPrefix);

            if ($folderPrefix === $keyPrefix) {
                $result = $skipped->reason;
            }
        }

        return $result;
    }

    /**
     * Returns the report of a read check file: its refused entries, then the problems of the usable ones.
     *
     * @param string $file
     * @param CheckSet $checks
     * @param PackContents $read
     * @param PackContents $contents
     *
     * @return CheckFileReport
     */
    private function setReport(
        string $file,
        CheckSet $checks,
        PackContents $read,
        PackContents $contents,
    ): CheckFileReport {
        $problems = [];
        $staleCount = 0;
        $questions = $this->questionsByKey($contents);
        $readQuestions = $this->questionsByKey($read);
        $duplicates = array_diff_key($readQuestions, $questions);

        foreach ($checks->refused as $refused) {
            $problems[] = "{$refused->stableKey}: {$refused->reason}";
        }

        foreach ($checks->entries as $stableKey => $entry) {
            $question = $questions[$stableKey] ?? null;
            $staleCount += (int)((null !== $question) && ($entry->contentHash !== $question->contentHash));
            $isDuplicate = isset($duplicates[$stableKey]);
            $entryProblems = $this->entryProblems($entry, $question, $isDuplicate);

            foreach ($entryProblems as $problem) {
                $problems[] = "{$stableKey}: {$problem}";
            }
        }

        $entryCount = count($checks->entries) + count($checks->refused);

        return new CheckFileReport($file, $entryCount, $staleCount, $problems);
    }

    /**
     * Returns the pack's question rows by stable key.
     *
     * @param PackContents $contents
     *
     * @return array<string, ImportedQuestion>
     */
    private function questionsByKey(PackContents $contents): array
    {
        $result = [];
        $imported = $this->questionBuilder->build($contents);

        foreach ($imported as $question) {
            $result[$question->stableKey] = $question;
        }

        return $result;
    }

    /**
     * Returns the problems of a usable entry: no such question (or one the import leaves out as a duplicate), a
     * suggested key it lacks.
     *
     * @param CheckEntry $entry
     * @param ImportedQuestion|null $question
     * @param bool $isDuplicate
     *
     * @return list<string>
     */
    private function entryProblems(CheckEntry $entry, ?ImportedQuestion $question, bool $isDuplicate): array
    {
        $result = [];
        $answerKeys = (null === $question) ? [] : array_column($question->answers, self::ANSWER_KEY);
        $unknownKeys = array_diff($entry->suggestedKeys, $answerKeys);

        if ((null === $question) && $isDuplicate) {
            $result[] = 'the import leaves this question out as a duplicate of an earlier pack or folder';
        }

        if ((null === $question) && (false === $isDuplicate)) {
            $result[] = 'no question of the pack has this key';
        }

        if ((null !== $question) && ([] !== $unknownKeys)) {
            $keyList = implode(self::LIST_SEPARATOR, $unknownKeys);
            $result[] = "the question has no answer with the suggested key {$keyList}";
        }

        return $result;
    }
}
