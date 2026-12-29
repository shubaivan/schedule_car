<?php

namespace App\Plan\Prices\Service;

use App\Plan\Prices\Entity\PriceMatchDecision;
use App\Plan\Prices\Entity\PriceSnapshot;
use App\Plan\Prices\Entity\PriceSource;
use App\Plan\Prices\Enum\SnapshotStatus;
use App\Plan\Prices\Repository\PriceSnapshotRepository;
use App\Plan\Prices\Repository\PriceSourceRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Таблиця «наша ціна ↔ ціни конкурентів» з останніх вдалих знімків і рішень економіста,
 * плюс «немає в нас» — позиції конкурентів без пари. Рахується на льоту: ~450 наших
 * позицій × кілька тисяч позицій конкурентів — мілісекунди, окремий перерахунок не потрібен.
 */
final readonly class PriceComparison
{
    /** На стільки відсотків і більше дешевше в них — рядок підсвічується. */
    public const float CHEAPER_THRESHOLD = -5.0;

    public function __construct(
        private OurPriceList $ours,
        private PriceSourceRepository $sources,
        private PriceSnapshotRepository $snapshots,
        private PriceMatcher $matcher,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @return array{
     *     configured: bool,
     *     ourDates: array<string, string>,
     *     sources: list<array<string, mixed>>,
     *     groups: list<string>,
     *     rows: list<array<string, mixed>>,
     *     missing: list<array<string, mixed>>,
     *     stats: array<string, array<string, int>>
     * }
     */
    public function build(): array
    {
        $ours = $this->ours->all();
        $rows = [];

        foreach ($ours as $our) {
            $rows[$our->key()] = ['key' => $our->key(), 'group' => $our->group, 'name' => $our->name, 'price' => $our->price, 'kind' => $our->kind, 'cells' => []];
        }

        $sources = [];
        $missing = [];
        $stats = [];

        foreach ($this->sources->all() as $source) {
            $code = $source->getCode();
            $snapshot = $this->snapshots->latestOk($source);
            $sources[] = $this->source($source, $snapshot);
            $stats[$code] = ['exact' => 0, 'base' => 0, 'approx' => 0, 'none' => 0, 'review' => 0, 'cheaper' => 0];

            if ($snapshot === null) {
                continue;
            }

            $offers = $this->snapshots->offers($snapshot);
            $pairs = $this->matcher->match($ours, $offers);
            $decisions = $this->decisions($source);
            $kept = [];

            foreach ($ours as $our) {
                $pair = $pairs[$our->key()] ?? null;

                if ($pair === null) {
                    ++$stats[$code]['none'];

                    continue;
                }

                $decision = $decisions[$our->key()] ?? null;
                $rejected = $decision !== null && $decision->rejected();
                $confirmed = $decision !== null && $decision->getCompetitorName() === $pair->offer->name;
                $diff = $rejected ? null : $pair->differencePercent($our->price);
                $review = ! $rejected && ! $confirmed && $pair->level->needsReview();

                $rows[$our->key()]['cells'][$code] = [
                    'name' => $pair->offer->name,
                    'price' => $pair->offer->price,
                    'diff' => $diff,
                    'level' => $pair->level->value,
                    'levelLabel' => $pair->level->label(),
                    'variants' => count($pair->candidates) - 1,
                    'url' => $pair->offer->url,
                    'review' => $review,
                    'confirmed' => $confirmed,
                    'rejected' => $rejected,
                ];

                if ($rejected) {
                    ++$stats[$code]['none'];

                    continue;
                }

                $kept[$our->key()] = $pair;
                ++$stats[$code][$pair->level->value];
                $stats[$code]['review'] += $review ? 1 : 0;
                $stats[$code]['cheaper'] += $diff !== null && $diff <= self::CHEAPER_THRESHOLD ? 1 : 0;
            }

            foreach ($this->matcher->unmatched($offers, $kept) as $offer) {
                $missing[] = [
                    'source' => $code,
                    'sourceTitle' => $source->getTitle(),
                    'category' => KovalskaCrawler::CATEGORIES[$offer->category] ?? $offer->category,
                    'name' => $offer->name,
                    'price' => $offer->price,
                    'unit' => $offer->unit,
                    'url' => $offer->url,
                ];
            }
        }

        return [
            'configured' => $this->ours->configured(),
            'ourDates' => $this->ours->dates(),
            'sources' => $sources,
            'groups' => array_values(array_unique(array_map(static fn (OurPrice $o) => $o->group, $ours))),
            'rows' => array_values($rows),
            'missing' => $missing,
            'stats' => $stats,
        ];
    }

    /** @return array<string, mixed> */
    private function source(PriceSource $source, ?PriceSnapshot $ok): array
    {
        $latest = $this->snapshots->latest($source);
        $failed = $latest !== null && $latest !== $ok && $latest->getStatus() === SnapshotStatus::Failed ? $latest : null;

        return [
            'code' => $source->getCode(),
            'title' => $source->getTitle(),
            'kind' => $source->getKind()->value,
            'url' => $source->getBaseUrl(),
            'snapshot' => $ok === null ? null : [
                'id' => $ok->getId(),
                'at' => ($ok->getFinishedAt() ?? $ok->getStartedAt())->format(DATE_ATOM),
                'items' => $ok->getItemsCount(),
                'fileName' => $ok->getFileName(),
                'note' => $ok->getNote(),
            ],
            'lastError' => $failed === null ? null : ['at' => $failed->getStartedAt()->format(DATE_ATOM), 'note' => $failed->getNote()],
        ];
    }

    /** @return array<string, PriceMatchDecision> */
    private function decisions(PriceSource $source): array
    {
        $out = [];

        foreach ($this->em->getRepository(PriceMatchDecision::class)->findBy(['source' => $source]) as $decision) {
            $out[$decision->getOurKey()] = $decision;
        }

        return $out;
    }
}
