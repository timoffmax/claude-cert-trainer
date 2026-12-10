<?php

declare(strict_types=1);

namespace App\Quiz;

use App\Bank\TextNormalizer;
use App\Entity\Question;
use App\Repository\QuestionRepository;

/**
 * Loads the questions a setup may draw from: live, not excluded, of the picked domains, without the doubted ones
 * when the setup skips them.
 */
final readonly class QuestionPool
{
    /**
     * Takes the repository and the normaliser that makes the duplicate-text keys.
     *
     * @param QuestionRepository $questionRepository
     * @param TextNormalizer $textNormalizer
     */
    public function __construct(
        private QuestionRepository $questionRepository,
        private TextNormalizer $textNormalizer,
    ) {
    }

    /**
     * Returns the pool's questions keyed by id.
     *
     * @param QuizSetup $setup
     *
     * @return array<int, Question>
     */
    public function questions(QuizSetup $setup): array
    {
        $result = [];
        $questions = $this->questionRepository->findPool(skipsDoubted: $setup->skipsDoubted, certification: $setup->certification, topics: $setup->topics);

        foreach ($questions as $question) {
            $questionId = (int)$question->getId();
            $result[$questionId] = $question;
        }

        return $result;
    }

    /**
     * Turns the pool's questions into picker candidates.
     *
     * @param array<int, Question> $questions
     *
     * @return list<PickCandidate>
     */
    public function candidates(array $questions): array
    {
        $result = [];

        foreach ($questions as $questionId => $question) {
            $stableKey = $question->getStableKey();
            $text = $question->getText();
            $textKey = $this->textNormalizer->normalize($text);
            $answers = $question->getAnswers();
            $answerKeys = array_column($answers, 'key');
            $bank = $question->getBank();
            $examTopic = $question->getExamTopic();
            $shuffleAnswers = $question->isShuffleAnswers();
            $result[] = new PickCandidate($questionId, $stableKey, $bank, $examTopic, $textKey, $answerKeys, $shuffleAnswers);
        }

        return $result;
    }
}
