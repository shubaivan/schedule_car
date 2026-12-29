<?php

namespace App\Plan\Prices\Service;

use App\Plan\Prices\Enum\MatchLevel;

/**
 * Зіставляє наш прайс з позиціями одного конкурента (PriceKeys).
 *
 * ЗБВ: спершу повна марка, далі марка без літерного хвоста. Бетон: точний ключ з тим
 * самим сезоном, далі приблизний (без F і W). Розчин — завжди приблизно. Кілька
 * кандидатів — береться найдешевший, решта — «+N вар.».
 */
final class PriceMatcher
{
    /**
     * @param list<OurPrice> $ours
     * @param list<Offer> $offers
     *
     * @return array<string, PricePair> ключ нашої позиції => пара
     */
    public function match(array $ours, array $offers): array
    {
        $index = $this->index($offers);
        $pairs = [];

        foreach ($ours as $our) {
            $pair = $this->find($index, $our);

            if ($pair !== null) {
                $pairs[$our->key()] = $pair;
            }
        }

        return $pairs;
    }

    /**
     * Позиції конкурента, яких немає в жодній парі, — «немає в нас».
     *
     * @param list<Offer> $offers
     * @param array<string, PricePair> $pairs
     *
     * @return list<Offer>
     */
    public function unmatched(array $offers, array $pairs): array
    {
        $used = [];

        foreach ($pairs as $pair) {
            foreach ($pair->candidates as $candidate) {
                $used[$candidate->id()] = true;
            }
        }

        return array_values(array_filter($offers, static fn (Offer $o) => $o->price > 0 && ! isset($used[$o->id()])));
    }

    /**
     * @param list<Offer> $offers
     *
     * @return array<string, list<array{Offer, MatchLevel}>>
     */
    private function index(array $offers): array
    {
        $index = [];

        foreach ($offers as $offer) {
            if ($offer->price <= 0) {
                continue;
            }

            $season = PriceKeys::isWinter($offer->name) ? 'зима' : 'літо';

            if (PriceKeys::looksLikeConcrete($offer->name, $offer->category)) {
                $key = PriceKeys::concrete($offer->name);

                if ($key !== null) {
                    $index[self::key('beton', $season, ...$key)][] = [$offer, MatchLevel::Exact];
                    $index[self::key('beton~', $season, ...array_slice($key, 0, 3))][] = [$offer, MatchLevel::Approx];
                }

                continue;
            }

            if (PriceKeys::looksLikeMortar($offer->name, $offer->category)) {
                $key = PriceKeys::mortar($offer->name);

                if ($key !== null) {
                    $index[self::key('mortar', $season, ...$key)][] = [$offer, MatchLevel::Approx];
                }

                continue;
            }

            [$full, $base] = PriceKeys::code($offer->name);
            $index[self::key('full', $full)][] = [$offer, MatchLevel::Exact];
            $index[self::key('base', $base)][] = [$offer, MatchLevel::Base];
        }

        return $index;
    }

    /** @param array<string, list<array{Offer, MatchLevel}>> $index */
    private function find(array $index, OurPrice $our): ?PricePair
    {
        $season = $our->season ?? 'літо';

        $candidates = match ($our->kind) {
            OurPrice::CONCRETE => ($key = PriceKeys::concrete($our->name)) === null ? [] :
                ($index[self::key('beton', $season, ...$key)] ?? $index[self::key('beton~', $season, ...array_slice($key, 0, 3))] ?? []),
            OurPrice::MORTAR => ($key = PriceKeys::mortar($our->name)) === null ? [] : ($index[self::key('mortar', $season, ...$key)] ?? []),
            default => $index[self::key('full', PriceKeys::code($our->name)[0])] ?? $index[self::key('base', PriceKeys::code($our->name)[1])] ?? [],
        };

        if ($candidates === []) {
            return null;
        }

        usort($candidates, static fn (array $a, array $b) => $a[0]->price <=> $b[0]->price);

        return new PricePair($candidates[0][0], $candidates[0][1], array_map(static fn (array $c) => $c[0], $candidates));
    }

    private static function key(string ...$parts): string
    {
        return implode("\x1f", $parts);
    }
}
