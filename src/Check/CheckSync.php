<?php

declare(strict_types=1);

namespace App\Check;

use App\Bank\ImportedQuestion;
use App\Entity\Question;
use App\Entity\QuestionCheck;
use App\Repository\QuestionCheckRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Attaches a pack's answer checks to its imported questions at import: one question_check row per question with a
 * check, none for a question whose check is gone or whose current check suggests a key the question lacks.
 */
final readonly class CheckSync
{
    private const string ANSWER_KEY = 'key';

    /**
     * Takes the entity manager and the check repository.
     *
     * @param EntityManagerInterface $entityManager
     * @param QuestionCheckRepository $questionCheckRepository
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private QuestionCheckRepository $questionCheckRepository,
    ) {
    }

    /**
     * Counts the checks against the imported rows, without writing.
     *
     * @param CheckSet $checks
     * @param list<ImportedQuestion> $imported
     *
     * @return CheckCounts
     */
    public function counts(CheckSet $checks, array $imported): CheckCounts
    {
        $attachedCount = 0;
        $staleCount = 0;
        $unknownKeyCount = 0;

        foreach ($imported as $importedQuestion) {
            $entry = $checks->entries[$importedQuestion->stableKey] ?? null;
            $hasUnknownKeys = (null !== $entry) && $this->hasUnknownKeys($entry, $importedQuestion->contentHash, $importedQuestion->answers);
            $isAttached = (null !== $entry) && (false === $hasUnknownKeys);
            $attachedCount += (int)$isAttached;
            $staleCount += (int)($isAttached && ($entry->contentHash !== $importedQuestion->contentHash));
            $unknownKeyCount += (int)$hasUnknownKeys;
        }

        $entryCount = count($checks->entries);
        $unmatchedCount = $entryCount - $attachedCount - $unknownKeyCount;

        return new CheckCounts($attachedCount, $staleCount, $unmatchedCount, $unknownKeyCount);
    }

    /**
     * Writes the check of each imported question, or removes the stored one when its entry is gone or suggests an
     * unknown key; runs inside the import's transaction.
     *
     * @param CheckSet $checks
     * @param array<string, Question> $questions the imported questions by stable key
     *
     * @return void
     */
    public function write(CheckSet $checks, array $questions): void
    {
        $questionIds = [];

        foreach ($questions as $question) {
            $questionId = $question->getId();

            if (null !== $questionId) {
                $questionIds[] = $questionId;
            }
        }

        $stored = $this->questionCheckRepository->findByQuestionIds($questionIds);

        foreach ($questions as $stableKey => $question) {
            $checkEntry = $checks->entries[$stableKey] ?? null;
            $contentHash = $question->getContentHash();
            $answers = $question->getAnswers();
            $hasUnknownKeys = (null !== $checkEntry) && $this->hasUnknownKeys($checkEntry, $contentHash, $answers);
            $entry = $hasUnknownKeys ? null : $checkEntry;
            $questionId = (int)$question->getId();
            $check = $stored[$questionId] ?? null;
            $this->writeOne($question, $entry, $check);
        }
    }

    /**
     * Tells whether a current check suggests an answer key its question does not have; such a check is not attached.
     *
     * @param CheckEntry $entry
     * @param string $contentHash
     * @param list<array{key: string, label: string, text: string, correct: bool}> $answers
     *
     * @return bool
     */
    private function hasUnknownKeys(CheckEntry $entry, string $contentHash, array $answers): bool
    {
        $isCurrent = ($entry->contentHash === $contentHash);
        $answerKeys = array_column($answers, self::ANSWER_KEY);
        $unknownKeys = array_diff($entry->suggestedKeys, $answerKeys);

        return $isCurrent && ([] !== $unknownKeys);
    }

    /**
     * Inserts, updates or removes the check of one question.
     *
     * @param Question $question
     * @param CheckEntry|null $entry
     * @param QuestionCheck|null $check
     *
     * @return void
     */
    private function writeOne(Question $question, ?CheckEntry $entry, ?QuestionCheck $check): void
    {
        if ((null !== $entry) && (null !== $check)) {
            $check->apply($entry);
        }

        if ((null !== $entry) && (null === $check)) {
            $newCheck = new QuestionCheck($question, $entry);
            $this->entityManager->persist($newCheck);
        }

        if ((null === $entry) && (null !== $check)) {
            $this->entityManager->remove($check);
        }
    }
}
