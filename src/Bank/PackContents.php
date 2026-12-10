<?php

declare(strict_types=1);

namespace App\Bank;

use App\Check\CheckSet;
use App\DocLink\DocLinkMap;
use App\Enum\Pack;

/**
 * Holds what a pack's files say: the version from its SOURCE file, the input hash, the questions in file order, the
 * counts of the entries left out, the private folders skipped, the doc link map and the answer checks.
 */
final readonly class PackContents
{
    /**
     * Takes the read pack.
     *
     * @param Pack $pack
     * @param string $version
     * @param string $filesHash
     * @param list<SourceQuestion> $questions
     * @param int $outOfScopeCount
     * @param int $invalidCount
     * @param int $duplicateCount questions left out because an earlier pack holds the same text
     * @param DocLinkMap $docLinks the checked doc links the pack's URLs come from
     * @param CheckSet $checks the pack's answer checks
     * @param list<SkippedFolder> $skippedFolders private pack folders that could not be read
     */
    public function __construct(
        public Pack $pack,
        public string $version,
        public string $filesHash,
        public array $questions,
        public int $outOfScopeCount,
        public int $invalidCount,
        public int $duplicateCount,
        public DocLinkMap $docLinks,
        public CheckSet $checks,
        public array $skippedFolders = [],
    ) {
    }
}
