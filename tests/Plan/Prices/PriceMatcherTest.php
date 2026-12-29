<?php

namespace App\Tests\Plan\Prices;

use App\Plan\Prices\Enum\MatchLevel;
use App\Plan\Prices\Service\Offer;
use App\Plan\Prices\Service\OurPrice;
use App\Plan\Prices\Service\PriceMatcher;
use PHPUnit\Framework\TestCase;

class PriceMatcherTest extends TestCase
{
    public function testPairsMissingAndCheapestVariant(): void
    {
        $ours = [
            $slab = new OurPrice('Плити перекриття', 'ПК 90-10-8АТVт', 24650.0, OurPrice::ZBV),
            $lintel = new OurPrice('Перетинки брускові', '3 ПБ 34-4п', 1200.0, OurPrice::ZBV),
            $summer = new OurPrice('Бетон (літо)', 'БСГ В25 (М350) Р3 F150 W6', 4000.0, OurPrice::CONCRETE, 'літо'),
            $winter = new OurPrice('Бетон (зима)', 'БСГ В25 (М350) Р3 F150 W6', 4200.0, OurPrice::CONCRETE, 'зима'),
            $mortar = new OurPrice('Розчин (літо)', 'РЦ М100 П8', 3550.0, OurPrice::MORTAR, 'літо'),
            $alone = new OurPrice('Інші вироби', 'Стійка СВ-1', 500.0, OurPrice::ZBV),
        ];
        $offers = [
            new Offer('ПК 90-10-8', 24171.0, 'multi-hollow-serial', 'шт', 'https://k/pk'),
            new Offer('3 ПБ 34-4-п', 1150.0, 'jumpers-bar', 'шт', 'https://k/pb'),
            new Offer('Бетон БСГ В25 Р3 F200 W6', 4400.0, 'ready-mix-concrete', 'м³', 'https://k/b1'),
            new Offer('Зимовий бетон БСГ В25 Р3 F150 W6 (М 5)', 4700.0, 'ready-mix-concrete', 'м³', 'https://k/w5'),
            new Offer('Зимовий бетон БСГ В25 Р3 F150 W6 (М10,15)', 4900.0, 'ready-mix-concrete', 'м³', 'https://k/w10'),
            new Offer('Розчин РЦ М100 П12', 4000.0, 'building-mortar', 'м³', 'https://k/r'),
            new Offer('ПБ 60.12-8', 15000.0, 'deckless-molding-plates', 'шт', 'https://k/pb60'),
            new Offer('Безкоштовна консультація', 0.0, 'other', '', null),
        ];

        $matcher = new PriceMatcher();
        $pairs = $matcher->match($ours, $offers);

        self::assertSame(MatchLevel::Base, $pairs[$slab->key()]->level, 'хвіст АТVт — збіг за маркою, на перевірку');
        self::assertSame(-1.9, $pairs[$slab->key()]->differencePercent($slab->price));
        self::assertSame(MatchLevel::Exact, $pairs[$lintel->key()]->level);
        self::assertSame(MatchLevel::Approx, $pairs[$summer->key()]->level, 'інший F — приблизно');
        self::assertSame('Зимовий бетон БСГ В25 Р3 F150 W6 (М 5)', $pairs[$winter->key()]->offer->name, 'найдешевший температурний варіант');
        self::assertCount(2, $pairs[$winter->key()]->candidates);
        self::assertSame(MatchLevel::Exact, $pairs[$winter->key()]->level);
        self::assertSame(MatchLevel::Approx, $pairs[$mortar->key()]->level);
        self::assertArrayNotHasKey($alone->key(), $pairs);

        self::assertSame(['ПБ 60.12-8'], array_map(static fn (Offer $o) => $o->name, $matcher->unmatched($offers, $pairs)), 'немає в нас; нульова ціна не рахується');
    }
}
