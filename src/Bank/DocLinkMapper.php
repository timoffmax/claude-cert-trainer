<?php

declare(strict_types=1);

namespace App\Bank;

use App\DocLink\DocLinkMap;
use App\DocLink\DocLinkMapFile;

/**
 * Turns a bank doc link into a public doc URL: the checked URL of the doc link map when it has one, else the bank's
 * http(s) link as given.
 */
final readonly class DocLinkMapper
{
    /** A plain http(s) link: host, path and an optional fragment, nothing that could leave the attribute. */
    private const string ABSOLUTE_URL_PATTERN = '#^https?://[A-Za-z0-9.-]+(/[A-Za-z0-9._~/%-]*)?(\\#[A-Za-z0-9._~%-]*)?$#D';

    /**
     * Returns the URL for the doc path: the map's checked URL, else the bank's link; null when there is none.
     *
     * @param string|null $docPath
     * @param DocLinkMap $docLinks
     *
     * @return string|null
     */
    public function map(?string $docPath, DocLinkMap $docLinks): ?string
    {
        $result = $this->bankUrl($docPath);
        $replacement = (null === $result) ? null : $docLinks->replacementUrl((string)$docPath);
        $isCheckedUrl = (null !== $replacement) && (1 === preg_match(DocLinkMapFile::CHECKED_URL_PATTERN, $replacement));

        if (true === $isCheckedUrl) {
            $result = $replacement;
        }

        return $result;
    }

    /**
     * Returns the bank's own URL for the doc path: a plain http(s) link without a query, else null.
     *
     * @param string|null $docPath
     *
     * @return string|null
     */
    public function bankUrl(?string $docPath): ?string
    {
        $path = (string)$docPath;
        $isAbsolute = (1 === preg_match(self::ABSOLUTE_URL_PATTERN, $path));

        return $isAbsolute ? $path : null;
    }

    /**
     * Returns a hash of the rules and the map, so that a rule or map change makes "--if-changed" import again.
     *
     * @param DocLinkMap $docLinks
     *
     * @return string
     */
    public function fingerprint(DocLinkMap $docLinks): string
    {
        $mapHash = $docLinks->fingerprint();
        $parts = [self::ABSOLUTE_URL_PATTERN, DocLinkMapFile::CHECKED_URL_PATTERN, $mapHash];
        $json = json_encode($parts, JSON_THROW_ON_ERROR);

        return sha1($json);
    }
}
