<?php

declare(strict_types=1);

namespace App\Entity;

use App\Check\CheckEntry;
use App\Check\Evidence;
use App\Enum\CheckVerdict;
use App\Enum\EvidenceKind;
use App\Repository\QuestionCheckRepository;
use App\Support\IsoDate;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;

/**
 * Stores the answer check of one question as the import read it from the bank's check file; only the import writes it.
 */
#[ORM\Entity(repositoryClass: QuestionCheckRepository::class)]
#[ORM\Table(name: 'question_check')]
class QuestionCheck
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(unique: true, nullable: false)]
    private Question $question;

    /** The question content hash the check was made for; another hash makes the check outdated. */
    #[ORM\Column(length: Question::HASH_LENGTH)]
    private string $contentHash;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $trust;

    #[ORM\Column(length: Question::ENUM_LENGTH, enumType: CheckVerdict::class)]
    private CheckVerdict $verdict;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $suggestedKeys;

    #[ORM\Column(type: Types::TEXT)]
    private string $explanation;

    /** @var list<array{kind: string, url: string, label: string}> */
    #[ORM\Column(type: Types::JSON)]
    private array $evidence;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private DateTimeImmutable $checkedOn;

    /**
     * Creates the check of the question from a check file entry.
     *
     * @param Question $question
     * @param CheckEntry $entry
     */
    public function __construct(Question $question, CheckEntry $entry)
    {
        $this->question = $question;
        $this->apply($entry);
    }

    /**
     * Copies the entry's values; the check date changes only when the entry names another day.
     *
     * @param CheckEntry $entry
     *
     * @return void
     */
    public function apply(CheckEntry $entry): void
    {
        $checkedOn = IsoDate::parse($entry->checked);

        if (null === $checkedOn) {
            throw new InvalidArgumentException('The check date must be a YYYY-MM-DD date.');
        }

        $evidence = [];

        foreach ($entry->evidence as $item) {
            $evidence[] = $item->toArray();
        }

        $this->contentHash = $entry->contentHash;
        $this->trust = $entry->trust;
        $this->verdict = $entry->verdict;
        $this->suggestedKeys = $entry->suggestedKeys;
        $this->explanation = $entry->explanation;
        $this->evidence = $evidence;
        $isOtherDay = (false === isset($this->checkedOn)) || ($entry->checked !== $this->getChecked());

        if (true === $isOtherDay) {
            $this->checkedOn = $checkedOn;
        }
    }

    /**
     * Tells whether the question changed since the check: the check is about another version of it.
     *
     * @return bool
     */
    public function isStale(): bool
    {
        $contentHash = $this->question->getContentHash();

        return ($this->contentHash !== $contentHash);
    }

    /**
     * Tells whether the check is current and flags the bank's marked answer (no "correct" verdict, or a low trust).
     *
     * @return bool
     */
    public function flagsAnswer(): bool
    {
        $isCurrent = (false === $this->isStale());

        return $isCurrent && $this->verdict->flagsAnswerAt($this->trust);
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
     * @return string
     */
    public function getContentHash(): string
    {
        return $this->contentHash;
    }

    /**
     * @return int
     */
    public function getTrust(): int
    {
        return $this->trust;
    }

    /**
     * @return CheckVerdict
     */
    public function getVerdict(): CheckVerdict
    {
        return $this->verdict;
    }

    /**
     * @return list<string>
     */
    public function getSuggestedKeys(): array
    {
        return $this->suggestedKeys;
    }

    /**
     * @return string
     */
    public function getExplanation(): string
    {
        return $this->explanation;
    }

    /**
     * Returns the stored evidence; an entry of an unknown kind is left out.
     *
     * @return list<Evidence>
     */
    public function getEvidence(): array
    {
        $result = [];

        foreach ($this->evidence as $item) {
            $kind = EvidenceKind::tryFrom($item[Evidence::KEY_KIND]);

            if (null !== $kind) {
                $result[] = new Evidence($kind, $item[Evidence::KEY_URL], $item[Evidence::KEY_LABEL]);
            }
        }

        return $result;
    }

    /**
     * Returns the check date as "YYYY-MM-DD".
     *
     * @return string
     */
    public function getChecked(): string
    {
        return $this->checkedOn->format(IsoDate::FORMAT);
    }
}
