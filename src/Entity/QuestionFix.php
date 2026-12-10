<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\FixStatus;
use App\Repository\QuestionFixRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;

/**
 * Stores the owner's correction of one question; the import never writes it.
 */
#[ORM\Entity(repositoryClass: QuestionFixRepository::class)]
#[ORM\Table(name: 'question_fix')]
class QuestionFix
{
    /** An http(s) link with no space, quote or angle bracket; anything else never reaches a page. */
    public const string DOC_URL_PATTERN = '#^https?://[^\s"<>]+\z#i';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(unique: true, nullable: false)]
    private Question $question;

    #[ORM\Column(length: Question::ENUM_LENGTH, enumType: FixStatus::class)]
    private FixStatus $status;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $correctKeys;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $note = null;

    #[ORM\Column(length: Question::URL_LENGTH, nullable: true)]
    private ?string $docUrl = null;

    #[ORM\Column(length: Question::HASH_LENGTH)]
    private string $basedOnHash;

    #[ORM\Column]
    private DateTimeImmutable $updatedAt;

    /**
     * Creates the fix against the question's current content.
     *
     * @param Question $question
     * @param FixStatus $status
     * @param list<string> $correctKeys
     * @param string|null $note
     * @param string|null $docUrl
     * @param DateTimeImmutable $now
     */
    public function __construct(
        Question $question,
        FixStatus $status,
        array $correctKeys,
        ?string $note,
        ?string $docUrl,
        DateTimeImmutable $now,
    ) {
        $this->question = $question;
        $this->change($status, $correctKeys, $note, $docUrl, $now);
    }

    /**
     * Replaces the fix and bases it on the question's current content hash.
     *
     * @param FixStatus $status
     * @param list<string> $correctKeys
     * @param string|null $note
     * @param string|null $docUrl
     * @param DateTimeImmutable $now
     *
     * @return void
     */
    public function change(
        FixStatus $status,
        array $correctKeys,
        ?string $note,
        ?string $docUrl,
        DateTimeImmutable $now,
    ): void {
        $contentHash = $this->question->getContentHash();
        $this->assign($status, $correctKeys, $note, $docUrl, $contentHash, $now);
    }

    /**
     * Replaces the fix with exported values, keeping the content hash it was based on, so a stale fix stays stale.
     *
     * @param FixStatus $status
     * @param list<string> $correctKeys
     * @param string|null $note
     * @param string|null $docUrl
     * @param string $basedOnHash
     * @param DateTimeImmutable $updatedAt
     *
     * @return void
     */
    public function restore(
        FixStatus $status,
        array $correctKeys,
        ?string $note,
        ?string $docUrl,
        string $basedOnHash,
        DateTimeImmutable $updatedAt,
    ): void {
        $this->assign($status, $correctKeys, $note, $docUrl, $basedOnHash, $updatedAt);
    }

    /**
     * Tells whether the fix replaces the bank's correct answers with the owner's.
     *
     * @return bool
     */
    public function overridesAnswers(): bool
    {
        return (FixStatus::Overridden === $this->status);
    }

    /**
     * Tells whether the owner's answers grade the question now: an override that is not stale.
     *
     * @return bool
     */
    public function replacesBankAnswers(): bool
    {
        return $this->overridesAnswers() && (false === $this->isStale());
    }

    /**
     * Tells whether the question changed upstream after the owner wrote this fix.
     *
     * @return bool
     */
    public function isStale(): bool
    {
        $contentHash = $this->question->getContentHash();

        return ($this->basedOnHash !== $contentHash);
    }

    /**
     * @return int|null
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * @return Question
     */
    public function getQuestion(): Question
    {
        return $this->question;
    }

    /**
     * @return FixStatus
     */
    public function getStatus(): FixStatus
    {
        return $this->status;
    }

    /**
     * @return list<string>
     */
    public function getCorrectKeys(): array
    {
        return $this->correctKeys;
    }

    /**
     * @return string|null
     */
    public function getNote(): ?string
    {
        return $this->note;
    }

    /**
     * @return string|null
     */
    public function getDocUrl(): ?string
    {
        return $this->docUrl;
    }

    /**
     * @return string
     */
    public function getBasedOnHash(): string
    {
        return $this->basedOnHash;
    }

    /**
     * @return DateTimeImmutable
     */
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * Stores the values after checking that the doc link is an http(s) URL.
     *
     * @param FixStatus $status
     * @param list<string> $correctKeys
     * @param string|null $note
     * @param string|null $docUrl
     * @param string $basedOnHash
     * @param DateTimeImmutable $updatedAt
     *
     * @return void
     */
    private function assign(
        FixStatus $status,
        array $correctKeys,
        ?string $note,
        ?string $docUrl,
        string $basedOnHash,
        DateTimeImmutable $updatedAt,
    ): void {
        $isUsableUrl = ((null === $docUrl) || (1 === preg_match(self::DOC_URL_PATTERN, $docUrl)));

        if (false === $isUsableUrl) {
            throw new InvalidArgumentException('The doc link must be an http(s) URL.');
        }

        $this->status = $status;
        $this->correctKeys = $correctKeys;
        $this->note = $note;
        $this->docUrl = $docUrl;
        $this->basedOnHash = $basedOnHash;
        $this->updatedAt = $updatedAt;
    }
}
