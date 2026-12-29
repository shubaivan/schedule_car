<?php

namespace App\Plan\Prices\Service;

/**
 * Прайс конкурента з таблиці: знаходить рядок заголовків (назва + ціна, за бажанням
 * категорія й одиниця) серед перших рядків. Рядок з однією клітинкою тексту між
 * позиціями — назва розділу («Плити перекриття»), вона йде в категорію наступних позицій.
 * Кілька стовпців цін — береться «з ПДВ», якщо такий є, інакше перший.
 */
final class PriceListParser
{
    private const int HEADER_SEARCH_ROWS = 20;
    private const string NAME = '/назв|найменув|номенклат|товар|продукц|виріб|позиці|марка|name/ui';
    private const string PRICE = '/ціна|ціни|вартіст|price|грн/ui';
    private const string CATEGORY = '/категор|груп|розділ|category/ui';
    private const string UNIT = '/^од|одиниц|unit/ui';

    /**
     * @param list<list<string>> $rows
     *
     * @return list<Offer>
     */
    public function parse(array $rows): array
    {
        [$headerAt, $columns] = $this->header($rows);

        if ($headerAt === null) {
            throw new PriceImportException('Не знайшов заголовків: у першому рядку таблиці мають бути стовпці «Назва» і «Ціна».');
        }

        $offers = [];
        $section = '';

        foreach (array_slice($rows, $headerAt + 1) as $row) {
            $filled = array_values(array_filter($row, static fn (string $v) => $v !== ''));
            $name = trim($row[$columns['name']] ?? '');
            $price = self::price($row[$columns['price']] ?? '');

            if (count($filled) === 1 && $price === null) {
                $section = trim($filled[0]);

                continue;
            }

            if ($name === '' || $price === null || $price <= 0) {
                continue;
            }

            $category = $columns['category'] !== null ? trim($row[$columns['category']] ?? '') : '';
            $unit = $columns['unit'] !== null ? trim($row[$columns['unit']] ?? '') : '';
            $offers[] = new Offer($name, $price, $category !== '' ? $category : $section, $unit);
        }

        if ($offers === []) {
            throw new PriceImportException('У файлі не знайшлося жодної позиції з ціною.');
        }

        return $offers;
    }

    /**
     * @param list<list<string>> $rows
     *
     * @return array{?int, array{name: int, price: int, category: ?int, unit: ?int}}
     */
    private function header(array $rows): array
    {
        foreach (array_slice($rows, 0, self::HEADER_SEARCH_ROWS) as $i => $row) {
            $name = $price = $category = $unit = null;

            foreach ($row as $col => $cell) {
                $cell = trim($cell);

                if ($cell === '') {
                    continue;
                }

                if ($price === null && preg_match(self::PRICE, $cell) === 1 && self::price($cell) === null) {
                    $price = $col;
                } elseif ($price !== null && preg_match('/з\s*пдв/ui', $cell) === 1 && preg_match('/без/ui', $cell) !== 1 && preg_match(self::PRICE, $cell) === 1) {
                    $price = $col;
                } elseif ($name === null && preg_match(self::NAME, $cell) === 1) {
                    $name = $col;
                } elseif ($category === null && preg_match(self::CATEGORY, $cell) === 1) {
                    $category = $col;
                } elseif ($unit === null && preg_match(self::UNIT, $cell) === 1) {
                    $unit = $col;
                }
            }

            if ($name !== null && $price !== null) {
                return [$i, ['name' => $name, 'price' => $price, 'category' => $category, 'unit' => $unit]];
            }
        }

        return [null, ['name' => 0, 'price' => 0, 'category' => null, 'unit' => null]];
    }

    /** «2 883,00 грн» → 2883.0; не число — null. */
    private static function price(string $raw): ?float
    {
        $clean = (string) preg_replace('/[\s\x{00A0}\x{202F}]|грн\.?|₴|uah/ui', '', $raw);

        if (preg_match('/^\d+(?:[.,]\d+)?$/', $clean) !== 1) {
            return null;
        }

        return (float) str_replace(',', '.', $clean);
    }
}
