<?php

declare(strict_types=1);

namespace App\Tests;

use App\Bank\ImportedQuestion;
use App\Entity\Question;

/**
 * Changes the answers of a stored question as a bank import does: a reworded answer gets a new key (its text hash).
 */
trait AnswerImportTrait
{
    /**
     * @param array<int, string> $texts the new text per answer position; the answer gets the key "<old key>-new"
     */
    private function rewordAnswers(Question $question, array $texts): void
    {
        $answers = [];

        foreach ($question->getAnswers() as $position => $answer) {
            if (isset($texts[$position])) {
                $answer['key'] = "{$answer['key']}-new";
                $answer['text'] = $texts[$position];
            }

            $answers[] = $answer;
        }

        $this->importAnswers($question, $answers);
    }

    /**
     * @param list<array{key: string, label: string, text: string, correct: bool}> $answers
     */
    private function importAnswers(Question $question, array $answers): void
    {
        $question->applyImport(new ImportedQuestion(
            $question->getStableKey(),
            $question->getBank(),
            $question->getCategory(),
            $question->getExamTopic(),
            $question->getRelevance(),
            $question->getText(),
            $answers,
            shuffleAnswers: false,
            docPath: null,
            docUrl: $question->getDocUrl(),
            help: null,
            contentHash: hash('sha256', json_encode($answers, JSON_THROW_ON_ERROR)),
        ));
    }
}
