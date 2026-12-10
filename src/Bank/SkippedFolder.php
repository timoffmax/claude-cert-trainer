<?php

declare(strict_types=1);

namespace App\Bank;

/**
 * Names a private pack folder that the import could not read, with the reason; its stored rows stay as they are.
 */
final readonly class SkippedFolder
{
    /**
     * Takes the folder name, the id prefix of its questions and the reason.
     *
     * @param string $name
     * @param string $idPrefix
     * @param string $reason
     */
    public function __construct(
        public string $name,
        public string $idPrefix,
        public string $reason,
    ) {
    }
}
