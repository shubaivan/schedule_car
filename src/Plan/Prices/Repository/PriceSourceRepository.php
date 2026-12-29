<?php

namespace App\Plan\Prices\Repository;

use App\Plan\Prices\Entity\PriceSource;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<PriceSource> */
final class PriceSourceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PriceSource::class);
    }

    /** @return list<PriceSource> */
    public function all(): array
    {
        return $this->findBy([], ['id' => 'ASC']);
    }

    public function byCode(string $code): ?PriceSource
    {
        return $this->findOneBy(['code' => $code]);
    }
}
