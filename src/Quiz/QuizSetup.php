<?php

declare(strict_types=1);

namespace App\Quiz;

use App\Enum\AttemptMode;
use App\Enum\ExamTopic;

/**
 * Holds a checked quiz setup: mode, length, the doubt rule and the picked exam domains.
 */
final readonly class QuizSetup
{
    /** The shortest drill or review its form accepts; the setup wizard offers only LENGTH_PRESETS. */
    public const int MIN_LENGTH = 1;

    /** The longest drill or review its form accepts. */
    public const int MAX_LENGTH = 200;

    public const int DEFAULT_LENGTH = 10;

    /** The default for exam runs: the length of the real exam. */
    public const int DEFAULT_LONG_LENGTH = ExamRules::TIMED_EXAM_LENGTH;

    /** The lengths the setup wizard offers, smallest first; both defaults are among them. */
    public const array LENGTH_PRESETS = [5, self::DEFAULT_LENGTH, 20, 40, self::DEFAULT_LONG_LENGTH];

    /** The modes whose untargeted pick follows the exam's domain weights; a drill or a review asks chosen questions. */
    private const array WEIGHTED_MODES = [AttemptMode::Training, AttemptMode::Exam, AttemptMode::TimedExam];

    /**
     * Takes the checked values.
     *
     * @param AttemptMode $mode
     * @param int $length
     * @param bool $skipsDoubted the pool leaves out the questions the answer check doubts
     * @param list<ExamTopic> $topics the only domains the pool takes; every domain when empty
     */
    public function __construct(
        public AttemptMode $mode,
        public int $length,
        public bool $skipsDoubted,
        public array $topics = [],
    ) {
    }

    /**
     * Returns the length a setup gets when the user picks none: the real exam's for an exam run, else the short one.
     *
     * @param AttemptMode $mode
     *
     * @return int
     */
    public static function defaultLength(AttemptMode $mode): int
    {
        return match ($mode->isExamRun()) {
            true => self::DEFAULT_LONG_LENGTH,
            false => self::DEFAULT_LENGTH,
        };
    }

    /**
     * Returns the preset a posted length names, or null when it names none.
     *
     * @param string $value
     *
     * @return int|null
     */
    public static function presetOf(string $value): ?int
    {
        $result = null;
        $presetValues = array_map('strval', self::LENGTH_PRESETS);

        if (in_array($value, $presetValues, strict: true)) {
            $result = (int)$value;
        }

        return $result;
    }

    /**
     * Returns the fixed setup of the timed exam: the real exam's length over every domain, doubted questions left out.
     *
     * @return self
     */
    public static function timedExam(): self
    {
        $skipsDoubted = AttemptMode::TimedExam->skipsDoubtedByDefault();

        return new self(AttemptMode::TimedExam, ExamRules::TIMED_EXAM_LENGTH, skipsDoubted: $skipsDoubted);
    }

    /**
     * Returns the setup of a drill: training-style feedback over questions the caller chose (the weak questions, or the
     * mistakes of one attempt), doubted or not.
     *
     * @param int $length
     *
     * @return self
     */
    public static function drill(int $length): self
    {
        return new self(AttemptMode::Drill, $length, skipsDoubted: false);
    }

    /**
     * Returns the setup of a spaced review: training-style feedback over the due questions, doubted or not.
     *
     * @param int $length
     *
     * @return self
     */
    public static function review(int $length): self
    {
        return new self(AttemptMode::Review, $length, skipsDoubted: false);
    }

    /**
     * Returns the setup of a one-click domain practice: a short training run over one domain.
     *
     * @param ExamTopic $topic
     *
     * @return self
     */
    public static function topicPractice(ExamTopic $topic): self
    {
        $skipsDoubted = AttemptMode::Training->skipsDoubtedByDefault();

        return new self(AttemptMode::Training, self::DEFAULT_LENGTH, skipsDoubted: $skipsDoubted, topics: [$topic]);
    }

    /**
     * Tells whether the setup picks domains; the pick then takes only them, without the exam weights.
     *
     * @return bool
     */
    public function hasTopics(): bool
    {
        return ([] !== $this->topics);
    }

    /**
     * Tells whether the pick follows the exam's domain weights: a training or exam run without picked domains.
     *
     * @return bool
     */
    public function isWeighted(): bool
    {
        $isWeightedMode = in_array($this->mode, self::WEIGHTED_MODES, strict: true);

        return $isWeightedMode && (false === $this->hasTopics());
    }
}
