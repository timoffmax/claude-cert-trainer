<?php

declare(strict_types=1);

namespace App\Tests;

use App\Bank\ImportedQuestion;
use App\Entity\Question;
use App\Enum\Bank;
use App\Enum\ExamTopic;
use App\Enum\Relevance;

/**
 * Builds Question entities for tests; the stable key is "<bank>:<text key>", and answer keys are "<text key>-a", "<text key>-b"... in source order.
 * Without a given bank, a question belongs to the public bank of its exam topic's certification.
 */
trait QuestionFactoryTrait
{
    private const array LETTERS = ['a', 'b', 'c', 'd', 'e', 'f'];

    /**
     * @param list<bool> $correctFlags one entry per answer, true for a correct one
     * @param list<string> $answerTexts the texts of the first answers; the others keep "Answer <letter> of <text key>"
     */
    private function makeQuestion(
        string $textKey,
        array $correctFlags = [true, false, false, false],
        ?Bank $bank = null,
        string $category = '1.1 Agentic loops',
        Relevance $relevance = Relevance::Current,
        ?string $docUrl = null,
        ?string $text = null,
        bool $shuffleAnswers = true,
        ExamTopic $examTopic = ExamTopic::AgenticArchitecture,
        ?string $explanation = null,
        array $answerTexts = [],
    ): Question {
        $answers = [];
        $bank ??= $examTopic->certification()->pack()->bank();

        foreach ($correctFlags as $index => $isCorrect) {
            $letter = self::LETTERS[$index];
            $answers[] = [
                'key' => "{$textKey}-{$letter}",
                'label' => strtoupper($letter),
                'text' => $answerTexts[$index] ?? "Answer {$letter} of {$textKey}",
                'correct' => $isCorrect,
            ];
        }

        $imported = new ImportedQuestion(
            "{$bank->value}:{$textKey}",
            $bank,
            $category,
            $examTopic,
            $relevance,
            $text ?? "Question {$textKey}?",
            $answers,
            $shuffleAnswers,
            null,
            $docUrl,
            null,
            hash('sha256', $textKey),
            $explanation,
        );

        return new Question($imported);
    }
}
