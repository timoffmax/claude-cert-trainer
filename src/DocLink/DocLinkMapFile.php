<?php

declare(strict_types=1);

namespace App\DocLink;

use App\Enum\DocLinkStatus;
use App\File\AtomicFileWriter;
use App\Support\IsoDate;
use App\Support\RawData;
use JsonException;
use UnexpectedValueException;

/**
 * Reads and writes a doc link map file ("doc-links.json" in banks/ and banks-private/); a missing file is an empty map.
 */
final readonly class DocLinkMapFile
{
    public const string FILE_NAME = 'doc-links.json';

    /**
     * The one host allow-list of the map and of answer-check evidence: https on a Claude, Anthropic or MCP docs host,
     * a plain path and an optional anchor, no query.
     */
    public const string CHECKED_URL_PATTERN = '#^https://(?:(?:platform|code|docs|www)\.claude\.com|claude\.com|(?:www\.)?anthropic\.com|modelcontextprotocol\.io)/[A-Za-z0-9._~/%-]*(?:\#[A-Za-z0-9._~%-]+)?$#D';

    /** Names the allowed hosts in a message. */
    public const string ALLOWED_HOSTS_TEXT = 'platform.claude.com, code.claude.com, docs.claude.com, claude.com, anthropic.com or modelcontextprotocol.io';

    private const string LINE_FEED = "\n";

    private const int JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    private const array ENTRY_KEYS = [DocLinkEntry::KEY_URL, DocLinkEntry::KEY_STATUS, DocLinkEntry::KEY_CHECKED];

    /**
     * Takes the writer that replaces the file in one step.
     *
     * @param AtomicFileWriter $fileWriter
     */
    public function __construct(
        private AtomicFileWriter $fileWriter,
    ) {
    }

    /**
     * Returns the map file of a bank folder.
     *
     * @param string $directory
     *
     * @return string
     */
    public function path(string $directory): string
    {
        $fileName = self::FILE_NAME;

        return "{$directory}/{$fileName}";
    }

    /**
     * Reads the map; fails on a file that is there but cannot be read or holds a malformed entry.
     *
     * @param string $file
     *
     * @return DocLinkMap
     */
    public function load(string $file): DocLinkMap
    {
        $entries = [];
        $rows = $this->rows($file);

        foreach ($rows as $source => $row) {
            $entries[(string)$source] = $this->entry((string)$source, $row, $file);
        }

        return new DocLinkMap($entries);
    }

    /**
     * Writes the map in key order, one entry per block; fails when the file cannot be written.
     *
     * @param string $file
     * @param DocLinkMap $map
     *
     * @return void
     */
    public function save(string $file, DocLinkMap $map): void
    {
        $rows = [];

        foreach ($map->entries as $source => $entry) {
            $rows[$source] = $entry->toArray();
        }

        ksort($rows, SORT_STRING);
        $json = json_encode((object)$rows, self::JSON_FLAGS);
        $lineFeed = self::LINE_FEED;
        $isWritten = $this->fileWriter->write($file, "{$json}{$lineFeed}");

        if (false === $isWritten) {
            throw new UnexpectedValueException("Cannot write {$file}.");
        }
    }

    /**
     * Returns the decoded rows of the file; none when it is missing.
     *
     * @param string $file
     *
     * @return array<mixed>
     */
    private function rows(string $file): array
    {
        $json = $this->contents($file);

        return (null === $json) ? [] : $this->decoded($json, $file);
    }

    /**
     * Returns the text of the file, or null when it is missing; fails when it is there but cannot be read.
     *
     * @param string $file
     *
     * @return string|null
     */
    private function contents(string $file): ?string
    {
        $result = null;

        if (true === file_exists($file)) {
            $json = is_readable($file) ? file_get_contents($file) : false;

            if (false === $json) {
                throw new UnexpectedValueException("Cannot read {$file}.");
            }

            $result = $json;
        }

        return $result;
    }

    /**
     * Decodes the file text into its rows; fails when it is no JSON object.
     *
     * @param string $json
     * @param string $file
     *
     * @return array<mixed>
     */
    private function decoded(string $json, string $file): array
    {
        try {
            $decoded = json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new UnexpectedValueException("{$file} is no valid JSON: {$exception->getMessage()}", previous: $exception);
        }

        $isObject = (is_array($decoded) && ((false === array_is_list($decoded)) || ([] === $decoded)));

        if (false === $isObject) {
            throw new UnexpectedValueException("{$file} must hold one JSON object of links.");
        }

        return $decoded;
    }

    /**
     * Returns one checked entry, or fails with the source link in the message.
     *
     * @param string $source
     * @param mixed $row
     * @param string $file
     *
     * @return DocLinkEntry
     */
    private function entry(string $source, mixed $row, string $file): DocLinkEntry
    {
        $fields = RawData::fields($row);
        $keys = array_keys($fields);
        sort($keys);
        $expectedKeys = self::ENTRY_KEYS;
        sort($expectedKeys);
        $url = $fields[DocLinkEntry::KEY_URL] ?? null;
        $statusValue = $fields[DocLinkEntry::KEY_STATUS] ?? null;
        $status = is_string($statusValue) ? DocLinkStatus::tryFrom($statusValue) : null;
        $checked = $fields[DocLinkEntry::KEY_CHECKED] ?? null;
        $isUrl = ((null === $url) || (is_string($url) && (1 === preg_match(self::CHECKED_URL_PATTERN, $url))));
        $isValid = ('' !== $source) && ($expectedKeys === $keys) && $isUrl && (null !== $status);
        $isValid = $isValid && IsoDate::isValid($checked);

        $hosts = self::ALLOWED_HOSTS_TEXT;

        if ((false === $isValid) || (null === $status) || (false === is_string($checked))) {
            throw new UnexpectedValueException("{$file}: the entry of \"{$source}\" needs a url (an https link on {$hosts}, or null), a known status and a YYYY-MM-DD checked date, and nothing else.");
        }

        $checkedUrl = is_string($url) ? $url : null;

        return new DocLinkEntry($checkedUrl, $status, $checked);
    }
}
