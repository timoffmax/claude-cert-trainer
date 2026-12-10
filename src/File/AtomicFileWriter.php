<?php

declare(strict_types=1);

namespace App\File;

/**
 * Writes a file through a temp file next to it and a rename, so a reader never sees half a file.
 */
final readonly class AtomicFileWriter
{
    private const string TEMP_SUFFIX = '.tmp';

    /**
     * Writes the content and returns whether the file now holds it; a failed write leaves no temp file behind.
     *
     * @param string $file
     * @param string $content
     *
     * @return bool
     */
    public function write(string $file, string $content): bool
    {
        $suffix = self::TEMP_SUFFIX;
        $tempFile = "{$file}{$suffix}";
        $writtenBytes = @file_put_contents($tempFile, $content, LOCK_EX);
        $result = (false !== $writtenBytes) && @rename($tempFile, $file);

        if ((false === $result) && is_file($tempFile)) {
            unlink($tempFile);
        }

        return $result;
    }
}
