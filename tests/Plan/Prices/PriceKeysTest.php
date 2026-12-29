<?php

namespace App\Tests\Plan\Prices;

use App\Plan\Prices\Service\PriceKeys;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Кейси з прототипу 28.12: як марки й класи бетону зводяться до ключів. */
class PriceKeysTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function codes(): iterable
    {
        yield 'хвіст АТVт — base без хвоста' => ['ПК 90-10-8АТVт', 'ПК-90-10-8-АТVТ', 'ПК-90-10-8'];
        yield 'описове слово й латинські двійники' => ['ПK 90-15-8 плита перекриття', 'ПК-90-15-8', 'ПК-90-15-8'];
        yield 'перетинка: дефіс перед літерою' => ['3 ПБ 34-4п', '3-ПБ-34-4-П', '3-ПБ-34-4'];
        yield 'перетинка: інший запис тієї ж марки' => ['3 ПБ 34-4-п', '3-ПБ-34-4-П', '3-ПБ-34-4'];
        yield 'ФБС з крапками й хвостом УВБ' => ['ФБС 24.4.6-Т УВБ', 'ФБС-24-4-6-Т-УВБ', 'ФБС-24-4-6'];
        yield 'кома як крапка, дужки відкинуто' => ['ФБС 24,4,6-т (важкий)', 'ФБС-24-4-6-Т', 'ФБС-24-4-6'];
        yield 'склеєна марка' => ['6ПБ 35-37', '6-ПБ-35-37', '6-ПБ-35-37'];
    }

    #[DataProvider('codes')]
    public function testCode(string $name, string $full, string $base): void
    {
        self::assertSame([$full, $base], PriceKeys::code($name));
    }

    public function testConcrete(): void
    {
        self::assertSame(['B7.5', 'P1', '', 'F50', 'W'], PriceKeys::concrete('БСГ В7,5 (М100) Р1 F50'));
        self::assertSame(['B25', 'P3', '', 'F150', 'W6'], PriceKeys::concrete('Бетон БСГ B25 P3 F150 W6'), 'латинські B і P');
        self::assertSame(['B30', 'P4', 'ДЗ', 'F200', 'W6'], PriceKeys::concrete('Зимовий дрібнозернистий бетон БСГ В30 Р4 F200 W6 ДЗ'));
        self::assertSame('A', PriceKeys::concrete('Бетон БСГ В25 Р3 F200 W6 Air')[2] ?? null, 'повітровтягнутий — окремий вид');
        self::assertNull(PriceKeys::concrete('Зимовий бетон БСГ С32/40 Р5 F200 W6'), 'клас С../.. — інша нотація, не зводимо');
        self::assertNull(PriceKeys::concrete('Пісок митий'));
    }

    public function testMortarAndSeason(): void
    {
        self::assertSame(['РЦ', 'M100'], PriceKeys::mortar('РЦ М100 П8'));
        self::assertSame(['РЦГ', 'M150'], PriceKeys::mortar('Розчин РЦГ М150 Ж3'));
        self::assertNull(PriceKeys::mortar('Розчин кладковий'));
        self::assertTrue(PriceKeys::isWinter('Зимовий бетон БСГ В25'));
        self::assertFalse(PriceKeys::isWinter('Бетон БСГ В25'));
    }
}
