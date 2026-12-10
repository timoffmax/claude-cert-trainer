<?php

declare(strict_types=1);

namespace App\Tests;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Makes a fresh folder under the system temp folder and removes it with everything in it.
 */
trait TempDirectoryTrait
{
    private function createTempDirectory(string $prefix): string
    {
        $tempDirectory = sys_get_temp_dir();
        $suffix = bin2hex(random_bytes(6));
        $result = "{$tempDirectory}/claude-cert-trainer-{$prefix}-{$suffix}";
        mkdir($result);

        return $result;
    }

    private function removeTempDirectory(string $directory): void
    {
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($entries as $entry) {
            if ($entry instanceof SplFileInfo) {
                $path = $entry->getPathname();
                match ($entry->isDir()) {
                    true => rmdir($path),
                    false => unlink($path),
                };
            }
        }

        rmdir($directory);
    }
}
