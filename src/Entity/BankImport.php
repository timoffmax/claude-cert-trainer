<?php

declare(strict_types=1);

namespace App\Entity;

use App\Bank\ImportReport;
use App\Enum\Pack;
use App\Repository\BankImportRepository;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Records one written import of a pack, so that "--if-changed" can skip a pack whose input hash is unchanged.
 */
#[ORM\Entity(repositoryClass: BankImportRepository::class)]
#[ORM\Table(name: 'bank_import')]
#[ORM\Index(name: 'idx_bank_import_pack', columns: ['pack'])]
class BankImport
{
    private const int PACK_LENGTH = 30;

    private const int VERSION_LENGTH = 50;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: self::PACK_LENGTH, enumType: Pack::class)]
    private Pack $pack;

    #[ORM\Column(length: self::VERSION_LENGTH)]
    private string $version;

    #[ORM\Column(length: Question::HASH_LENGTH)]
    private string $filesHash;

    #[ORM\Column]
    private int $questionCount;

    #[ORM\Column]
    private int $insertedCount;

    #[ORM\Column]
    private int $updatedCount;

    #[ORM\Column]
    private int $retiredCount;

    #[ORM\Column]
    private int $revivedCount;

    #[ORM\Column]
    private DateTimeImmutable $importedAt;

    /**
     * Copies the pack, hash and counts of a finished import.
     *
     * @param ImportReport $report
     * @param DateTimeImmutable $importedAt
     */
    public function __construct(ImportReport $report, DateTimeImmutable $importedAt)
    {
        $this->pack = $report->pack;
        $this->version = $report->version;
        $this->filesHash = $report->filesHash;
        $this->questionCount = $report->questionCount;
        $this->insertedCount = $report->insertedCount;
        $this->updatedCount = $report->updatedCount;
        $this->retiredCount = $report->retiredCount;
        $this->revivedCount = $report->revivedCount;
        $this->importedAt = $importedAt;
    }

    /**
     * @return int|null
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * @return Pack
     */
    public function getPack(): Pack
    {
        return $this->pack;
    }

    /**
     * @return string
     */
    public function getVersion(): string
    {
        return $this->version;
    }

    /**
     * @return string
     */
    public function getFilesHash(): string
    {
        return $this->filesHash;
    }

    /**
     * @return int
     */
    public function getQuestionCount(): int
    {
        return $this->questionCount;
    }

    /**
     * @return int
     */
    public function getInsertedCount(): int
    {
        return $this->insertedCount;
    }

    /**
     * @return int
     */
    public function getUpdatedCount(): int
    {
        return $this->updatedCount;
    }

    /**
     * @return int
     */
    public function getRetiredCount(): int
    {
        return $this->retiredCount;
    }

    /**
     * @return int
     */
    public function getRevivedCount(): int
    {
        return $this->revivedCount;
    }

    /**
     * @return DateTimeImmutable
     */
    public function getImportedAt(): DateTimeImmutable
    {
        return $this->importedAt;
    }
}
