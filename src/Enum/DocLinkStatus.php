<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Says what the link check found for a doc link: the page and anchor exist (ok or after a docs redirect), only the
 * page exists, the page is gone, or it was not checked.
 */
enum DocLinkStatus: string
{
    case Ok = 'ok';
    case Redirected = 'redirected';
    case AnchorMissing = 'anchor-missing';
    case PageMissing = 'page-missing';
    case Unknown = 'unknown';

    /**
     * Tells whether the entry's URL replaces the bank's link (a checked page, with or without its anchor).
     *
     * @return bool
     */
    public function replacesLink(): bool
    {
        return match ($this) {
            self::Ok, self::Redirected, self::AnchorMissing => true,
            self::PageMissing, self::Unknown => false,
        };
    }
}
