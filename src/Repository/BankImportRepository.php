<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\BankImport;
use App\Enum\Pack;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

/**
 * Loads BankImport rows.
 *
 * @extends ServiceEntityRepository<BankImport>
 */
final class BankImportRepository extends ServiceEntityRepository
{
    /**
     * Binds the repository to its entity.
     *
     * @param ManagerRegistry $registry
     */
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BankImport::class);
    }

    /**
     * Returns the newest written import of the pack, or null before the first one.
     *
     * @param Pack $pack
     *
     * @return BankImport|null
     */
    public function findLatest(Pack $pack): ?BankImport
    {
        // @phpstan-ignore argument.type (phpstan-doctrine's repository stub predates SortDirection, which the ORM's findBy/findOneBy accept)
        return $this->findOneBy(['pack' => $pack], ['id' => SortDirection::Descending]);
    }
}
