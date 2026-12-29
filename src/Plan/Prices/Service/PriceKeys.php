<?php

namespace App\Plan\Prices\Service;

/**
 * Ключі зіставлення назв: наша позиція ↔ позиція конкурента.
 *
 * - ЗБВ — за маркою: латинські двійники → кирилиця, кома → крапка, без описових слів
 *   і дужок, розділювач між цифрами й літерами. `full` — уся марка, `base` — без
 *   літерного хвоста (`ПК 90-10-8АТVт` → `ПК-90-10-8`): той самий розмір і навантаження,
 *   але армування може відрізнятися — такий збіг підтверджує економіст.
 * - Бетон — клас В, рухливість Р, вид (ДЗ, топінг, БХД, фібро, дорожній, Air), F, W.
 * - Розчин — тип (РЦ, РК, РЦГ) і марка М.
 */
final class PriceKeys
{
    private const array HOMOGLYPHS = [
        'A' => 'А', 'B' => 'В', 'C' => 'С', 'E' => 'Е', 'H' => 'Н', 'K' => 'К', 'M' => 'М', 'O' => 'О', 'P' => 'Р',
        'T' => 'Т', 'X' => 'Х', 'I' => 'І', 'a' => 'а', 'c' => 'с', 'e' => 'е', 'o' => 'о', 'p' => 'р', 'x' => 'х', 'i' => 'і',
    ];

    private const array CONCRETE_KINDS = [
        'ДЗ' => 'ДЗ|ДРІБНОЗЕРН',
        'Т' => '\bТ\b|ТОПІНГ',
        'Б' => 'БХД',
        'Ф' => 'ФІБРО',
        'Д' => 'ДОРОЖН|Д\.Б',
        'A' => 'АІR|AIR',
    ];

    /** @return array{string, string} [full, base] */
    public static function code(string $name): array
    {
        $n = (string) preg_replace('/\([^)]*\)/u', ' ', $name);
        // Описові слова («плита», «перетинка брускова») — три й більше малих кириличних літер поспіль.
        $n = (string) preg_replace("/(*UCP)\\b[А-ЯІЇЄҐA-Za-zа-яіїєґʼ']*[а-яіїєґ]{3,}[а-яіїєґʼ']*\\b/u", ' ', $n);
        $n = str_replace(',', '.', mb_strtoupper(strtr($n, self::HOMOGLYPHS)));
        $n = (string) preg_replace('/(?<=\d)(?=[А-ЯІЇЄҐA-Z])|(?<=[А-ЯІЇЄҐA-Z])(?=\d)/u', '-', $n);
        $full = trim((string) preg_replace('/[\s.\-\/]+/u', '-', $n), '-');

        $base = $full;

        do {
            $previous = $base;
            $base = (string) preg_replace('/-[А-ЯІЇЄҐA-Z]+$/u', '', $base);
        } while ($base !== $previous);

        return [$full, $base];
    }

    /**
     * Бетон: [клас, рухливість, вид, F, W] або null (не бетон чи клас за С../.. — інша нотація).
     *
     * @return list<string>|null
     */
    public static function concrete(string $name): ?array
    {
        $n = self::upper($name);

        if (preg_match('/В\s?(\d+(?:\.\d)?)/u', $n, $class) !== 1 ||
            preg_match('/(*UCP)\bР\s?(\d)/u', $n, $mobility) !== 1 ||
            preg_match('/С\d+\/\d+/u', $n) === 1) {
            return null;
        }

        $kind = '';

        foreach (self::CONCRETE_KINDS as $code => $pattern) {
            if (preg_match('/(*UCP)' . $pattern . '/u', $n) === 1) {
                $kind .= $code;
            }
        }

        $f = preg_match('/F\s?(\d+)/u', $name, $fm) === 1 ? $fm[1] : '';
        $w = preg_match('/W\s?(\d+)/u', $name, $wm) === 1 ? $wm[1] : '';

        return ['B' . $class[1], 'P' . $mobility[1], $kind, 'F' . $f, 'W' . $w];
    }

    /** @return list<string>|null [тип, марка] */
    public static function mortar(string $name): ?array
    {
        if (preg_match('/(*UCP)\b(РЦГ|РЦ|РК)\s?М\s?(\d+)/u', self::upper($name), $m) !== 1) {
            return null;
        }

        return [$m[1], 'M' . $m[2]];
    }

    public static function isWinter(string $name): bool
    {
        return str_contains(mb_strtolower($name), 'зимов');
    }

    /** Позиція конкурента — бетон (за категорією чи назвою). */
    public static function looksLikeConcrete(string $name, string $category): bool
    {
        $low = mb_strtolower($name);

        return $category === 'ready-mix-concrete' ||
            str_starts_with($low, 'бетон') || str_starts_with($low, 'літній бетон') || str_starts_with($low, 'зимовий бетон') ||
            str_contains($name, 'БСГ');
    }

    public static function looksLikeMortar(string $name, string $category): bool
    {
        return $category === 'building-mortar' || str_starts_with(mb_strtolower($name), 'розчин');
    }

    private static function upper(string $name): string
    {
        return str_replace(',', '.', mb_strtoupper(strtr($name, self::HOMOGLYPHS)));
    }
}
