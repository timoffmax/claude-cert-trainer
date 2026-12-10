<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Names the one action the dashboard recommends, in the order the chooser tries them.
 */
enum NextStepKind: string
{
    case Welcome = 'welcome';
    case Review = 'review';
    case Drill = 'drill';
    case TimedExam = 'timed-exam';
    case Training = 'training';
}
