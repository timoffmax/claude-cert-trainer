<?php

declare(strict_types=1);

namespace App\Check;

/**
 * Holds the answer checks of one pack: the usable entries by stable key, the refused ones and the files' hash.
 */
final readonly class CheckSet
{
    private const string HASH_ALGORITHM = 'sha256';

    private const string HASH_SEPARATOR = ' ';

    /**
     * Takes the checks of one or more files.
     *
     * @param array<string, CheckEntry> $entries
     * @param list<RefusedCheck> $refused
     * @param string $fingerprint the hash of the check files (a mark for a missing file)
     */
    public function __construct(
        public array $entries,
        public array $refused,
        public string $fingerprint,
    ) {
    }

    /**
     * Returns the checks of both sets, as the private pack joins its folders; the hash covers both.
     *
     * @param CheckSet $other
     *
     * @return CheckSet
     */
    public function merge(self $other): self
    {
        $entries = $this->entries + $other->entries;
        $refused = [...$this->refused, ...$other->refused];
        $separator = self::HASH_SEPARATOR;
        $fingerprint = hash(self::HASH_ALGORITHM, "{$this->fingerprint}{$separator}{$other->fingerprint}");

        return new self($entries, $refused, $fingerprint);
    }
}
