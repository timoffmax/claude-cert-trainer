<?php

declare(strict_types=1);

namespace App\Stats;

/**
 * Holds the spaced-review numbers: the boxes with their intervals, the default run length and the look-ahead window.
 */
final readonly class ReviewRules
{
    /** Days until the next review, per box; a right answer moves a question one box up, a wrong one to the first. */
    public const array BOX_INTERVAL_DAYS = [1 => 1, 2 => 3, 3 => 7, 4 => 16, 5 => 35];

    public const int FIRST_BOX = 1;

    public const int TOP_BOX = 5;

    public const int DEFAULT_REVIEW_LENGTH = 20;

    /** The review page counts the questions that come due within this many days. */
    public const int UPCOMING_DAYS = 7;
}
