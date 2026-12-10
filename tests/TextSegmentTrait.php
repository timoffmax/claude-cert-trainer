<?php

declare(strict_types=1);

namespace App\Tests;

use App\Quiz\TextBlock;
use App\Quiz\TextSegment;

/**
 * Turns text segments and blocks into plain arrays that a test compares.
 */
trait TextSegmentTrait
{
    /**
     * @param list<TextSegment> $segments
     *
     * @return list<array{string, bool}>
     */
    private function plainSegments(array $segments): array
    {
        return array_map(static fn (TextSegment $segment): array => [$segment->text, $segment->isCode], $segments);
    }

    /**
     * @param list<TextBlock> $blocks
     *
     * @return list<array{string, bool}>
     */
    private function plainBlocks(array $blocks): array
    {
        return array_map(static fn (TextBlock $block): array => [$block->text, $block->isCode], $blocks);
    }
}
