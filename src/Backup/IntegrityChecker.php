<?php

declare(strict_types=1);

namespace App\Backup;

/**
 * Checks a database copy before it gets its final name.
 */
interface IntegrityChecker
{
    /**
     * Returns the problems the check reports; an empty list means the file is healthy.
     *
     * @param string $file
     *
     * @return list<string>
     */
    public function problems(string $file): array;
}
