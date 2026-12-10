<?php

declare(strict_types=1);

namespace App\Quiz;

use App\Check\CheckPresenter;
use App\Entity\AttemptItem;
use App\Entity\QuestionCheck;
use App\Entity\QuestionFix;

/**
 * Builds the item views; a view that hides the answers carries no correct key, verdict, help, explanation, answer
 * check, fix or question id.
 */
final readonly class ItemPresenter
{
    private const string LETTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    /**
     * Takes the formatters of the bank explanations and of the question texts, and the presenter of the answer checks.
     *
     * @param ExplanationFormatter $explanationFormatter
     * @param CheckPresenter $checkPresenter
     * @param QuestionTextFormatter $textFormatter
     */
    public function __construct(
        private ExplanationFormatter $explanationFormatter = new ExplanationFormatter(),
        private CheckPresenter $checkPresenter = new CheckPresenter(),
        private QuestionTextFormatter $textFormatter = new QuestionTextFormatter(),
    ) {
    }

    /**
     * Returns the view of one item; revealsAnswers is false on the question page of a running attempt (a timed exam
     * reveals nothing before its review).
     *
     * @param AttemptItem $item
     * @param QuestionFix|null $fix
     * @param QuestionCheck|null $check
     * @param bool $revealsAnswers
     *
     * @return ItemView
     */
    public function present(AttemptItem $item, ?QuestionFix $fix, ?QuestionCheck $check, bool $revealsAnswers): ItemView
    {
        $question = $item->getQuestion();
        $answers = $this->shownAnswers($item, $revealsAnswers);
        $checkView = null;
        $verdict = Verdict::NotGraded;
        $wasScored = false;
        $docUrl = null;
        $help = null;
        $explanation = [];
        $isOriginalExplanation = false;
        $fixStatus = null;
        $fixNote = null;
        $questionId = null;

        if ($revealsAnswers) {
            $verdict = $this->verdict($item);
            $wasScored = $item->wasScored();
            $fixDocUrl = $fix?->getDocUrl();
            $questionDocUrl = $question->getDocUrl();
            $docUrl = $this->safeUrl($fixDocUrl ?? $questionDocUrl);
            $help = $question->getHelp();
            $explanationText = $question->getExplanation();
            $explanation = $this->explanationFormatter->format($explanationText);
            $isOriginalExplanation = (true === $fix?->replacesBankAnswers());
            $fixStatus = $fix?->getStatus();
            $fixNote = $fix?->getNote();
            $lettersByKey = $this->lettersByKey($answers);
            $checkView = $this->checkPresenter->present($check, $lettersByKey, $isOriginalExplanation);
        }

        if ($revealsAnswers && (false === $this->isInOpenExam($item))) {
            $questionId = $question->getId();
        }

        $text = $question->getText();
        $bank = $question->getBank();
        $hasAppendedCode = $bank->appendsCode();
        $textBlocks = $this->textFormatter->blocks($text, $hasAppendedCode);
        $topic = $question->getExamTopic();
        $position = $item->getPosition();
        $isFlagged = $item->isFlagged();

        return new ItemView(
            $position,
            $text,
            $topic,
            $answers,
            $isFlagged,
            $revealsAnswers,
            $verdict,
            $wasScored,
            $docUrl,
            $help,
            $fixStatus,
            $fixNote,
            $textBlocks,
            $explanation,
            $isOriginalExplanation,
            $checkView,
            $questionId,
        );
    }

    /**
     * Lists the answers in the shown order, marked with the owner's choice and, when revealed, the graded keys.
     *
     * @param AttemptItem $item
     * @param bool $revealsAnswers
     *
     * @return list<ShownAnswer>
     */
    private function shownAnswers(AttemptItem $item, bool $revealsAnswers): array
    {
        $result = [];
        $question = $item->getQuestion();
        $answers = $question->getAnswers();
        $answersByKey = array_column($answers, null, 'key');
        $selectedKeys = $item->getSelectedKeys() ?? [];
        $correctKeys = $item->getCorrectKeysAtGrading() ?? [];
        $answerOrder = $item->getAnswerOrder();
        $isGraded = $revealsAnswers && $item->isGraded();

        foreach ($answerOrder as $index => $key) {
            $letter = substr(self::LETTERS, $index, 1);
            $text = $answersByKey[$key]['text'] ?? '';
            $isSelected = in_array($key, $selectedKeys, strict: true);
            $isCorrect = $revealsAnswers && in_array($key, $correctKeys, strict: true);
            $mark = $this->mark($isSelected, $isCorrect, $isGraded);
            $segments = $this->textFormatter->inline($text);
            $result[] = new ShownAnswer($letter, $key, $text, $isSelected, $mark, $segments);
        }

        return $result;
    }

    /**
     * Returns the answer's mark; with no grade shown, a picked answer is only the owner's choice.
     *
     * @param bool $isSelected
     * @param bool $isCorrect
     * @param bool $isGraded
     *
     * @return AnswerMark
     */
    private function mark(bool $isSelected, bool $isCorrect, bool $isGraded): AnswerMark
    {
        return match (true) {
            ($isSelected && $isCorrect) => AnswerMark::PickedCorrect,
            ($isSelected && $isGraded) => AnswerMark::PickedWrong,
            $isSelected => AnswerMark::Picked,
            $isCorrect => AnswerMark::Missed,
            default => AnswerMark::NotPicked,
        };
    }

    /**
     * Returns the item's verdict from its stored grade; a wrong answer with no key is the "I don't know" answer.
     *
     * @param AttemptItem $item
     *
     * @return Verdict
     */
    private function verdict(AttemptItem $item): Verdict
    {
        $isCorrect = $item->isCorrect();
        $isAnswered = $item->isAnswered();
        $hasNoKey = ([] === $item->getSelectedKeys());

        return match (true) {
            (true === $isCorrect) => Verdict::Correct,
            ((false === $isCorrect) && $hasNoKey) => Verdict::NotKnown,
            ((false === $isCorrect) && $isAnswered) => Verdict::Wrong,
            (false === $isAnswered) => Verdict::Unanswered,
            default => Verdict::NotGraded,
        };
    }

    /**
     * Returns the URL when it is a plain http(s) link, else null.
     *
     * @param string|null $url
     *
     * @return string|null
     */
    private function safeUrl(?string $url): ?string
    {
        $result = null;

        if ((null !== $url) && (1 === preg_match(QuestionFix::DOC_URL_PATTERN, $url))) {
            $result = $url;
        }

        return $result;
    }

    /**
     * Returns the letter of each shown answer by its key.
     *
     * @param list<ShownAnswer> $answers
     *
     * @return array<string, string>
     */
    private function lettersByKey(array $answers): array
    {
        $result = [];

        foreach ($answers as $answer) {
            $result[$answer->key] = $answer->letter;
        }

        return $result;
    }

    /**
     * Tells whether the item belongs to an exam or timed exam that still runs: its question page must stay unlinked.
     *
     * @param AttemptItem $item
     *
     * @return bool
     */
    private function isInOpenExam(AttemptItem $item): bool
    {
        $attempt = $item->getAttempt();
        $mode = $attempt->getMode();

        return $attempt->isActive() && $mode->isExamRun();
    }
}
