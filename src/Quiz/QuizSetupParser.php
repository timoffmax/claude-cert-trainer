<?php

declare(strict_types=1);

namespace App\Quiz;

use App\Enum\AttemptMode;
use App\Enum\Certification;
use App\Enum\ExamTopic;
use App\Support\CertificationField;
use App\Support\InputText;
use Symfony\Component\HttpFoundation\InputBag;

/**
 * Checks the posted setup form against the user's certification: a known mode, domains of that certification and one
 * of its length presets or none, each error keyed by its field. The "skip doubted questions" box has no error.
 */
final readonly class QuizSetupParser
{
    public const string FIELD_MODE = 'mode';

    public const string FIELD_LENGTH = 'length';

    public const string FIELD_SKIP_DOUBTED = 'skip_doubted';

    /** The ticked exam domains; none means every domain. */
    public const string FIELD_TOPICS = 'topics';

    /** The posted value of the ticked "skip doubted questions" box. */
    public const string SKIP_DOUBTED_ON = '1';

    /** The posted value of the unticked box (a hidden field); no value takes the default of the mode. */
    public const string SKIP_DOUBTED_OFF = '0';

    /** The error key of a problem with the whole setup (no matching question, for example), not one field. */
    public const string FIELD_SETUP = 'setup';

    public const string ERROR_MODE = 'Choose training or exam.';

    public const string ERROR_LENGTH = 'Choose one of the offered lengths.';

    public const string ERROR_UNKNOWN_TOPIC = 'A ticked domain does not exist.';

    /**
     * Returns the checked setup of the user's certification, or every error by field with the submitted values; a
     * form made for another certification is refused, and the timed exam ignores the rest.
     *
     * @param InputBag<string> $input
     * @param Certification $selected the user's certification; the posted one never picks it
     *
     * @return QuizSetupResult
     */
    public function parse(InputBag $input, Certification $selected): QuizSetupResult
    {
        $values = $this->values($input);
        $mode = AttemptMode::tryFrom($values[self::FIELD_MODE]);
        $isStale = CertificationField::isStale($input, $selected);

        return match (true) {
            $isStale => $this->staleSetup($values),
            (AttemptMode::TimedExam === $mode) => $this->timedExamSetup($values, $selected),
            default => $this->parseChosenSetup($values, $selected),
        };
    }

    /**
     * Tells whether the posted value skips the doubted questions; any value but on and off takes the mode's default.
     *
     * @param string $value
     * @param AttemptMode $mode
     *
     * @return bool
     */
    public static function skipsDoubted(string $value, AttemptMode $mode): bool
    {
        return match ($value) {
            self::SKIP_DOUBTED_ON => true,
            self::SKIP_DOUBTED_OFF => false,
            default => $mode->skipsDoubtedByDefault(),
        };
    }

    /**
     * Reads the submitted values as strings; a field sent as a list or missing reads as empty.
     *
     * @param InputBag<string> $input
     *
     * @return array{mode: string, length: string, skip_doubted: string, topics: list<string>}
     */
    private function values(InputBag $input): array
    {
        $mode = InputText::of($input, self::FIELD_MODE);
        $length = InputText::of($input, self::FIELD_LENGTH);
        $skipDoubted = InputText::of($input, self::FIELD_SKIP_DOUBTED);
        $topics = $input->all(self::FIELD_TOPICS);
        $topicValues = array_values(array_filter($topics, 'is_string'));

        return [
            self::FIELD_MODE => $mode,
            self::FIELD_LENGTH => trim($length),
            self::FIELD_SKIP_DOUBTED => $skipDoubted,
            self::FIELD_TOPICS => array_values(array_unique($topicValues)),
        ];
    }

    /**
     * Returns no setup and the error of a form made for another certification, keyed by the certification field.
     *
     * @param array{mode: string, length: string, skip_doubted: string, topics: list<string>} $values
     *
     * @return QuizSetupResult
     */
    private function staleSetup(array $values): QuizSetupResult
    {
        $errors = [Certification::FIELD => [CertificationField::MESSAGE_STALE]];

        return new QuizSetupResult(null, $errors, $values);
    }

    /**
     * Returns the fixed timed-exam setup of the certification with no error.
     *
     * @param array{mode: string, length: string, skip_doubted: string, topics: list<string>} $values
     * @param Certification $certification
     *
     * @return QuizSetupResult
     */
    private function timedExamSetup(array $values, Certification $certification): QuizSetupResult
    {
        $setup = QuizSetup::timedExam($certification);

        return new QuizSetupResult($setup, [], $values);
    }

    /**
     * Checks the setup the user chose on the form: training or exam with domains and a length of the certification.
     *
     * @param array{mode: string, length: string, skip_doubted: string, topics: list<string>} $values
     * @param Certification $certification
     *
     * @return QuizSetupResult
     */
    private function parseChosenSetup(array $values, Certification $certification): QuizSetupResult
    {
        $errors = [];
        $mode = $this->mode($values[self::FIELD_MODE]);
        $errors = $this->withError($errors, self::FIELD_MODE, (null === $mode), self::ERROR_MODE);
        $topics = ExamTopic::listOf($values[self::FIELD_TOPICS], $certification);
        $hasUnknownTopic = (count($topics) !== count($values[self::FIELD_TOPICS]));
        $errors = $this->withError($errors, self::FIELD_TOPICS, $hasUnknownTopic, self::ERROR_UNKNOWN_TOPIC);
        $length = $this->length($values[self::FIELD_LENGTH], $mode, $certification);
        $isLengthSent = ('' !== $values[self::FIELD_LENGTH]);
        $hasLengthError = ((null === $length) && ($isLengthSent || (null !== $mode)));
        $errors = $this->withError($errors, self::FIELD_LENGTH, $hasLengthError, self::ERROR_LENGTH);
        $setup = null;
        $isComplete = (([] === $errors) && (null !== $mode) && (null !== $length));

        if (true === $isComplete) {
            $skipsDoubted = self::skipsDoubted($values[self::FIELD_SKIP_DOUBTED], $mode);
            $setup = new QuizSetup($mode, $certification, $length, skipsDoubted: $skipsDoubted, topics: $topics);
        }

        return new QuizSetupResult($setup, $errors, $values);
    }

    /**
     * Returns the mode when the setup page offers it, else null.
     *
     * @param string $value
     *
     * @return AttemptMode|null
     */
    private function mode(string $value): ?AttemptMode
    {
        $result = null;
        $mode = AttemptMode::tryFrom($value);

        if (in_array($mode, QuizSetupOptions::MODES, strict: true)) {
            $result = $mode;
        }

        return $result;
    }

    /**
     * Adds the message to the field's errors when the condition holds.
     *
     * @param array<string, list<string>> $errors
     * @param string $field
     * @param bool $condition
     * @param string $message
     *
     * @return array<string, list<string>>
     */
    private function withError(array $errors, string $field, bool $condition, string $message): array
    {
        $result = $errors;

        if ($condition) {
            $result[$field][] = $message;
        }

        return $result;
    }

    /**
     * Returns the picked preset of the certification, the default for an empty or missing field, or null for any
     * other value.
     *
     * @param string $value
     * @param AttemptMode|null $mode
     * @param Certification $certification
     *
     * @return int|null
     */
    private function length(string $value, ?AttemptMode $mode, Certification $certification): ?int
    {
        $result = QuizSetup::presetOf($value, $certification);

        if ((QuizSetupOptions::DEFAULT_LENGTH_VALUE === $value) && (null !== $mode)) {
            $result = QuizSetup::defaultLength($mode, $certification);
        }

        return $result;
    }
}
