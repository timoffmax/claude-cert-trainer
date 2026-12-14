<?php

declare(strict_types=1);

namespace App\Study;

/**
 * Holds one documentation link of a category and how many of its questions cite it.
 */
final readonly class DocLinkCount
{
    /**
     * Takes the link and its count.
     *
     * @param string $url
     * @param int $questionCount
     */
    public function __construct(
        public string $url,
        public int $questionCount,
    ) {
    }
}
