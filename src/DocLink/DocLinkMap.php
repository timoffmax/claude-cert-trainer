<?php

declare(strict_types=1);

namespace App\DocLink;

/**
 * Holds the checked doc links, keyed by the link or doc path as a bank or an answer check gives it.
 */
final readonly class DocLinkMap
{
    private const string HASH_ALGORITHM = 'sha256';

    /**
     * Takes the entries by source link.
     *
     * @param array<string, DocLinkEntry> $entries
     */
    public function __construct(
        public array $entries = [],
    ) {
    }

    /**
     * Returns the entry of a source link, or null when the map does not hold it.
     *
     * @param string $source
     *
     * @return DocLinkEntry|null
     */
    public function find(string $source): ?DocLinkEntry
    {
        return $this->entries[$source] ?? null;
    }

    /**
     * Returns the checked URL that replaces the source link, or null when the bank's link stays.
     *
     * @param string $source
     *
     * @return string|null
     */
    public function replacementUrl(string $source): ?string
    {
        $result = null;
        $entry = $this->find($source);

        if ((null !== $entry) && $entry->status->replacesLink()) {
            $result = $entry->url;
        }

        return $result;
    }

    /**
     * Returns this map with the other map's entries added; an entry of this map wins.
     *
     * @param DocLinkMap $other
     *
     * @return DocLinkMap
     */
    public function with(self $other): self
    {
        $entries = $this->entries + $other->entries;

        return new self($entries);
    }

    /**
     * Returns a hash of the entries in key order, so that a changed map makes "--if-changed" import again.
     *
     * @return string
     */
    public function fingerprint(): string
    {
        $rows = [];

        foreach ($this->entries as $source => $entry) {
            $rows[$source] = $entry->toArray();
        }

        ksort($rows, SORT_STRING);
        $json = json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return hash(self::HASH_ALGORITHM, $json);
    }
}
