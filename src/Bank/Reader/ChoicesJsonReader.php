<?php

declare(strict_types=1);

namespace App\Bank\Reader;

use App\Bank\ReaderResult;
use App\Bank\SourceAnswer;
use App\Bank\SourceQuestion;
use App\Bank\SourceTopicMap;
use App\Bank\TopicAssignment;
use App\Check\CheckFileReader;
use App\Support\RawData;
use JsonException;
use UnexpectedValueException;

/**
 * Reads the choices JSON format: one file per exam topic holding a list of "{id, type, stem, code, choices, correct,
 * explanation, documentationUrl}" entries, where "correct" lists the indexes of the right choices.
 */
final readonly class ChoicesJsonReader
{
    private const array FILE_PATTERNS = ['*.json'];

    private const string KEY_ID = 'id';

    private const string KEY_TYPE = 'type';

    private const string KEY_STEM = 'stem';

    private const string KEY_CODE = 'code';

    private const string KEY_CHOICES = 'choices';

    private const string KEY_CORRECT = 'correct';

    private const string KEY_EXPLANATION = 'explanation';

    private const string KEY_DOCUMENTATION = 'documentationUrl';

    /** A true/false question keeps its "True", "False" order. */
    private const string TYPE_TRUE_FALSE = 'true_false';

    private const string HASH_ALGORITHM = 'sha256';

    /**
     * Takes the shared reader rules and the topic map.
     *
     * @param ReaderSupport $support
     * @param SourceTopicMap $topicMap
     */
    public function __construct(
        private ReaderSupport $support,
        private SourceTopicMap $topicMap,
    ) {
    }

    /**
     * Returns the input files of the folder in read order; a private pack's answer check file is no topic file.
     *
     * @param string $directory
     *
     * @return list<string>
     */
    public function files(string $directory): array
    {
        $result = [];
        $paths = $this->support->files($directory, self::FILE_PATTERNS);

        foreach ($paths as $path) {
            $fileName = basename($path);

            if (CheckFileReader::PRIVATE_FILE_NAME !== $fileName) {
                $result[] = $path;
            }
        }

        return $result;
    }

    /**
     * Returns a hash of the reading rules and the topic map, so that a rule change makes "--if-changed" import again.
     *
     * @return string
     */
    public function fingerprint(): string
    {
        $topics = $this->topicMap->fingerprint();
        $rules = [self::class, self::TYPE_TRUE_FALSE, ReaderSupport::FIRST_LABEL, $topics];
        $json = json_encode($rules, JSON_THROW_ON_ERROR);

        return hash(self::HASH_ALGORITHM, $json);
    }

    /**
     * Returns the questions of every file of the folder; the id prefix keeps the ids of several folders apart.
     *
     * @param string $directory
     * @param string $idPrefix
     *
     * @return ReaderResult
     */
    public function read(string $directory, string $idPrefix = ''): ReaderResult
    {
        $result = new ReaderResult([], outOfScopeCount: 0, invalidCount: 0);
        $paths = $this->files($directory);

        foreach ($paths as $path) {
            $fileResult = $this->fileQuestions($path, $idPrefix);
            $result = $result->merge($fileResult);
        }

        return $result;
    }

    /**
     * Returns the questions of one topic file.
     *
     * @param string $path
     * @param string $idPrefix
     *
     * @return ReaderResult
     */
    private function fileQuestions(string $path, string $idPrefix): ReaderResult
    {
        $questions = [];
        $invalidCount = 0;
        $entries = $this->entries($path);
        $topicName = pathinfo($path, PATHINFO_FILENAME);
        $assignment = $this->topicMap->fileTopic($topicName);

        foreach ($entries as $index => $entry) {
            $fields = RawData::fields($entry);
            $question = $this->question($assignment, $idPrefix, $fields, "{$path}, question {$index}");
            $invalidCount += (int)(null === $question);

            if (null !== $question) {
                $questions[] = $question;
            }
        }

        return new ReaderResult($questions, outOfScopeCount: 0, invalidCount: $invalidCount);
    }

    /**
     * Returns the entry list of one JSON file.
     *
     * @param string $path
     *
     * @return list<mixed>
     */
    private function entries(string $path): array
    {
        $json = file_get_contents($path);

        if (false === $json) {
            throw new UnexpectedValueException("Cannot read {$path}.");
        }

        try {
            $result = json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $reason = $exception->getMessage();

            throw new UnexpectedValueException("{$path} is no valid JSON ({$reason}).", previous: $exception);
        }

        $isList = (is_array($result) && array_is_list($result));

        if (false === $isList) {
            throw new UnexpectedValueException("{$path} needs a question list.");
        }

        return $result;
    }

    /**
     * Turns one entry into a source question, or null when no choice is marked correct.
     *
     * @param TopicAssignment $assignment
     * @param string $idPrefix
     * @param array<mixed> $fields
     * @param string $place
     *
     * @return SourceQuestion|null
     */
    private function question(TopicAssignment $assignment, string $idPrefix, array $fields, string $place): ?SourceQuestion
    {
        $result = null;
        $id = $fields[self::KEY_ID] ?? null;
        $stem = $fields[self::KEY_STEM] ?? null;

        if ((false === is_string($id)) || (false === is_string($stem))) {
            throw new UnexpectedValueException("{$place} needs a string id and stem.");
        }

        $code = $this->support->optionalText($fields[self::KEY_CODE] ?? null, $place);
        $text = $this->support->withCode($stem, $code);
        $answers = $this->answers($fields[self::KEY_CHOICES] ?? null, $fields[self::KEY_CORRECT] ?? null, $place);
        $explanation = $this->support->optionalText($fields[self::KEY_EXPLANATION] ?? null, $place);
        $documentation = $this->support->optionalText($fields[self::KEY_DOCUMENTATION] ?? null, $place);
        $isTrueFalse = (self::TYPE_TRUE_FALSE === ($fields[self::KEY_TYPE] ?? null));
        $category = $assignment->topic->label();

        if ($this->support->isUsable($answers)) {
            $result = new SourceQuestion(
                $category,
                $text,
                $answers,
                shuffleAnswers: (false === $isTrueFalse),
                docPath: $documentation,
                help: null,
                sourceId: "{$idPrefix}{$id}",
                assignment: $assignment,
                explanation: $explanation,
            );
        }

        return $result;
    }

    /**
     * Returns the choices labelled A, B, C..., each correct when "correct" lists its index.
     *
     * @param mixed $choices
     * @param mixed $correct
     * @param string $place
     *
     * @return list<SourceAnswer>
     */
    private function answers(mixed $choices, mixed $correct, string $place): array
    {
        $result = [];
        $label = ReaderSupport::FIRST_LABEL;
        $isShape = (is_array($choices) && array_is_list($choices) && is_array($correct) && array_is_list($correct));

        if (false === $isShape) {
            throw new UnexpectedValueException("{$place} needs a choice list and a correct list.");
        }

        foreach ($choices as $index => $choice) {
            $text = $this->support->scalarText($choice, $place);
            $isCorrect = in_array($index, $correct, strict: true);
            $result[] = new SourceAnswer($label, $text, $isCorrect);
            $label = str_increment($label);
        }

        return $result;
    }
}
