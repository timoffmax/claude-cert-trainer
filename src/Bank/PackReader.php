<?php

declare(strict_types=1);

namespace App\Bank;

use App\Bank\Reader\CategoriesYamlReader;
use App\Bank\Reader\ChoicesJsonReader;
use App\Check\CheckFileReader;
use App\Check\CheckSet;
use App\DocLink\DocLinkMap;
use App\DocLink\DocLinkMapFile;
use App\Entity\Question;
use App\Enum\Bank;
use App\Enum\BankFormat;
use App\Enum\Pack;
use JsonException;
use RuntimeException;
use UnexpectedValueException;

/**
 * Reads one pack folder: its questions, its SOURCE version, its doc link map, its answer checks and its input hash; a
 * public pack fails loudly, while an unreadable private sub-folder is skipped and named.
 */
final readonly class PackReader
{
    private const string SOURCE_FILE = 'SOURCE';

    private const string VERSION_PATTERN = '/^version\s+(\S+)\s*$/m';

    private const string FORMAT_PATTERN = '/^format\s+(\S+)\s*$/m';

    private const string VERSION_LINE = 'version';

    private const string FORMAT_LINE = 'format';

    /** Separates the folder name from the id in a private question's id, and the parts of a stable key. */
    public const string ID_SEPARATOR = ':';

    /** A private pack file (SOURCE or data) above this size skips its folder before it is read (far below the memory limit). */
    public const int MAX_PRIVATE_FILE_BYTES = 2 * 1024 * 1024;

    /** Characters that glob() reads as a pattern or an escape: a folder name with one could not list its own files. */
    private const string GLOB_CHARACTERS = '*?[]{}\\';

    private const string VERSION_SEPARATOR = ', ';

    /** scandir() also lists ".", ".." and hidden entries; like glob("*"), the listing leaves them out. */
    private const string HIDDEN_PREFIX = '.';

    private const string SKIPPED_MARK = 'skipped';

    private const string HASH_ALGORITHM = 'sha256';

    /** Stands in the input hash for a file that cannot be read, so that a skipped folder never stops the import. */
    private const string UNREADABLE_MARK = 'unreadable';

    private const string LINE_FEED = "\n";

    /** The answer checks of a skipped private folder: none (its files are hashed one by one). */
    private const string NO_CHECKS_MARK = 'none';

    /** The version of a private folder that holds no pack folder. */
    private const string NO_PACK_VERSION = 'none';

    /**
     * Takes the bank readers, the mapper whose rules feed the input hash, the row builder and normaliser that check a
     * private folder, and the readers of the doc link map and the answer checks.
     *
     * @param CategoriesYamlReader $categoriesReader
     * @param ChoicesJsonReader $choicesReader
     * @param DocLinkMapper $docLinkMapper
     * @param QuestionBuilder $questionBuilder
     * @param TextNormalizer $normalizer
     * @param DocLinkMapFile $docLinkMapFile
     * @param CheckFileReader $checkFileReader
     */
    public function __construct(
        private CategoriesYamlReader $categoriesReader,
        private ChoicesJsonReader $choicesReader,
        private DocLinkMapper $docLinkMapper,
        private QuestionBuilder $questionBuilder,
        private TextNormalizer $normalizer,
        private DocLinkMapFile $docLinkMapFile,
        private CheckFileReader $checkFileReader,
    ) {
    }

    /**
     * Reads the pack from its folder with the given doc link map, else the map files; null for the private pack when
     * the private folder is missing or cannot be listed.
     *
     * @param Pack $pack
     * @param BankFolders $folders
     * @param DocLinkMap|null $docLinks
     *
     * @return PackContents|null
     */
    public function read(Pack $pack, BankFolders $folders, ?DocLinkMap $docLinks = null): ?PackContents
    {
        $docLinks ??= $this->docLinks($pack, $folders);

        return match ($pack) {
            Pack::Private => $this->readPrivate($folders->privateDirectory, $docLinks),
            default => $this->readPublic($pack, $folders, $docLinks),
        };
    }

    /**
     * Returns the doc link map of the pack: banks/doc-links.json, plus banks-private/doc-links.json for Private.
     *
     * @param Pack $pack
     * @param BankFolders $folders
     *
     * @return DocLinkMap
     */
    public function docLinks(Pack $pack, BankFolders $folders): DocLinkMap
    {
        $publicFile = $this->docLinkMapFile->path($folders->publicDirectory);
        $result = $this->docLinkMapFile->load($publicFile);

        if (Pack::Private === $pack) {
            $privateFile = $this->docLinkMapFile->path($folders->privateDirectory);
            $privateLinks = $this->docLinkMapFile->load($privateFile);
            $result = $result->with($privateLinks);
        }

        return $result;
    }

    /**
     * Reads every sub-folder of the private folder into one pack, ids prefixed with the sub-folder name; a folder with
     * no sub-folder is an empty pack (its stored questions retire), and an unreadable sub-folder is skipped and named.
     *
     * @param string $directory
     * @param DocLinkMap $docLinks
     *
     * @return PackContents|null
     */
    private function readPrivate(string $directory, DocLinkMap $docLinks): ?PackContents
    {
        $result = null;
        $isListable = $this->isListable($directory);
        $read = new ReaderResult([], outOfScopeCount: 0, invalidCount: 0);
        $checks = new CheckSet([], [], self::NO_CHECKS_MARK);
        $versions = [];
        $files = [];
        $skippedFolders = [];
        $isFolder = is_dir(...);
        $folders = $this->entries($directory, $isFolder);

        foreach ($folders as $folder) {
            $folderRead = $this->readFolder($folder);
            $read = $read->merge($folderRead->read);
            $checks = $checks->merge($folderRead->checks);
            $versions[] = $folderRead->version;
            array_push($files, ...$folderRead->files);

            if (null !== $folderRead->skipped) {
                $skippedFolders[] = $folderRead->skipped;
            }
        }

        if ($isListable) {
            $reader = $this->privateReaderFingerprint();
            $filesHash = $this->filesHash($reader, $directory, $files, $docLinks, $checks);
            $joinedVersions = implode(self::VERSION_SEPARATOR, $versions);
            $version = ([] === $versions) ? self::NO_PACK_VERSION : $joinedVersions;
            $result = new PackContents(
                Pack::Private,
                $version,
                $filesHash,
                $read->questions,
                $read->outOfScopeCount,
                $read->invalidCount,
                duplicateCount: 0,
                docLinks: $docLinks,
                checks: $checks,
                skippedFolders: $skippedFolders,
            );
        }

        return $result;
    }

    /**
     * Tells whether the folder is there and can be listed.
     *
     * @param string $directory
     *
     * @return bool
     */
    private function isListable(string $directory): bool
    {
        return (is_dir($directory) && is_readable($directory));
    }

    /**
     * Returns the entries of a folder that pass the check (a folder or a file test), in name order, without a glob
     * pattern (a folder name may hold pattern characters); none when missing or not readable.
     *
     * @param string $directory
     * @param callable(string): bool $isWanted
     *
     * @return list<string>
     */
    private function entries(string $directory, callable $isWanted): array
    {
        $result = [];
        $isListable = $this->isListable($directory);
        $names = $isListable ? scandir($directory) : false;
        $entryNames = (false === $names) ? [] : $names;
        sort($entryNames, SORT_STRING);

        foreach ($entryNames as $name) {
            $entry = "{$directory}/{$name}";
            $isVisible = (false === str_starts_with($name, self::HIDDEN_PREFIX));

            if ($isVisible && $isWanted($entry)) {
                $result[] = $entry;
            }
        }

        return $result;
    }

    /**
     * Reads one private pack folder in the format its SOURCE file names, with its answer checks, and runs the import's
     * checks on it; any error skips the folder.
     *
     * @param string $folder
     *
     * @return FolderRead
     */
    private function readFolder(string $folder): FolderRead
    {
        $name = basename($folder);
        $idSeparator = self::ID_SEPARATOR;
        $idPrefix = "{$name}{$idSeparator}";
        $sourceFile = self::SOURCE_FILE;

        try {
            $this->checkFolderName($name);
            $this->checkFolderReadable($folder);
            $this->checkSourceFile("{$folder}/{$sourceFile}");
            $format = $this->format($folder);
            $formatFiles = $this->formatFiles($format, $folder);
            $this->checkHasDataFiles($formatFiles, $format, $name);
            $this->checkDataFiles($formatFiles);
            $read = $this->formatQuestions($format, $folder, $idPrefix);
            $this->checkIds($read, $idPrefix);
            $this->checkImportable($read);
            $checks = $this->folderChecks($folder, $idPrefix);
            $version = $this->sourceValue($folder, self::VERSION_PATTERN, self::VERSION_LINE);
            $files = ["{$folder}/{$sourceFile}", ...$formatFiles];
            $result = new FolderRead($read, $checks, "{$name} {$version}", $files, skipped: null);
        } catch (RuntimeException|JsonException $exception) {
            $reason = $exception->getMessage();
            $skipped = new SkippedFolder($name, $idPrefix, $reason);
            $empty = new ReaderResult([], outOfScopeCount: 0, invalidCount: 0);
            $isFile = is_file(...);
            $folderFiles = $this->entries($folder, $isFile);
            $skippedMark = self::SKIPPED_MARK;
            $noChecks = new CheckSet([], [], self::NO_CHECKS_MARK);
            $result = new FolderRead($empty, $noChecks, "{$name} {$skippedMark}", $folderFiles, $skipped);
        }

        return $result;
    }

    /**
     * Reads the answer checks of a private pack folder; their keys start with the folder's key prefix.
     *
     * @param string $folder
     * @param string $idPrefix
     *
     * @return CheckSet
     */
    private function folderChecks(string $folder, string $idPrefix): CheckSet
    {
        $file = $this->checkFileReader->privateFile($folder);
        $keyPrefix = $this->questionBuilder->keyPrefix(Bank::Private, $idPrefix);

        return $this->checkFileReader->read($file, $keyPrefix);
    }

    /**
     * Fails when the folder name holds the key separator, so that no two folders can give the same stable key.
     *
     * @param string $name
     *
     * @return void
     */
    private function checkFolderName(string $name): void
    {
        $separator = self::ID_SEPARATOR;

        if (str_contains($name, $separator)) {
            throw new UnexpectedValueException("The folder name \"{$name}\" holds \"{$separator}\", which separates the parts of a question key.");
        }

        $patternCharacters = self::GLOB_CHARACTERS;
        $foundCharacters = strpbrk($name, $patternCharacters);

        if (false !== $foundCharacters) {
            throw new UnexpectedValueException("The folder name \"{$name}\" holds a file pattern or escape character (one of \"{$patternCharacters}\").");
        }
    }

    /**
     * Fails when the folder cannot be listed or entered, so that the reason names the folder, not its SOURCE file.
     *
     * @param string $folder
     *
     * @return void
     */
    private function checkFolderReadable(string $folder): void
    {
        $isReadable = (is_readable($folder) && is_executable($folder));

        if (false === $isReadable) {
            throw new UnexpectedValueException("Cannot read {$folder}.");
        }
    }

    /**
     * Fails when a SOURCE file is there but cannot be read or is too large; a missing one fails at its format line.
     *
     * @param string $file
     *
     * @return void
     */
    private function checkSourceFile(string $file): void
    {
        if (true === file_exists($file)) {
            $this->checkDataFile($file);
        }
    }

    /**
     * Returns the format that the "format" line of a private pack's SOURCE file names.
     *
     * @param string $folder
     *
     * @return BankFormat
     */
    private function format(string $folder): BankFormat
    {
        $value = $this->sourceValue($folder, self::FORMAT_PATTERN, self::FORMAT_LINE);
        $result = BankFormat::tryFrom($value);

        if (null === $result) {
            throw new UnexpectedValueException("{$folder}/SOURCE names the unknown format \"{$value}\".");
        }

        return $result;
    }

    /**
     * Returns the value of one line of the folder's SOURCE file, or fails when the line is missing.
     *
     * @param string $directory
     * @param string $pattern
     * @param string $line
     *
     * @return string
     */
    private function sourceValue(string $directory, string $pattern, string $line): string
    {
        $sourceFile = self::SOURCE_FILE;
        $path = "{$directory}/{$sourceFile}";
        $isFile = is_file($path);
        $isReadable = is_readable($path);

        if ($isFile && (false === $isReadable)) {
            throw new UnexpectedValueException("Cannot read {$path}.");
        }

        $source = $isFile ? file_get_contents($path) : false;
        $matches = [];
        $hasValue = ((false !== $source) && (1 === preg_match($pattern, $source, $matches)));

        if (false === $hasValue) {
            throw new UnexpectedValueException("{$path} needs a \"{$line}\" line.");
        }

        return $matches[1];
    }

    /**
     * Returns the input files of a private pack folder in its format.
     *
     * @param BankFormat $format
     * @param string $folder
     *
     * @return list<string>
     */
    private function formatFiles(BankFormat $format, string $folder): array
    {
        return match ($format) {
            BankFormat::CategoriesYaml => $this->categoriesReader->files($folder),
            BankFormat::ChoicesJson => $this->choicesReader->files($folder),
        };
    }

    /**
     * Fails when the folder holds no data file of its format, so that a wrong format line never retires its questions.
     *
     * @param list<string> $files
     * @param BankFormat $format
     * @param string $name
     *
     * @return void
     */
    private function checkHasDataFiles(array $files, BankFormat $format, string $name): void
    {
        if ([] === $files) {
            throw new UnexpectedValueException("The folder \"{$name}\" holds no data file of the format \"{$format->value}\".");
        }
    }

    /**
     * Fails when a data file cannot be read or is larger than a private pack file may be; checked before reading.
     *
     * @param list<string> $files
     *
     * @return void
     */
    private function checkDataFiles(array $files): void
    {
        foreach ($files as $file) {
            $this->checkDataFile($file);
        }
    }

    /**
     * Fails when a private pack file (SOURCE or data) cannot be read or is larger than MAX_PRIVATE_FILE_BYTES.
     *
     * @param string $file
     *
     * @return void
     */
    private function checkDataFile(string $file): void
    {
        $limit = self::MAX_PRIVATE_FILE_BYTES;
        $size = is_readable($file) ? filesize($file) : false;

        if (false === $size) {
            throw new UnexpectedValueException("Cannot read {$file}.");
        }

        if ($limit < $size) {
            throw new UnexpectedValueException("{$file} holds {$size} bytes, more than the {$limit} that a private pack file may hold.");
        }
    }

    /**
     * Returns the questions of a private pack folder in its format.
     *
     * @param BankFormat $format
     * @param string $folder
     * @param string $idPrefix
     *
     * @return ReaderResult
     */
    private function formatQuestions(BankFormat $format, string $folder, string $idPrefix): ReaderResult
    {
        return match ($format) {
            BankFormat::CategoriesYaml => $this->categoriesReader->read($folder, $idPrefix),
            BankFormat::ChoicesJson => $this->choicesReader->read($folder, $idPrefix),
        };
    }

    /**
     * Fails when an id holds a key separator or the repeat mark, or is there twice (either could give two questions the
     * same stable key), or gives a key longer than a stable key may be (a fix or an answer check could not find it).
     *
     * @param ReaderResult $read
     * @param string $idPrefix
     *
     * @return void
     */
    private function checkIds(ReaderResult $read, string $idPrefix): void
    {
        $seen = [];
        $prefixLength = strlen($idPrefix);
        $separator = self::ID_SEPARATOR;
        $repeatMark = QuestionBuilder::REPEAT_MARK;
        $keyPrefix = $this->questionBuilder->keyPrefix(Bank::Private, $idPrefix);
        $keyLimit = Question::STABLE_KEY_LENGTH;

        foreach ($read->questions as $question) {
            $id = substr($question->sourceId, $prefixLength);
            $hasMark = (str_contains($id, $separator) || str_contains($id, $repeatMark));
            $key = "{$keyPrefix}{$id}";
            $keyLength = strlen($key);

            if ($hasMark) {
                throw new UnexpectedValueException("The id \"{$id}\" holds \"{$separator}\" or \"{$repeatMark}\", which a private pack id may not hold.");
            }

            if ($keyLimit < $keyLength) {
                throw new UnexpectedValueException("The id \"{$id}\" gives the key \"{$key}\" of {$keyLength} characters, more than the {$keyLimit} that a stable key may hold.");
            }

            if (isset($seen[$id])) {
                throw new UnexpectedValueException("The id \"{$id}\" is there twice.");
            }

            $seen[$id] = true;
        }
    }

    /**
     * Runs what the import later does with the questions (normalising every text, building the rows), so that a
     * failure skips the folder here instead of stopping the import.
     *
     * @param ReaderResult $read
     *
     * @return void
     */
    private function checkImportable(ReaderResult $read): void
    {
        foreach ($read->questions as $question) {
            $this->checkTexts($question);
        }

        $bank = Pack::Private->bank();
        $noLinks = new DocLinkMap();
        $this->questionBuilder->buildQuestions($bank, $read->questions, $noLinks);
    }

    /**
     * Normalises the question's text, answers, explanation and help, which fails on a text that is not valid UTF-8.
     *
     * @param SourceQuestion $question
     *
     * @return void
     */
    private function checkTexts(SourceQuestion $question): void
    {
        $texts = [$question->text, $question->explanation, $question->help];

        foreach ($question->answers as $answer) {
            $texts[] = $answer->label;
            $texts[] = $answer->text;
        }

        foreach ($texts as $text) {
            if (null !== $text) {
                $this->normalizer->normalize($text);
            }
        }
    }

    /**
     * Returns the rule hash of the readers that private packs may use.
     *
     * @return string
     */
    private function privateReaderFingerprint(): string
    {
        $categories = $this->categoriesReader->fingerprint();
        $choices = $this->choicesReader->fingerprint();

        return hash(self::HASH_ALGORITHM, "{$categories} {$choices}");
    }

    /**
     * Hashes the file paths (relative to the pack folder) and contents (or the unreadable mark) together with the import rules (key format,
     * reader, topic map, doc links) and the answer checks.
     *
     * @param string $reader
     * @param string $directory
     * @param list<string> $files
     * @param DocLinkMap $docLinks
     * @param CheckSet $checks
     *
     * @return string
     */
    private function filesHash(string $reader, string $directory, array $files, DocLinkMap $docLinks, CheckSet $checks): string
    {
        $docs = $this->docLinkMapper->fingerprint($docLinks);
        $format = QuestionBuilder::FORMAT_VERSION;
        $lineFeed = self::LINE_FEED;
        $lines = ["format {$format}", "reader {$reader}", "docs {$docs}", "checks {$checks->fingerprint}"];
        $prefixLength = strlen($directory) + 1;

        foreach ($files as $file) {
            $fileHash = $this->fileHash($file);
            $name = substr($file, $prefixLength);
            $lines[] = "{$name} {$fileHash}";
        }

        $listing = implode($lineFeed, $lines);

        return hash(self::HASH_ALGORITHM, $listing);
    }

    /**
     * Returns the hash of a file's contents, or a mark for a file that cannot be read (such a file skips its folder).
     *
     * @param string $file
     *
     * @return string
     */
    private function fileHash(string $file): string
    {
        $result = self::UNREADABLE_MARK;

        if (is_readable($file)) {
            $fileHash = hash_file(self::HASH_ALGORITHM, $file);

            if (false === $fileHash) {
                throw new UnexpectedValueException("Cannot read {$file}.");
            }

            $result = $fileHash;
        }

        return $result;
    }

    /**
     * Reads a pack of the banks folder with its answer checks.
     *
     * @param Pack $pack
     * @param BankFolders $folders
     * @param DocLinkMap $docLinks
     *
     * @return PackContents
     */
    private function readPublic(Pack $pack, BankFolders $folders, DocLinkMap $docLinks): PackContents
    {
        $directory = $pack->directory($folders);
        $files = $this->categoriesReader->files($directory);
        $folderRead = $this->categoriesReader->read($directory);
        $read = $this->withoutForeignTopics($folderRead, $pack);
        $version = $this->sourceValue($directory, self::VERSION_PATTERN, self::VERSION_LINE);
        $reader = $this->readerFingerprint($pack);
        $checksFile = $this->checkFileReader->publicFile($folders, $pack);
        $bank = $pack->bank();
        $keyPrefix = $this->questionBuilder->keyPrefix($bank, '');
        $checks = $this->checkFileReader->read($checksFile, $keyPrefix);
        $filesHash = $this->filesHash($reader, $directory, $files, $docLinks, $checks);

        return new PackContents(
            $pack,
            $version,
            $filesHash,
            $read->questions,
            $read->outOfScopeCount,
            $read->invalidCount,
            duplicateCount: 0,
            docLinks: $docLinks,
            checks: $checks,
        );
    }

    /**
     * Returns the read without the questions of a domain of another certification than the pack's; each one counts
     * as invalid.
     *
     * @param ReaderResult $read
     * @param Pack $pack
     *
     * @return ReaderResult
     */
    private function withoutForeignTopics(ReaderResult $read, Pack $pack): ReaderResult
    {
        $kept = [];
        $certification = $pack->certification();

        foreach ($read->questions as $question) {
            $questionCertification = $question->assignment->topic->certification();

            if ($certification === $questionCertification) {
                $kept[] = $question;
            }
        }

        $foreignCount = count($read->questions) - count($kept);
        $invalidCount = $read->invalidCount + $foreignCount;

        return new ReaderResult($kept, $read->outOfScopeCount, $invalidCount);
    }

    /**
     * Returns the rule hash of a pack's reader.
     *
     * @param Pack $pack
     *
     * @return string
     */
    private function readerFingerprint(Pack $pack): string
    {
        return match ($pack) {
            Pack::Private => $this->privateReaderFingerprint(),
            default => $this->categoriesReader->fingerprint(),
        };
    }
}
