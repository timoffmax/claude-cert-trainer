<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\AttemptItemRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Stores one question of an attempt: the shown answer order and answers, the owner's choice and how it was graded.
 */
#[ORM\Entity(repositoryClass: AttemptItemRepository::class)]
#[ORM\Table(name: 'attempt_item')]
#[ORM\UniqueConstraint(name: 'uniq_attempt_item_position', columns: ['attempt_id', 'position'])]
#[ORM\Index(name: 'idx_attempt_item_question', columns: ['question_id'])]
class AttemptItem
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'items')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Attempt $attempt;

    #[ORM\Column]
    private int $position;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private Question $question;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $answerOrder;

    /** @var list<string>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $selectedKeys = null;

    #[ORM\Column]
    private bool $flagged = false;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $answeredAt = null;

    #[ORM\Column(nullable: true)]
    private ?bool $isCorrect = null;

    #[ORM\Column]
    private bool $wasScored = false;

    /** @var list<string>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $correctKeysAtGrading = null;

    /** @var list<array{key: string, label: string, text: string, correct: bool}>|null null: stored before the column */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $askedAnswers;

    /**
     * Creates the item with a copy of the asked answers and adds it to its attempt.
     *
     * @param Attempt $attempt
     * @param int $position
     * @param Question $question
     * @param list<string> $answerOrder
     */
    public function __construct(Attempt $attempt, int $position, Question $question, array $answerOrder)
    {
        $this->attempt = $attempt;
        $this->position = $position;
        $this->question = $question;
        $this->answerOrder = $answerOrder;
        $this->askedAnswers = $this->answersInOrder($question, $answerOrder);
        $attempt->addItem($this);
    }

    /**
     * Returns the answers the item shows: its stored answers once the answers changed, else the question's.
     *
     * @return list<array{key: string, label: string, text: string, correct: bool}>
     */
    public function getAnswers(): array
    {
        $result = $this->question->getAnswers();
        $hasChangedAnswers = $this->hasChangedAnswers();

        if ($hasChangedAnswers) {
            $result = $this->askedAnswers ?? [];
        }

        return $result;
    }

    /**
     * Tells whether an import removed an answer the item showed or made an answer it did not show correct; the item
     * then shows and grades its stored answers.
     *
     * @return bool
     */
    public function hasChangedAnswers(): bool
    {
        $result = false;

        if (null !== $this->askedAnswers) {
            $answers = $this->question->getAnswers();
            $currentKeys = array_column($answers, 'key');
            $correctKeys = $this->question->getCorrectKeys();
            $removedKeys = array_diff($this->answerOrder, $currentKeys);
            $unshownCorrectKeys = array_diff($correctKeys, $this->answerOrder);
            $result = (([] !== $removedKeys) || ([] !== $unshownCorrectKeys));
        }

        return $result;
    }

    /**
     * Returns the correct keys of one answer version: the question's current ones when the item showed them all, else
     * the stored ones of the asked answers, so that a grading never mixes two versions.
     *
     * @return list<string>
     */
    public function getAskedCorrectKeys(): array
    {
        $result = $this->question->getCorrectKeys();
        $askedAnswers = $this->askedAnswers ?? [];
        $askedKeys = array_column($askedAnswers, 'key');
        $unshownCorrectKeys = array_diff($result, $askedKeys);
        $usesStoredKeys = (([] === $result) || ([] !== $unshownCorrectKeys));

        if ($usesStoredKeys) {
            $result = $this->storedCorrectKeys($askedAnswers);
        }

        return $result;
    }

    /**
     * Stores the owner's answer.
     *
     * @param list<string> $selectedKeys
     * @param DateTimeImmutable $now
     *
     * @return void
     */
    public function answer(array $selectedKeys, DateTimeImmutable $now): void
    {
        $this->selectedKeys = $selectedKeys;
        $this->answeredAt = $now;
    }

    /**
     * Removes the owner's answer, so that the item counts as unanswered again.
     *
     * @return void
     */
    public function clearAnswer(): void
    {
        $this->selectedKeys = null;
        $this->answeredAt = null;
    }

    /**
     * Tells whether the owner answered the item.
     *
     * @return bool
     */
    public function isAnswered(): bool
    {
        return (null !== $this->selectedKeys);
    }

    /**
     * Tells whether the item holds a grade; an item no grading reached yet has none.
     *
     * @return bool
     */
    public function isGraded(): bool
    {
        return (null !== $this->correctKeysAtGrading);
    }

    /**
     * Stores the grading result and the correct keys it used.
     *
     * @param bool|null $isCorrect
     * @param bool $wasScored
     * @param list<string> $correctKeys
     *
     * @return void
     */
    public function grade(?bool $isCorrect, bool $wasScored, array $correctKeys): void
    {
        $this->isCorrect = $isCorrect;
        $this->wasScored = $wasScored;
        $this->correctKeysAtGrading = $correctKeys;
    }

    /**
     * @param bool $flagged
     *
     * @return void
     */
    public function setFlagged(bool $flagged): void
    {
        $this->flagged = $flagged;
    }

    /**
     * @return int|null
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * @return Attempt
     */
    public function getAttempt(): Attempt
    {
        return $this->attempt;
    }

    /**
     * @return int
     */
    public function getPosition(): int
    {
        return $this->position;
    }

    /**
     * @return Question
     */
    public function getQuestion(): Question
    {
        return $this->question;
    }

    /**
     * @return list<string>
     */
    public function getAnswerOrder(): array
    {
        return $this->answerOrder;
    }

    /**
     * @return list<string>|null
     */
    public function getSelectedKeys(): ?array
    {
        return $this->selectedKeys;
    }

    /**
     * @return bool
     */
    public function isFlagged(): bool
    {
        return $this->flagged;
    }

    /**
     * @return DateTimeImmutable|null
     */
    public function getAnsweredAt(): ?DateTimeImmutable
    {
        return $this->answeredAt;
    }

    /**
     * @return bool|null
     */
    public function isCorrect(): ?bool
    {
        return $this->isCorrect;
    }

    /**
     * @return bool
     */
    public function wasScored(): bool
    {
        return $this->wasScored;
    }

    /**
     * @return list<string>|null
     */
    public function getCorrectKeysAtGrading(): ?array
    {
        return $this->correctKeysAtGrading;
    }

    /**
     * @return list<array{key: string, label: string, text: string, correct: bool}>|null
     */
    public function getAskedAnswers(): ?array
    {
        return $this->askedAnswers;
    }

    /**
     * Returns the question's answers of the given keys, in that order.
     *
     * @param Question $question
     * @param list<string> $answerOrder
     *
     * @return list<array{key: string, label: string, text: string, correct: bool}>
     */
    private function answersInOrder(Question $question, array $answerOrder): array
    {
        $result = [];
        $answers = $question->getAnswers();
        $answersByKey = array_column($answers, null, 'key');

        foreach ($answerOrder as $key) {
            if (array_key_exists($key, $answersByKey)) {
                $result[] = $answersByKey[$key];
            }
        }

        return $result;
    }

    /**
     * Returns the keys of the given answers whose stored mark is correct.
     *
     * @param list<array{key: string, label: string, text: string, correct: bool}> $answers
     *
     * @return list<string>
     */
    private function storedCorrectKeys(array $answers): array
    {
        $result = [];

        foreach ($answers as $answer) {
            if (true === $answer['correct']) {
                $result[] = $answer['key'];
            }
        }

        return $result;
    }
}
