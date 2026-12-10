<?php

declare(strict_types=1);

namespace App\Quiz;

use App\Enum\AttemptMode;
use App\Enum\Certification;
use App\Enum\ExamTopic;

/**
 * Holds a checked quiz setup: mode, certification, length, the doubt rule and the picked exam domains.
 */
final readonly class QuizSetup
{
    /** The shortest drill or review its form accepts; the setup wizard offers only lengthPresets(). */
    public const int MIN_LENGTH = 1;

    /** The longest drill or review its form accepts. */
    public const int MAX_LENGTH = 200;

    public const int DEFAULT_LENGTH = 10;

    /** The lengths the setup wizard offers for every certification, next to the length of its exam. */
    private const array SHORT_PRESETS = [5, self::DEFAULT_LENGTH, 20, 40];

    /** The modes whose untargeted pick follows the exam's domain weights; a drill or a review asks chosen questions. */
    private const array WEIGHTED_MODES = [AttemptMode::Training, AttemptMode::Exam, AttemptMode::TimedExam];

    /**
     * Takes the checked values.
     *
     * @param AttemptMode $mode
     * @param Certification $certification the exam whose questions the run asks
     * @param int $length
     * @param bool $skipsDoubted the pool leaves out the questions the answer check doubts
     * @param list<ExamTopic> $topics the only domains the pool takes; every domain of the certification when empty
     */
    public function __construct(
        public AttemptMode $mode,
        public Certification $certification,
        public int $length,
        public bool $skipsDoubted,
        public array $topics = [],
    ) {
    }

    /**
     * Returns the length a setup gets when the user picks none: the certification's exam length for an exam run, else
     * the short one.
     *
     * @param AttemptMode $mode
     * @param Certification $certification
     *
     * @return int
     */
    public static function defaultLength(AttemptMode $mode, Certification $certification): int
    {
        return match ($mode->isExamRun()) {
            true => $certification->examLength(),
            false => self::DEFAULT_LENGTH,
        };
    }

    /**
     * Returns the lengths the setup wizard offers for the certification, smallest first; both defaults are among them.
     *
     * @param Certification $certification
     *
     * @return list<int>
     */
    public static function lengthPresets(Certification $certification): array
    {
        $lengths = self::SHORT_PRESETS;
        $lengths[] = $certification->examLength();
        $result = array_values(array_unique($lengths));
        sort($result);

        return $result;
    }

    /**
     * Returns the preset of the certification a posted length names, or null when it names none.
     *
     * @param string $value
     * @param Certification $certification
     *
     * @return int|null
     */
    public static function presetOf(string $value, Certification $certification): ?int
    {
        $result = null;
        $presets = self::lengthPresets($certification);
        $presetValues = array_map('strval', $presets);

        if (in_array($value, $presetValues, strict: true)) {
            $result = (int)$value;
        }

        return $result;
    }

    /**
     * Returns the fixed setup of the timed exam: the certification's exam length over every domain, doubted questions
     * left out.
     *
     * @param Certification $certification
     *
     * @return self
     */
    public static function timedExam(Certification $certification): self
    {
        $skipsDoubted = AttemptMode::TimedExam->skipsDoubtedByDefault();
        $length = $certification->examLength();

        return new self(AttemptMode::TimedExam, $certification, $length, skipsDoubted: $skipsDoubted);
    }

    /**
     * Returns the setup of a drill: training-style feedback over questions the caller chose (the weak questions, or the
     * mistakes of one attempt), doubted or not.
     *
     * @param int $length
     * @param Certification $certification
     *
     * @return self
     */
    public static function drill(int $length, Certification $certification): self
    {
        return new self(AttemptMode::Drill, $certification, $length, skipsDoubted: false);
    }

    /**
     * Returns the setup of a spaced review: training-style feedback over the due questions, doubted or not.
     *
     * @param int $length
     * @param Certification $certification
     *
     * @return self
     */
    public static function review(int $length, Certification $certification): self
    {
        return new self(AttemptMode::Review, $certification, $length, skipsDoubted: false);
    }

    /**
     * Returns the setup of a one-click domain practice: a short training run over one domain of its certification.
     *
     * @param ExamTopic $topic
     *
     * @return self
     */
    public static function topicPractice(ExamTopic $topic): self
    {
        $skipsDoubted = AttemptMode::Training->skipsDoubtedByDefault();
        $certification = $topic->certification();

        return new self(AttemptMode::Training, $certification, self::DEFAULT_LENGTH, skipsDoubted: $skipsDoubted, topics: [$topic]);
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
