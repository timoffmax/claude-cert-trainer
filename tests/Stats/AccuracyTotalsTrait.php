<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Stats\Accuracy;

/**
 * Reads an accuracy as its two counts, for one assertion.
 */
trait AccuracyTotalsTrait
{
    /**
     * @return array{int, int} the total and the correct count
     */
    private function totals(Accuracy $accuracy): array
    {
        return [$accuracy->total, $accuracy->correct];
    }
}
