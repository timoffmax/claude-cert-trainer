<?php

declare(strict_types=1);

namespace App\Bank;

use App\DocLink\DocLinkMap;
use App\Enum\Bank;

/**
 * Builds the question rows of a pack: stable keys, answer keys, the content hash, the exam topic and the doc URL.
 */
final readonly class QuestionBuilder
{
    /**
     * Bump it when a rule that shapes a row value changes and no fingerprint covers it (keys, hashes, text
     * normalising), so that "--if-changed" imports again.
     */
    public const string FORMAT_VERSION = '3';

    public const int ANSWER_KEY_LENGTH = 12;

    /** Marks the n-th question with the same base key: "<key>#2". */
    public const string REPEAT_MARK = '#';

    private const int FIRST_OCCURRENCE = 1;

    private const string HASH_ALGORITHM = 'sha256';

    /**
     * Takes the normaliser and the doc link mapper.
     *
     * @param TextNormalizer $normalizer
     * @param DocLinkMapper $docLinkMapper
     */
    public function __construct(
        private TextNormalizer $normalizer,
        private DocLinkMapper $docLinkMapper,
    ) {
    }

    /**
     * Returns one row per source question; the key is "<bank>:<bank id>", and a repeated key gets "#2", "#3"...
     *
     * @param PackContents $contents
     *
     * @return list<ImportedQuestion>
     */
    public function build(PackContents $contents): array
    {
        $bank = $contents->pack->bank();

        return $this->buildQuestions($bank, $contents->questions, $contents->docLinks);
    }

    /**
     * Returns the rows of the bank's source questions, keyed as build() says; the pack reader checks private folders
     * with it.
     *
     * @param Bank $bank
     * @param list<SourceQuestion> $questions
     * @param DocLinkMap $docLinks
     *
     * @return list<ImportedQuestion>
     */
    public function buildQuestions(Bank $bank, array $questions, DocLinkMap $docLinks): array
    {
        $result = [];
        $occurrences = [];

        foreach ($questions as $source) {
            $baseKey = $this->baseKey($bank, $source);
            $occurrences[$baseKey] = ($occurrences[$baseKey] ?? 0) + 1;
            $stableKey = $this->withOccurrence($baseKey, $occurrences[$baseKey]);
            $result[] = $this->imported($bank, $stableKey, $source, $docLinks);
        }

        return $result;
    }

    /**
     * Returns the start of every stable key of the bank's questions whose ids carry that prefix.
     *
     * @param Bank $bank
     * @param string $idPrefix
     *
     * @return string
     */
    public function keyPrefix(Bank $bank, string $idPrefix): string
    {
        $separator = PackReader::ID_SEPARATOR;

        return "{$bank->value}{$separator}{$idPrefix}";
    }

    /**
     * Returns the key before the repeat mark, from the bank's own id.
     *
     * @param Bank $bank
     * @param SourceQuestion $source
     *
     * @return string
     */
    private function baseKey(Bank $bank, SourceQuestion $source): string
    {
        $separator = PackReader::ID_SEPARATOR;

        return "{$bank->value}{$separator}{$source->sourceId}";
    }

    /**
     * Returns the key for the n-th occurrence of the same base key.
     *
     * @param string $baseKey
     * @param int $occurrence
     *
     * @return string
     */
    private function withOccurrence(string $baseKey, int $occurrence): string
    {
        $mark = self::REPEAT_MARK;

        return match ($occurrence) {
            self::FIRST_OCCURRENCE => $baseKey,
            default => "{$baseKey}{$mark}{$occurrence}",
        };
    }

    /**
     * Builds one row from its source question.
     *
     * @param Bank $bank
     * @param string $stableKey
     * @param SourceQuestion $source
     * @param DocLinkMap $docLinks
     *
     * @return ImportedQuestion
     */
    private function imported(Bank $bank, string $stableKey, SourceQuestion $source, DocLinkMap $docLinks): ImportedQuestion
    {
        $assignment = $source->assignment;
        $answers = $this->answers($source->answers);
        $docUrl = $this->docLinkMapper->map($source->docPath, $docLinks);
        $contentHash = $this->contentHash($source->text, $answers);

        return new ImportedQuestion(
            $stableKey,
            $bank,
            $source->category,
            $assignment->topic,
            $assignment->relevance,
            $source->text,
            $answers,
            $source->shuffleAnswers,
            $source->docPath,
            $docUrl,
            $source->help,
            $contentHash,
            $source->explanation,
        );
    }

    /**
     * Returns the answers in source order with their keys (case kept); a repeated text inside the question gets "#2"...
     *
     * @param list<SourceAnswer> $sourceAnswers
     *
     * @return list<array{key: string, label: string, text: string, correct: bool}>
     */
    private function answers(array $sourceAnswers): array
    {
        $result = [];
        $occurrences = [];

        foreach ($sourceAnswers as $answer) {
            $baseKey = $this->normalizer->hash($answer->text, self::ANSWER_KEY_LENGTH, keepsCase: true);
            $occurrences[$baseKey] = ($occurrences[$baseKey] ?? 0) + 1;
            $key = $this->withOccurrence($baseKey, $occurrences[$baseKey]);
            $result[] = ['key' => $key, 'label' => $answer->label, 'text' => $answer->text, 'correct' => $answer->correct];
        }

        return $result;
    }

    /**
     * Hashes what a fix depends on: the text and each answer's key, text and verdict, in key order, so that a
     * reorder alone keeps the hash.
     *
     * @param string $text
     * @param list<array{key: string, label: string, text: string, correct: bool}> $answers
     *
     * @return string
     */
    private function contentHash(string $text, array $answers): string
    {
        $byKey = [];

        foreach ($answers as $answer) {
            $byKey[$answer['key']] = [$answer['text'], $answer['correct']];
        }

        ksort($byKey, SORT_STRING);
        $json = json_encode([$text, $byKey], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        return hash(self::HASH_ALGORITHM, $json);
    }
}
