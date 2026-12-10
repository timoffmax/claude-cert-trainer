<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\AttemptMode;
use App\Enum\AttemptStatus;
use App\Enum\Certification;
use App\Enum\ExamTopic;
use App\Quiz\ExamRules;
use App\Repository\AttemptRepository;
use DateInterval;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use SortDirection;

/**
 * Stores one quiz run of one user: its setup, the picked questions and the totals of its scored items.
 */
#[ORM\Entity(repositoryClass: AttemptRepository::class)]
#[ORM\Table(name: 'attempt')]
#[ORM\Index(name: 'idx_attempt_status', columns: ['status'])]
#[ORM\Index(name: 'idx_attempt_finished_at', columns: ['finished_at'])]
#[ORM\Index(name: 'idx_attempt_user', columns: ['user_id'])]
#[ORM\Index(name: 'idx_attempt_user_certification', columns: ['user_id', 'certification'])]
class Attempt
{
    private const int PERCENT = 100;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private User $user;

    #[ORM\Column(length: Question::ENUM_LENGTH, enumType: AttemptMode::class)]
    private AttemptMode $mode;

    /** The exam the run trains for; a row stored before the app had a second certification holds the default. */
    #[ORM\Column(length: Question::ENUM_LENGTH, enumType: Certification::class, options: ['default' => User::DEFAULT_CERTIFICATION->value])]
    private Certification $certification;

    #[ORM\Column]
    private int $length;

    /** @var list<int> */
    #[ORM\Column(type: Types::JSON)]
    private array $questionIds;

    #[ORM\Column]
    private int $seed;

    /** The pool left out the questions the answer check doubted; null for an attempt stored before this rule. */
    #[ORM\Column(nullable: true)]
    private ?bool $skipsDoubted;

    /**
     * The values of the exam domains the setup picked; empty for every domain, null for an attempt stored before topics.
     *
     * @var list<string>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $topics;

    #[ORM\Column(length: Question::ENUM_LENGTH, enumType: AttemptStatus::class)]
    private AttemptStatus $status = AttemptStatus::Active;

    #[ORM\Column]
    private DateTimeImmutable $startedAt;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $deadlineAt;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $finishedAt = null;

    #[ORM\Column]
    private int $scoredCount = 0;

    #[ORM\Column]
    private int $correctCount = 0;

    /** @var Collection<int, AttemptItem> */
    #[ORM\OneToMany(targetEntity: AttemptItem::class, mappedBy: 'attempt', cascade: ['persist'])]
    #[ORM\OrderBy(['position' => SortDirection::Ascending])]
    private Collection $items;

    /**
     * Creates an active attempt of the user with its setup and picked questions.
     *
     * @param User $user
     * @param AttemptMode $mode
     * @param Certification $certification
     * @param list<int> $questionIds
     * @param int $seed
     * @param DateTimeImmutable $startedAt
     * @param DateTimeImmutable|null $deadlineAt
     * @param bool $skipsDoubted
     * @param list<ExamTopic> $topics the topics the setup picked; every topic of the certification when empty
     */
    public function __construct(
        User $user,
        AttemptMode $mode,
        Certification $certification,
        array $questionIds,
        int $seed,
        DateTimeImmutable $startedAt,
        ?DateTimeImmutable $deadlineAt,
        bool $skipsDoubted = false,
        array $topics = [],
    ) {
        $this->user = $user;
        $this->mode = $mode;
        $this->certification = $certification;
        $this->questionIds = $questionIds;
        $this->length = count($questionIds);
        $this->seed = $seed;
        $this->startedAt = $startedAt;
        $this->deadlineAt = $deadlineAt;
        $this->skipsDoubted = $skipsDoubted;
        $this->topics = array_map(static fn (ExamTopic $topic): string => $topic->value, $topics);
        $this->items = new ArrayCollection();
    }

    /**
     * Adds an item to the collection; the AttemptItem constructor calls it.
     *
     * @param AttemptItem $item
     *
     * @return void
     */
    public function addItem(AttemptItem $item): void
    {
        $this->items->add($item);
    }

    /**
     * Closes the attempt with its final status.
     *
     * @param AttemptStatus $status
     * @param DateTimeImmutable $now
     *
     * @return void
     */
    public function close(AttemptStatus $status, DateTimeImmutable $now): void
    {
        $this->status = $status;
        $this->finishedAt = $now;
    }

