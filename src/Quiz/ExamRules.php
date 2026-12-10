<?php

declare(strict_types=1);

namespace App\Quiz;

/**
 * Holds the exam rule every certification shares: the late-post grace; the other numbers are App\Enum\Certification.
 */
final readonly class ExamRules
{
    /** A post this many seconds past the deadline still counts (network delay and the timer's own Finish post). */
    public const int LATE_POST_GRACE_SECONDS = 5;
}
