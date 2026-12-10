<?php

declare(strict_types=1);

namespace App\Roadmap;

use App\Enum\RoadmapAccess;

/**
 * Holds one linked step of a roadmap stage, such as a course or the exam guide.
 */
final readonly class RoadmapItem
{
    /**
     * Takes the checked values of the roadmap file; the minutes are null when the source states no duration.
     *
     * @param string $key
     * @param string $title
     * @param string $url
     * @param RoadmapAccess $access
     * @param int|null $minutes
     * @param string|null $summary
     */
    public function __construct(
        public string $key,
        public string $title,
        public string $url,
        public RoadmapAccess $access,
        public ?int $minutes,
        public ?string $summary,
    ) {
    }
}
