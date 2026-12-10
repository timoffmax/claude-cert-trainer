<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\AttemptItemRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Stores one question of an attempt: the shown answer order, the owner's choice and how it was graded.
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

    /**
     * Creates the item and adds it to its attempt.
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
        $attempt->addItem($this);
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
}
