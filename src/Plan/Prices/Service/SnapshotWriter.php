<?php

namespace App\Plan\Prices\Service;

use App\Entity\TelegramUser;
use App\Plan\Prices\Entity\CompetitorPrice;
use App\Plan\Prices\Entity\PriceSnapshot;
use App\Plan\Prices\Entity\PriceSource;
use App\Plan\Prices\Enum\SnapshotStatus;
use Doctrine\ORM\EntityManagerInterface;

/** Записує знімок цін джерела: позиції й підсумок (готово / помилка з поясненням). */
final readonly class SnapshotWriter
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** @param list<Offer> $offers */
    public function store(PriceSource $source, array $offers, ?string $note = null, ?string $fileName = null, ?TelegramUser $by = null): PriceSnapshot
    {
        $snapshot = new PriceSnapshot($source, $fileName, $by);

        foreach ($offers as $offer) {
            $snapshot->add(CompetitorPrice::from($snapshot, $offer));
        }

        $snapshot->finish(SnapshotStatus::Ok, $note);
        $this->em->persist($snapshot);
        $this->em->flush();

        return $snapshot;
    }

    public function failed(PriceSource $source, string $error, ?string $fileName = null, ?TelegramUser $by = null): PriceSnapshot
    {
        $snapshot = new PriceSnapshot($source, $fileName, $by);
        $snapshot->finish(SnapshotStatus::Failed, $error);
        $this->em->persist($snapshot);
        $this->em->flush();

        return $snapshot;
    }
}