    /**
     * Stores the totals of the scored items, as the scorer or the regrader counts them.
     *
     * @param int $scoredCount
     * @param int $correctCount
     *
     * @return void
     */
    public function setTotals(int $scoredCount, int $correctCount): void
    {
        $this->scoredCount = $scoredCount;
        $this->correctCount = $correctCount;
    }

    /**
     * Counts the scored items and the correct ones among them, then stores both totals.
     *
     * @return void
     */
    public function recountTotals(): void
    {
        $scoredCount = 0;
        $correctCount = 0;

        foreach ($this->items as $item) {
            $isScored = $item->wasScored();
            $isCorrectScore = $isScored && (true === $item->isCorrect());
            $scoredCount += (int)$isScored;
            $correctCount += (int)$isCorrectScore;
        }

        $this->setTotals($scoredCount, $correctCount);
    }

    /**
     * Returns the item at the 1-based position, or null when the attempt has no such position.
     *
     * @param int $position
     *
     * @return AttemptItem|null
     */
    public function findItem(int $position): ?AttemptItem
    {
        $result = null;

        foreach ($this->items as $item) {
            if ($position === $item->getPosition()) {
                $result = $item;
            }
        }

        return $result;
    }

    /**
     * Returns the position of the first unanswered item, or the last position when every item has an answer.
     *
     * @return int
     */
    public function firstOpenPosition(): int
    {
        $result = $this->length;
        $hasOpen = false;

        foreach ($this->items as $item) {
            $isFirstOpen = (false === $hasOpen) && (false === $item->isAnswered());

            if ($isFirstOpen) {
                $result = $item->getPosition();
                $hasOpen = true;
            }
        }

        return $result;
    }

    /**
     * Tells whether the attempt is still open (not finished, expired or abandoned).
     *
     * @return bool
     */
    public function isActive(): bool
    {
        return (AttemptStatus::Active === $this->status);
    }

    /**
     * Tells whether a new start finishes the open attempt with its answers instead of abandoning it: a training,
     * drill or review run that holds an answer.
     *
     * @return bool
     */
    public function keepsAnswersOnNewStart(): bool
    {
        $result = false;
        $isKeptMode = (false === $this->mode->isExamRun());

        if ($this->isActive() && $isKeptMode) {
            $result = $this->hasAnsweredItem();
        }

        return $result;
    }

    /**
     * Tells whether the attempt is still open although its deadline has come; pages derive it, nothing stores it.
     *
     * @param DateTimeImmutable $now
     *
     * @return bool
     */
    public function isExpiredAt(DateTimeImmutable $now): bool
    {
        $result = false;

        if ($this->isActive() && (null !== $this->deadlineAt)) {
            $result = ($now >= $this->deadlineAt);
        }

        return $result;
    }

    /**
     * Tells whether a post at this time comes later than the deadline plus the grace; such a post is refused.
     *
     * @param DateTimeImmutable $now
     *
     * @return bool
     */
    public function isLateAt(DateTimeImmutable $now): bool
    {
        $result = false;

        if (null !== $this->deadlineAt) {
            $graceSeconds = ExamRules::LATE_POST_GRACE_SECONDS;
            $grace = new DateInterval("PT{$graceSeconds}S");
            $lastPostAt = $this->deadlineAt->add($grace);
            $result = ($now > $lastPostAt);
        }

        return $result;
    }

    /**
     * Returns the whole seconds left until the deadline (0 once it has come), or null without a deadline.
     *
     * @param DateTimeImmutable $now
     *
     * @return int|null
     */
    public function secondsLeftAt(DateTimeImmutable $now): ?int
    {
        $result = null;

        if (null !== $this->deadlineAt) {
            $deadlineSeconds = $this->deadlineAt->getTimestamp();
            $nowSeconds = $now->getTimestamp();
            $result = max(0, $deadlineSeconds - $nowSeconds);
        }

        return $result;
    }

    /**
     * Tells whether its unanswered items count as wrong: an exam run that closed with grading (finished or expired).
     *
     * @return bool
     */
    public function countsUnansweredItems(): bool
    {
        return $this->isGradedClose() && $this->mode->isExamRun();
    }

