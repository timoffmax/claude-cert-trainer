<?php

declare(strict_types=1);

namespace App\Quiz;

use App\Entity\Attempt;
use App\Enum\AttemptMode;
use App\Enum\Certification;
use App\Enum\ExamTopic;

/**
 * Lists the choices of the setup page and its starting values.
 */
final readonly class QuizSetupOptions
{
    /** The modes of the setup form's radios; the timed exam has its own button, the drill and the review start elsewhere. */
    public const array MODES = [AttemptMode::Training, AttemptMode::Exam];

    /** The wizard's first step (the mode). */
    public const int FIRST_STEP = 1;

    /** The wizard's step of the exam domains. */
    public const int TOPICS_STEP = 2;

    /** The wizard's last step: the length and the summary. */
    public const int SUMMARY_STEP = 3;

    /**
     * The wizard step of each error field (QuizSetupParser::FIELD_*, and the certification of a stale page), as
     * numbered in templates/quiz/new.html.twig.
     */
    public const array FIELD_STEPS = [
        Certification::FIELD => self::FIRST_STEP,
        QuizSetupParser::FIELD_MODE => self::FIRST_STEP,
        QuizSetupParser::FIELD_TOPICS => self::TOPICS_STEP,
        QuizSetupParser::FIELD_LENGTH => self::SUMMARY_STEP,
        QuizSetupParser::FIELD_SETUP => self::SUMMARY_STEP,
    ];

    /** No picked length: the setup takes its default length (of its mode; on the stats page the drill's). */
    public const string DEFAULT_LENGTH_VALUE = '';

    /**
     * Returns the form values of a fresh setup page: training over every domain, the length left to its default.
     *
     * @return array{mode: string, length: string, skip_doubted: string, topics: list<string>}
     */
    public function defaults(): array
    {
        $skipsDoubted = AttemptMode::Training->skipsDoubtedByDefault();

        return [
            QuizSetupParser::FIELD_MODE => AttemptMode::Training->value,
            QuizSetupParser::FIELD_LENGTH => self::DEFAULT_LENGTH_VALUE,
            QuizSetupParser::FIELD_SKIP_DOUBTED => $this->skipDoubtedValue($skipsDoubted),
            QuizSetupParser::FIELD_TOPICS => [],
        ];
    }

    /**
     * Returns the form values of the attempt's setup, or null when it is no setup of this page.
     * The length starts at the setup's default: the stored count may be a pool's cut.
     *
     * @param Attempt $attempt
     *
     * @return array{mode: string, length: string, skip_doubted: string, topics: list<string>}|null
     */
    public function valuesOf(Attempt $attempt): ?array
    {
        $result = null;
        $values = $this->defaults();
        $mode = $attempt->getMode();
        $skipsDoubted = $attempt->skipsDoubtedAsSetup();
        $topics = $attempt->getTopics();
        $isOffered = in_array($mode, self::MODES, strict: true);

        if ($isOffered) {
            $values[QuizSetupParser::FIELD_MODE] = $mode->value;
            $values[QuizSetupParser::FIELD_SKIP_DOUBTED] = $this->skipDoubtedValue($skipsDoubted);
            $values[QuizSetupParser::FIELD_TOPICS] = $this->topicValues($topics);
            $result = $values;
        }

        return $result;
    }

    /**
     * Returns the form values with the topic as the only ticked one (the "?topic=" link of the setup page).
     *
     * @param array{mode: string, length: string, skip_doubted: string, topics: list<string>} $values
     * @param ExamTopic $topic
     *
     * @return array{mode: string, length: string, skip_doubted: string, topics: list<string>}
     */
    public function withTopic(array $values, ExamTopic $topic): array
    {
        $result = $values;
        $result[QuizSetupParser::FIELD_TOPICS] = [$topic->value];

        return $result;
    }

    /**
     * Returns the setup of a one-click domain practice: a short training run over the one domain.
     *
     * @param ExamTopic $topic
     *
     * @return QuizSetup
     */
    public function topicPractice(ExamTopic $topic): QuizSetup
    {
        return QuizSetup::topicPractice($topic);
    }

    /**
     * Returns the posted values to show again: a refused length stays with its error, a preset other than the posted
     * setup's default stays picked, and any other length goes back to that default. The doubt rule shows as on or off.
     *
     * @param array{mode: string, length: string, skip_doubted: string, topics: list<string>} $values
     * @param array<string, list<string>> $errors
     * @param Certification $certification
     *
     * @return array{mode: string, length: string, skip_doubted: string, topics: list<string>}
     */
    public function postedValues(array $values, array $errors, Certification $certification): array
    {
        $result = $values;
        $mode = $this->offeredModeOf($values);
        $skipsDoubted = QuizSetupParser::skipsDoubted($values[QuizSetupParser::FIELD_SKIP_DOUBTED], $mode);
        $result[QuizSetupParser::FIELD_SKIP_DOUBTED] = $this->skipDoubtedValue($skipsDoubted);
        $hasLengthError = isset($errors[QuizSetupParser::FIELD_LENGTH]);
        $preset = QuizSetup::presetOf($values[QuizSetupParser::FIELD_LENGTH], $certification);
        $defaultLength = $this->defaultLengthOf($values, $certification);
        $isPicked = ((null !== $preset) && ($defaultLength !== $preset));

        if ((false === $hasLengthError) && (false === $isPicked)) {
            $result[QuizSetupParser::FIELD_LENGTH] = self::DEFAULT_LENGTH_VALUE;
        }

        return $result;
    }

    /**
     * Returns the wizard step the setup page opens at: the first step with an error, else the summary for a setup that
     * is ready to start (the user's last one, or one with a topic from a link), else the first step.
     *
     * @param array<string, list<string>> $errors
     * @param bool $opensSummary
     *
     * @return int
     */
    public function firstStep(array $errors, bool $opensSummary): int
    {
        $result = self::FIRST_STEP;
        $steps = [];
        $fields = array_keys($errors);

        foreach ($fields as $field) {
            $steps[] = self::FIELD_STEPS[$field] ?? self::FIRST_STEP;
        }

        if ([] !== $steps) {
            $result = min($steps);
        }

        if (([] === $steps) && $opensSummary) {
            $result = self::SUMMARY_STEP;
        }

        return $result;
    }

    /**
     * Returns the preset the length buttons start with: the posted one, the setup's default for none, else null.
     *
     * @param array{mode: string, length: string, skip_doubted: string, topics: list<string>} $values
     * @param Certification $certification
     *
     * @return int|null
     */
    public function selectedLength(array $values, Certification $certification): ?int
    {
        $value = $values[QuizSetupParser::FIELD_LENGTH];
        $result = QuizSetup::presetOf($value, $certification);

        if (self::DEFAULT_LENGTH_VALUE === $value) {
            $result = $this->defaultLengthOf($values, $certification);
        }

        return $result;
    }

    /**
     * Returns the values of the modes that skip the doubted questions by default (AttemptMode::skipsDoubtedByDefault).
     *
     * @return list<string>
     */
    public function skipDoubtedModes(): array
    {
        $result = [];

        foreach (self::MODES as $mode) {
            if ($mode->skipsDoubtedByDefault()) {
                $result[] = $mode->value;
            }
        }

        return $result;
    }

    /**
     * Returns the values of the modes whose own default length is the certification's exam length
     * (QuizSetup::defaultLength).
     *
     * @param Certification $certification
     *
     * @return list<string>
     */
    public function longDefaultModes(Certification $certification): array
    {
        $result = [];
        $longLength = $certification->examLength();

        foreach (self::MODES as $mode) {
            $length = QuizSetup::defaultLength($mode, $certification);

            if ($longLength === $length) {
                $result[] = $mode->value;
            }
        }

        return $result;
    }

    /**
     * Returns the form value of the "skip doubted questions" box.
     *
     * @param bool $skipsDoubted
     *
     * @return string
     */
    private function skipDoubtedValue(bool $skipsDoubted): string
    {
        return match ($skipsDoubted) {
            true => QuizSetupParser::SKIP_DOUBTED_ON,
            false => QuizSetupParser::SKIP_DOUBTED_OFF,
        };
    }

    /**
     * Returns the form values of the topics.
     *
     * @param list<ExamTopic> $topics
     *
     * @return list<string>
     */
    private function topicValues(array $topics): array
    {
        return array_map(static fn (ExamTopic $topic): string => $topic->value, $topics);
    }

    /**
     * Returns the mode of the form values; a mode the page does not offer counts as training.
     *
     * @param array{mode: string, length: string, skip_doubted: string, topics: list<string>} $values
     *
     * @return AttemptMode
     */
    private function offeredModeOf(array $values): AttemptMode
    {
        $result = AttemptMode::Training;
        $postedMode = AttemptMode::tryFrom($values[QuizSetupParser::FIELD_MODE]);

        if ((null !== $postedMode) && in_array($postedMode, self::MODES, strict: true)) {
            $result = $postedMode;
        }

        return $result;
    }

    /**
     * Returns the default length of the form values for the certification; an unknown mode counts as training.
     *
     * @param array{mode: string, length: string, skip_doubted: string, topics: list<string>} $values
     * @param Certification $certification
     *
     * @return int
     */
    private function defaultLengthOf(array $values, Certification $certification): int
    {
        $mode = $this->offeredModeOf($values);

        return QuizSetup::defaultLength($mode, $certification);
    }
}
