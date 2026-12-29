<?php

namespace App\Plan\Prices\Repository;

use App\Plan\Prices\Entity\CompetitorPrice;
use App\Plan\Prices\Entity\PriceSnapshot;
use App\Plan\Prices\Entity\PriceSource;
use App\Plan\Prices\Enum\SnapshotStatus;
use App\Plan\Prices\Service\Offer;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

/** @extends ServiceEntityRepository<PriceSnapshot> */
final class PriceSnapshotRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PriceSnapshot::class);
    }

    /** Останній вдалий знімок — з нього таблиця; невдалий збір не затирає попередні ціни. */
    public function latestOk(PriceSource $source): ?PriceSnapshot
    {
        return $this->findOneBy(['source' => $source, 'status' => SnapshotStatus::Ok], ['startedAt' => 'DESC', 'id' => 'DESC']);
    }

    public function latest(PriceSource $source): ?PriceSnapshot
    {
        return $this->findOneBy(['source' => $source], ['startedAt' => 'DESC', 'id' => 'DESC']);
    }

    /** @return list<PriceSnapshot> */
    public function recent(int $limit = 20): array
    {
        return $this->findBy([], ['startedAt' => 'DESC', 'id' => 'DESC'], $limit);
    }

    /** @return list<Offer> */
    public function offers(PriceSnapshot $snapshot): array
    {
        /** @var list<CompetitorPrice> $items */
        $items = $this->getEntityManager()->getRepository(CompetitorPrice::class)
            ->createQueryBuilder('i')
            ->where('i.snapshot = :snapshot')
            ->setParameter('snapshot', $snapshot)
            ->orderBy('i.id', SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return array_map(static fn (CompetitorPrice $i) => $i->toOffer(), $items);
    }
}
