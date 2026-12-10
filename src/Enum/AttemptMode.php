<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Names how an attempt runs: training (feedback after each answer), exam, the timed exam, a drill (over the weak
 * questions or the mistakes of one attempt) or a spaced review of the due questions.
 */
enum AttemptMode: string
{
    case Training = 'training';
    case Exam = 'exam';
    case TimedExam = 'timed_exam';
    case Drill = 'drill';
    case Review = 'review';

    /**
     * Tells whether the run hides every verdict until it ends.
     *
     * @return bool
     */
    public function isExamRun(): bool
    {
        return match ($this) {
            self::Exam, self::TimedExam => true,
            self::Training, self::Drill, self::Review => false,
        };
    }

    /**
     * Tells whether the pick takes the questions the user did not answer yet first; a drill and a review keep the plain
     * shuffle of their own questions.
     *
     * @return bool
     */
    public function prefersUnseenQuestions(): bool
    {
        return match ($this) {
            self::Training, self::Exam, self::TimedExam => true,
            self::Drill, self::Review => false,
        };
    }

    /**
     * Tells whether the setup of the run picks exam domains; a drill and a review ask their own questions.
     *
     * @return bool
     */
    public function picksDomains(): bool
    {
        return match ($this) {
            self::Training, self::Exam, self::TimedExam => true,
            self::Drill, self::Review => false,
        };
    }

    /**
     * Tells whether a new run of this mode skips the questions the answer check doubts unless the user chooses.
     *
     * @return bool
     */
    public function skipsDoubtedByDefault(): bool
    {
        return $this->isExamRun();
    }

    /**
     * Returns the name the pages show.
     *
     * @return string
     */
    public function label(): string
    {
        return match ($this) {
            self::Training => 'Training',
            self::Exam => 'Exam',
            self::TimedExam => 'Timed exam',
            self::Drill => 'Drill',
            self::Review => 'Review',
        };
    }
}
