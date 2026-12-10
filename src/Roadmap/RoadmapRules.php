<?php

declare(strict_types=1);

namespace App\Roadmap;

use App\Entity\RoadmapTick;

/**
 * Holds the limits of a roadmap file (roadmaps/<code>.yml): its keys, its texts, its durations and its links.
 */
final class RoadmapRules
{
    /** A stage or item key: lower-case letters, digits and hyphens. */
    public const string KEY_PATTERN = '/^[a-z0-9][a-z0-9-]*$/D';

    public const int KEY_MAX_LENGTH = RoadmapTick::ITEM_KEY_LENGTH;

    public const int TITLE_MAX_LENGTH = 120;

    public const int SUMMARY_MAX_LENGTH = 200;

    public const int MIN_MINUTES = 1;

    public const int MAX_MINUTES = 6000;

    /** A link: https, a host, a plain path; no credentials, port, query or anchor. */
    public const string URL_PATTERN = '#^https://[a-z0-9.-]+/[A-Za-z0-9._~/%-]*$#D';

    /** The only hosts a roadmap links to: Claude Academy, the Partner Academy and the host of its exam guides. */
    public const array LINK_HOSTS = ['academy.claude.com', 'anthropic-partners.skilljar.com', 'cc.sj-cdn.net'];
}
