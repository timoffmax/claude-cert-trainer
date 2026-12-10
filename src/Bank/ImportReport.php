<?php

declare(strict_types=1);

namespace App\Bank;

use App\Check\RefusedCheck;
use App\Enum\Pack;

/**
 * Holds the outcome of one pack import: its counts, the entries and private folders it left out, its answer checks,
 * and whether it was skipped or only a dry run.
 */
final readonly class ImportReport
{
    /**
     * Takes the counts of one pack import.
     *
     * @param Pack $pack
     * @param string $version
     * @param string $filesHash
     * @param int $questionCount
     * @param int $insertedCount
     * @param int $updatedCount
     * @param int $retiredCount
     * @param int $revivedCount
     * @param int $unchangedCount
     * @param bool $isSkipped
     * @param bool $isDryRun
     * @param int $duplicateCount
     * @param int $outOfScopeCount
     * @param int $invalidCount
     * @param list<SkippedFolder> $skippedFolders
     * @param int $checkCount answer checks attached to an imported question
     * @param int $staleCheckCount attached checks made for an earlier version of their question
     * @param int $unmatchedCheckCount answer checks whose key no imported question has
     * @param int $unknownKeyCheckCount current answer checks left out: they suggest an answer key the question lacks
     * @param list<RefusedCheck> $refusedChecks
     */
    public function __construct(
        public Pack $pack,
        public string $version,
        public string $filesHash,
        public int $questionCount,
        public int $insertedCount,
        public int $updatedCount,
        public int $retiredCount,
        public int $revivedCount,
        public int $unchangedCount,
        public bool $isSkipped,
        public bool $isDryRun,
        public int $duplicateCount = 0,
        public int $outOfScopeCount = 0,
        public int $invalidCount = 0,
        public array $skippedFolders = [],
        public int $checkCount = 0,
        public int $staleCheckCount = 0,
        public int $unmatchedCheckCount = 0,
        public int $unknownKeyCheckCount = 0,
        public array $refusedChecks = [],
    ) {
    }

    /**
     * Returns how many rows the import writes (or would write in a dry run).
     *
     * @return int
     */
    public function changeCount(): int
    {
        return $this->insertedCount + $this->updatedCount + $this->retiredCount + $this->revivedCount;
    }
}
