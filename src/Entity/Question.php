<?php

declare(strict_types=1);

namespace App\Entity;

use App\Bank\ImportedQuestion;
use App\Enum\Bank;
use App\Enum\Certification;
use App\Enum\ExamTopic;
use App\Enum\Relevance;
use App\Repository\QuestionRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Stores one bank question; the import upserts it by stable key and retires it instead of deleting it.
 */
#[ORM\Entity(repositoryClass: QuestionRepository::class)]
#[ORM\Table(name: 'question')]
#[ORM\Index(name: 'idx_question_bank', columns: ['bank'])]
#[ORM\Index(name: 'idx_question_exam_topic', columns: ['exam_topic'])]
class Question
{
    public const int STABLE_KEY_LENGTH = 80;

    public const int HASH_LENGTH = 64;

    public const int ENUM_LENGTH = 20;

    public const int TOPIC_LENGTH = 40;

    public const int CATEGORY_LENGTH = 100;

    public const int DOC_PATH_LENGTH = 255;

    public const int URL_LENGTH = 500;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: self::STABLE_KEY_LENGTH, unique: true)]
    private string $stableKey;

    #[ORM\Column(length: self::ENUM_LENGTH, enumType: Bank::class)]
    private Bank $bank;

    #[ORM\Column(length: self::CATEGORY_LENGTH)]
    private string $category;

    #[ORM\Column(length: self::TOPIC_LENGTH, enumType: ExamTopic::class)]
    private ExamTopic $examTopic;

    #[ORM\Column(length: self::ENUM_LENGTH, enumType: Relevance::class)]
    private Relevance $relevance;

    #[ORM\Column(type: Types::TEXT)]
    private string $text;

    /** @var list<array{key: string, label: string, text: string, correct: bool}> */
    #[ORM\Column(type: Types::JSON)]
    private array $answers;

    #[ORM\Column]
    private bool $shuffleAnswers;

    #[ORM\Column(length: self::DOC_PATH_LENGTH, nullable: true)]
    private ?string $docPath;

    #[ORM\Column(length: self::URL_LENGTH, nullable: true)]
    private ?string $docUrl;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $help;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $explanation;

    #[ORM\Column(length: self::HASH_LENGTH)]
    private string $contentHash;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $retiredAt = null;

    /**
     * Creates the row from an imported question.
     *
     * @param ImportedQuestion $imported
     */
    public function __construct(ImportedQuestion $imported)
    {
        $this->stableKey = $imported->stableKey;
        $this->bank = $imported->bank;
        $this->applyImport($imported);
    }

    /**
     * Tells whether the row already holds every value of the imported question.
     *
     * @param ImportedQuestion $imported
     *
     * @return bool
     */
    public function matchesImport(ImportedQuestion $imported): bool
    {
        $result = ($this->stableKey === $imported->stableKey);
        $result = $result && ($this->bank === $imported->bank);
        $result = $result && ($this->category === $imported->category);
        $result = $result && ($this->examTopic === $imported->examTopic);
        $result = $result && ($this->relevance === $imported->relevance);
        $result = $result && ($this->text === $imported->text);
        $result = $result && ($this->answers === $imported->answers);
        $result = $result && ($this->shuffleAnswers === $imported->shuffleAnswers);
        $result = $result && ($this->docPath === $imported->docPath) && ($this->docUrl === $imported->docUrl);
        $result = $result && ($this->help === $imported->help) && ($this->explanation === $imported->explanation);

        return $result && ($this->contentHash === $imported->contentHash);
    }

    /**
     * Copies the imported values that may change under the same stable key.
     *
     * @param ImportedQuestion $imported
     *
     * @return void
     */
    public function applyImport(ImportedQuestion $imported): void
    {
        $this->category = $imported->category;
        $this->examTopic = $imported->examTopic;
        $this->relevance = $imported->relevance;
        $this->text = $imported->text;
        $this->answers = $imported->answers;
        $this->shuffleAnswers = $imported->shuffleAnswers;
        $this->docPath = $imported->docPath;
        $this->docUrl = $imported->docUrl;
        $this->help = $imported->help;
        $this->explanation = $imported->explanation;
        $this->contentHash = $imported->contentHash;
    }

    /**
     * Marks the question as gone from its bank; past attempts keep pointing at it.
     *
     * @param DateTimeImmutable $now
     *
     * @return void
     */
    public function retire(DateTimeImmutable $now): void
    {
        $this->retiredAt = $now;
    }

    /**
     * Brings a retired question back with the values of the returning bank entry.
     *
     * @param ImportedQuestion $imported
     *
     * @return void
     */
    public function revive(ImportedQuestion $imported): void
    {
        $this->retiredAt = null;
        $this->applyImport($imported);
    }

    /**
     * @return int|null
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * @return string
     */
    public function getStableKey(): string
    {
        return $this->stableKey;
    }

    /**
     * @return Bank
     */
    public function getBank(): Bank
    {
        return $this->bank;
    }

    /**
     * @return string
     */
    public function getCategory(): string
    {
        return $this->category;
    }

    /**
     * @return ExamTopic
     */
    public function getExamTopic(): ExamTopic
    {
        return $this->examTopic;
    }

    /**
     * Returns the certification whose exam the question trains for: the one of its exam topic.
     *
     * @return Certification
     */
    public function getCertification(): Certification
    {
        return $this->examTopic->certification();
    }

    /**
     * @return Relevance
     */
    public function getRelevance(): Relevance
    {
        return $this->relevance;
    }

    /**
     * @return string
     */
    public function getText(): string
    {
        return $this->text;
    }

    /**
     * @return list<array{key: string, label: string, text: string, correct: bool}>
     */
    public function getAnswers(): array
    {
        return $this->answers;
    }

    /**
     * Returns the keys of the answers the bank marks correct, in source order.
     *
     * @return list<string>
     */
    public function getCorrectKeys(): array
    {
        $result = [];

        foreach ($this->answers as $answer) {
            if (true === $answer['correct']) {
                $result[] = $answer['key'];
            }
        }

        return $result;
    }

    /**
     * @return bool
     */
    public function isShuffleAnswers(): bool
    {
        return $this->shuffleAnswers;
    }

    /**
     * @return string|null
     */
    public function getDocPath(): ?string
    {
        return $this->docPath;
    }

    /**
     * @return string|null
     */
    public function getDocUrl(): ?string
    {
        return $this->docUrl;
    }

    /**
     * @return string|null
     */
    public function getHelp(): ?string
    {
        return $this->help;
    }

    /**
     * @return string|null
     */
    public function getExplanation(): ?string
    {
        return $this->explanation;
    }

    /**
     * @return string
     */
    public function getContentHash(): string
    {
        return $this->contentHash;
    }

    /**
     * @return DateTimeImmutable|null
     */
    public function getRetiredAt(): ?DateTimeImmutable
    {
        return $this->retiredAt;
    }

    /**
     * @return bool
     */
    public function isRetired(): bool
    {
        return (null !== $this->retiredAt);
    }
}
