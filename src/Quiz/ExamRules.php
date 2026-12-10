<?php

declare(strict_types=1);

namespace App\Quiz;

/**
 * Holds the exam numbers: the timed exam's length, time and late-post grace, and the pass line.
 */
final readonly class ExamRules
{
    /**
     * The share of right answers the app compares with the pass line: an estimate, because the real exam scales its
     * scores and publishes no percent.
     */
    public const int PASS_MARK_PERCENT = 72;

    /** The pass mark of the real exam, on its scaled score. */
    public const int PASS_SCORE = 720;

    /** The top of the real exam's scaled score. */
    public const int SCORE_SCALE = 1000;

    /** The length of the real exam. */
    public const int TIMED_EXAM_LENGTH = 60;

    public const int TIMED_EXAM_MINUTES = 120;

    /** A post this many seconds past the deadline still counts (network delay and the timer's own Finish post). */
    public const int LATE_POST_GRACE_SECONDS = 5;
}
