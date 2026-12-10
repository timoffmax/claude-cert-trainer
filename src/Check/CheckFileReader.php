<?php

declare(strict_types=1);

namespace App\Check;

use App\Bank\BankFolders;
use App\Bank\PackReader;
use App\Enum\Bank;
use App\Enum\Pack;
use JsonException;
use UnexpectedValueException;

/**
 * Reads the answer check files: banks/checks/<pack>.json for a public pack, banks-private/<folder>/checks.json for a
 * private one. A missing file holds no checks; a refused entry is left out and named.
 */
final readonly class CheckFileReader
{
    public const string PUBLIC_FOLDER = 'checks';

    public const string FILE_SUFFIX = '.json';

    public const string PRIVATE_FILE_NAME = 'checks.json';

    /** A check file above this size fails before it is read. */
    public const int MAX_FILE_BYTES = 8 * 1024 * 1024;

    private const string HASH_ALGORITHM = 'sha256';

    /** Stands in the hash for a missing check file. */
    private const string MISSING_MARK = 'none';

    /** scandir() lists ".", ".." and hidden entries too; the pack reader leaves them out. */
    private const string HIDDEN_PREFIX = '.';

    /**
     * Takes the entry parser.
     *
     * @param CheckEntryParser $entryParser
     */
    public function __construct(
        private CheckEntryParser $entryParser,
    ) {
    }

    /**
     * Returns the check file of a public pack.
     *
     * @param BankFolders $folders
     * @param Pack $pack
     *
     * @return string
     */
    public function publicFile(BankFolders $folders, Pack $pack): string
    {
        $checksFolder = self::PUBLIC_FOLDER;
        $suffix = self::FILE_SUFFIX;

        return "{$folders->publicDirectory}/{$checksFolder}/{$pack->value}{$suffix}";
    }

    /**
     * Returns the check file of a private pack folder.
     *
     * @param string $folder
     *
     * @return string
     */
    public function privateFile(string $folder): string
    {
        $fileName = self::PRIVATE_FILE_NAME;

        return "{$folder}/{$fileName}";
    }

    /**
     * Returns the check file of each private pack folder, with the start of that folder's stable keys.
     *
     * @param string $privateDirectory
     *
     * @return array<string, string> file => key prefix ("private:<folder>:")
     */
    public function privateFiles(string $privateDirectory): array
    {
        $result = [];
        $names = is_dir($privateDirectory) ? scandir($privateDirectory) : false;
        $nameList = (false === $names) ? [] : $names;
        $bank = Bank::Private->value;
        $separator = PackReader::ID_SEPARATOR;

        foreach ($nameList as $name) {
            $folder = "{$privateDirectory}/{$name}";
            $isPackFolder = (false === str_starts_with($name, self::HIDDEN_PREFIX)) && is_dir($folder);

            if (true === $isPackFolder) {
                $file = $this->privateFile($folder);
                $result[$file] = "{$bank}{$separator}{$name}{$separator}";
            }
        }

        return $result;
    }

    /**
     * Reads the usable entries of a check file and names each refused one; fails when the file is not a JSON object.
     *
     * @param string $file
     * @param string $keyPrefix the start of every stable key of the file's pack
     *
     * @return CheckSet
     */
    public function read(string $file, string $keyPrefix): CheckSet
    {
        $entries = [];
        $refused = [];
        $json = $this->contents($file);
        $rawEntries = $this->decoded($json, $file);

        foreach ($rawEntries as $stableKey => $raw) {
            $key = (string)$stableKey;

            try {
                $entries[$key] = $this->entryParser->parse($key, $raw, $keyPrefix);
            } catch (UnexpectedValueException $exception) {
                $reason = $exception->getMessage();
                $refused[] = new RefusedCheck($key, $reason);
            }
        }

        $fingerprint = (null === $json) ? self::MISSING_MARK : hash(self::HASH_ALGORITHM, $json);

        return new CheckSet($entries, $refused, $fingerprint);
    }

    /**
     * Returns the text of the file, or null when it is missing; fails when it cannot be read or is too large.
     *
     * @param string $file
     *
     * @return string|null
     */
    private function contents(string $file): ?string
    {
        $result = null;

        if (true === file_exists($file)) {
            $limit = self::MAX_FILE_BYTES;
            $size = is_readable($file) ? filesize($file) : false;

            if (false === $size) {
                throw new UnexpectedValueException("Cannot read {$file}.");
            }

            if ($limit < $size) {
                throw new UnexpectedValueException("{$file} holds {$size} bytes, more than the {$limit} that a check file may hold.");
            }

            $json = file_get_contents($file);

            if (false === $json) {
                throw new UnexpectedValueException("Cannot read {$file}.");
            }

            $result = $json;
        }

        return $result;
    }

    /**
     * Decodes the check file into its raw entries by stable key; none for a missing file.
     *
     * @param string|null $json
     * @param string $file
     *
     * @return array<mixed>
     */
    private function decoded(?string $json, string $file): array
    {
        $result = [];

        if (null !== $json) {
            try {
                $result = json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new UnexpectedValueException("{$file} is no valid JSON: {$exception->getMessage()}", previous: $exception);
            }
        }

        $isObject = is_array($result) && ((false === array_is_list($result)) || ([] === $result));

        if (false === $isObject) {
            throw new UnexpectedValueException("{$file} must hold one JSON object of checks by stable key.");
        }

        return $result;
    }
}
