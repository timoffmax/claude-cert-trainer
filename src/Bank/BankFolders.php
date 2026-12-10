<?php

declare(strict_types=1);

namespace App\Bank;

/**
 * Holds the two bank folders: banks/ (tracked) and banks-private/ (git-ignored, may be missing).
 */
final readonly class BankFolders
{
    /**
     * Takes both folders.
     *
     * @param string $publicDirectory
     * @param string $privateDirectory
     */
    public function __construct(
        public string $publicDirectory,
        public string $privateDirectory,
    ) {
    }
}
