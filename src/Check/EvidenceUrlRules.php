<?php

declare(strict_types=1);

namespace App\Check;

use App\DocLink\DocLinkMapFile;

/**
 * Checks an evidence URL: https on a host of the shared allow-list (DocLinkMapFile), a plain path, no query.
 */
final readonly class EvidenceUrlRules
{
    /**
     * Tells whether the URL is https on an allowed host, with a plain path and no query.
     *
     * @param string $url
     *
     * @return bool
     */
    public function isAllowed(string $url): bool
    {
        return (1 === preg_match(DocLinkMapFile::CHECKED_URL_PATTERN, $url));
    }

    /**
     * Returns what is wrong with the evidence URL, or null when it passes.
     *
     * @param string $url
     *
     * @return string|null
     */
    public function problem(string $url): ?string
    {
        $hosts = DocLinkMapFile::ALLOWED_HOSTS_TEXT;
        $isAllowed = $this->isAllowed($url);

        return $isAllowed ? null : "an evidence URL must be https on {$hosts}, with no query";
    }
}
