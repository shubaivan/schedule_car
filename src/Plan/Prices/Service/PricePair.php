<?php

namespace App\Plan\Prices\Service;

use App\Plan\Prices\Enum\MatchLevel;

/** Наша позиція і найдешевший відповідний варіант конкурента. */
final readonly class PricePair
{
    /** @param list<Offer> $candidates усі варіанти з тим самим ключем (зимовий бетон — кілька температур) */
    public function __construct(
        public Offer $offer,
        public MatchLevel $level,
        public array $candidates,
    ) {
    }

    /** Різниця «їхня ціна проти нашої», %: мінус — у них дешевше. */
    public function differencePercent(float $ours): ?float
    {
        return $ours > 0 ? round(($this->offer->price - $ours) / $ours * 100, 1) : null;
    }
}
