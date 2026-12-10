<?php

declare(strict_types=1);

namespace App\Check;

/**
 * Holds what app:checks:validate found in one check file: its entry count, the outdated entries and the problems.
 */
final readonly class CheckFileReport
{
    /**
     * Takes the counts and the problems, each as "<stable key>: <reason>".
     *
     * @param string $file
     * @param int $entryCount
     * @param int $staleCount entries made for an earlier version of their question (a warning, no problem)
     * @param list<string> $problems
     */
    public function __construct(
        public string $file,
        public int $entryCount,
        public int $staleCount,
        public array $problems,
    ) {
    }
}
