<?php

declare(strict_types=1);

namespace App\Fix;

/**
 * Counts what a fixes import did (or would do in a dry run), names each skipped entry with its reason and lists the
 * remarks on stored entries.
 */
final readonly class FixImportReport
{
    /**
     * Takes the counts and the skip reasons.
     *
     * @param int $createdCount
     * @param int $updatedCount
     * @param int $unchangedCount
     * @param list<string> $skipped
     * @param int $keptNewerCount skipped entries whose stored fix was saved later
     * @param bool $isDryRun
     * @param list<string> $remarks what a stored entry lost or changed (an unresolved answer text, a disputed override)
     */
    public function __construct(
        public int $createdCount,
        public int $updatedCount,
        public int $unchangedCount,
        public array $skipped,
        public int $keptNewerCount,
        public bool $isDryRun,
        public array $remarks,
    ) {
    }
}
