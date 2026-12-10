<?php

declare(strict_types=1);

namespace App\Bank\Reader;

use App\Bank\ReaderResult;
use App\Bank\SourceQuestion;
use App\Bank\SourceTopicMap;
use App\Support\RawData;
use Symfony\Component\Yaml\Yaml;
use UnexpectedValueException;

/**
 * Reads the categories YAML format (one file per exam topic, a "categories" list of named question lists, each
 * question with an id, "{value, correct}" answers, an explanation and a doc link); the file name gives the topic.
 */
final readonly class CategoriesYamlReader
{
    private const array FILE_PATTERNS = ['*.yml', '*.yaml'];

    private const string KEY_CATEGORIES = 'categories';

    private const string KEY_NAME = 'name';

    private const string KEY_QUESTIONS = 'questions';

    private const string KEY_ID = 'id';

    private const string KEY_QUESTION = 'question';

    private const string KEY_ANSWERS = 'answers';

    private const string KEY_TYPE = 'type';

    private const string KEY_EXPLANATION = 'explanation';

    private const string KEY_DOCUMENTATION = 'documentation';

    private const string KEY_OUT_OF_SCOPE = 'out_of_scope';

    /** A true/false question keeps its "True", "False" order. */
    private const string TYPE_TRUE_FALSE = 'true-false';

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
     * Returns the input files of the folder in read order.
     *
     * @param string $directory
     *
     * @return list<string>
     */
    public function files(string $directory): array
    {
        return $this->support->files($directory, self::FILE_PATTERNS);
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
     * Returns the questions of one file, category by category.
     *
     * @param string $path
     * @param string $idPrefix
     *
     * @return ReaderResult
     */
    private function fileQuestions(string $path, string $idPrefix): ReaderResult
    {
        $result = new ReaderResult([], outOfScopeCount: 0, invalidCount: 0);
        $document = Yaml::parseFile($path);
        $fields = RawData::fields($document);
        $categories = $fields[self::KEY_CATEGORIES] ?? null;
        $isList = (is_array($categories) && array_is_list($categories));

        if (false === $isList) {
            throw new UnexpectedValueException("{$path} needs a \"categories\" list.");
        }

        $topicName = pathinfo($path, PATHINFO_FILENAME);
        $assignment = $this->topicMap->fileTopic($topicName);
        $context = new CategoriesYamlContext($idPrefix, $assignment);

        foreach ($categories as $index => $category) {
            $categoryResult = $this->categoryQuestions($context, $category, "{$path}, category {$index}");
            $result = $result->merge($categoryResult);
        }

        return $result;
    }

    /**
     * Returns the questions of one named category.
     *
     * @param CategoriesYamlContext $context
     * @param mixed $category
     * @param string $place
     *
     * @return ReaderResult
     */
    private function categoryQuestions(CategoriesYamlContext $context, mixed $category, string $place): ReaderResult
    {
        $questions = [];
        $outOfScopeCount = 0;
        $invalidCount = 0;
        $fields = RawData::fields($category);
        $name = $fields[self::KEY_NAME] ?? null;
        $entries = $fields[self::KEY_QUESTIONS] ?? null;
        $isUsable = (is_string($name) && is_array($entries) && array_is_list($entries));

        if (false === $isUsable) {
            throw new UnexpectedValueException("{$place} needs a name and a question list.");
        }

        foreach ($entries as $index => $entry) {
            $entryFields = RawData::fields($entry);
            $isOutOfScope = (true === ($entryFields[self::KEY_OUT_OF_SCOPE] ?? false));
            $question = $this->question($context, $name, $entryFields, "{$place}, question {$index}");
            $outOfScopeCount += (int)$isOutOfScope;
            $isInvalid = ((false === $isOutOfScope) && (null === $question));
            $invalidCount += (int)$isInvalid;

            if ((false === $isOutOfScope) && (null !== $question)) {
                $questions[] = $question;
            }
        }

        return new ReaderResult($questions, $outOfScopeCount, $invalidCount);
    }

    /**
     * Turns one entry into a source question, or null when it has no correct answer.
     *
     * @param CategoriesYamlContext $context
     * @param string $category
     * @param array<mixed> $fields
     * @param string $place
     *
     * @return SourceQuestion|null
     */
    private function question(CategoriesYamlContext $context, string $category, array $fields, string $place): ?SourceQuestion
    {
        $result = null;
        $id = $fields[self::KEY_ID] ?? null;
        $text = $fields[self::KEY_QUESTION] ?? null;

        if ((false === is_string($id)) || (false === is_string($text))) {
            throw new UnexpectedValueException("{$place} needs a string id and question.");
        }

        $answers = $this->support->answers($fields[self::KEY_ANSWERS] ?? null, $place);
        $explanation = $this->support->optionalText($fields[self::KEY_EXPLANATION] ?? null, $place);
        $documentation = $this->support->optionalText($fields[self::KEY_DOCUMENTATION] ?? null, $place);
        $isTrueFalse = (self::TYPE_TRUE_FALSE === ($fields[self::KEY_TYPE] ?? null));

        if ($this->support->isUsable($answers)) {
            $result = new SourceQuestion(
                $category,
                $text,
                $answers,
                shuffleAnswers: (false === $isTrueFalse),
                docPath: $documentation,
                help: null,
                sourceId: "{$context->idPrefix}{$id}",
                assignment: $context->assignment,
                explanation: $explanation,
            );
        }

        return $result;
    }
}