    /**
     * Tells whether the attempt closed with grading (finished or expired), so that its result counts.
     *
     * @return bool
     */
    public function isGradedClose(): bool
    {
        return match ($this->status) {
            AttemptStatus::Finished, AttemptStatus::Expired => true,
            AttemptStatus::Active, AttemptStatus::Abandoned => false,
        };
    }

    /**
     * Returns the whole seconds from the start to the end of a closed attempt, or null while it is open.
     *
     * @return int|null
     */
    public function secondsUsed(): ?int
    {
        $result = null;

        if (null !== $this->finishedAt) {
            $finishedSeconds = $this->finishedAt->getTimestamp();
            $startedSeconds = $this->startedAt->getTimestamp();
            $result = max(0, $finishedSeconds - $startedSeconds);
        }

        return $result;
    }

    /**
     * Returns the whole seconds from the start to the deadline, or null without a deadline.
     *
     * @return int|null
     */
    public function secondsAllowed(): ?int
    {
        $result = null;

        if (null !== $this->deadlineAt) {
            $deadlineSeconds = $this->deadlineAt->getTimestamp();
            $startedSeconds = $this->startedAt->getTimestamp();
            $result = $deadlineSeconds - $startedSeconds;
        }

        return $result;
    }

    /**
     * Returns the share of correct answers among the scored items, rounded down, or null when nothing was scored.
     *
     * @return int|null
     */
    public function getPercent(): ?int
    {
        $result = null;

        if (0 < $this->scoredCount) {
            $share = intdiv($this->correctCount * self::PERCENT, $this->scoredCount);
            $result = $share;
        }

        return $result;
    }

    /**
     * @return int|null
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Returns the user who runs the attempt.
     *
     * @return User
     */
    public function getUser(): User
    {
        return $this->user;
    }

    /**
     * @return AttemptMode
     */
    public function getMode(): AttemptMode
    {
        return $this->mode;
    }

    /**
     * Returns the certification the attempt trains for; its pages take the exam numbers from it.
     *
     * @return Certification
     */
    public function getCertification(): Certification
    {
        return $this->certification;
    }

    /**
     * @return int
     */
    public function getLength(): int
    {
        return $this->length;
    }

    /**
     * @return list<int>
     */
    public function getQuestionIds(): array
    {
        return $this->questionIds;
    }

    /**
     * @return int
     */
    public function getSeed(): int
    {
        return $this->seed;
    }

    /**
     * Tells whether the attempt's pool left out the questions the answer check doubted.
     *
     * @return bool
     */
    public function skipsDoubted(): bool
    {
        return (true === $this->skipsDoubted);
    }

    /**
     * Tells whether a new quiz with this attempt's setup skips the doubted questions: the stored rule, or the
     * mode's default for an attempt stored before the rule.
     *
     * @return bool
     */
    public function skipsDoubtedAsSetup(): bool
    {
        return $this->skipsDoubted ?? $this->mode->skipsDoubtedByDefault();
    }

    /**
     * Returns the exam topics the setup picked, in the order of the exam page; none means every topic.
     *
     * @return list<ExamTopic>
     */
    public function getTopics(): array
    {
        $values = $this->topics ?? [];

        return ExamTopic::listOf($values, $this->certification);
    }

    /**
     * @return AttemptStatus
     */
    public function getStatus(): AttemptStatus
    {
        return $this->status;
    }

    /**
     * @return DateTimeImmutable
     */
    public function getStartedAt(): DateTimeImmutable
    {
        return $this->startedAt;
    }

    /**
     * @return DateTimeImmutable|null
     */
    public function getDeadlineAt(): ?DateTimeImmutable
    {
        return $this->deadlineAt;
    }

    /**
     * @return DateTimeImmutable|null
     */
    public function getFinishedAt(): ?DateTimeImmutable
    {
        return $this->finishedAt;
    }

    /**
     * @return int
     */
    public function getScoredCount(): int
    {
        return $this->scoredCount;
    }

    /**
     * @return int
     */
    public function getCorrectCount(): int
    {
        return $this->correctCount;
    }

    /**
     * @return Collection<int, AttemptItem>
     */
    public function getItems(): Collection
    {
        return $this->items;
    }

    /**
     * Tells whether at least one item holds an answer.
     *
     * @return bool
     */
    private function hasAnsweredItem(): bool
    {
        $isAnswered = static fn (int $key, AttemptItem $item): bool => $item->isAnswered();

        return $this->items->exists($isAnswered);
    }
}
