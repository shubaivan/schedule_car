<?php

namespace App\Plan\Prices\Service;

/**
 * CSV для Excel: «;», UTF-8 з BOM, десяткова кома — відкривається подвійним кліком
 * в українській локалі без майстра імпорту.
 */
final class PricesCsv
{
    /**
     * @param list<array<string, mixed>> $rows рядки PriceComparison::build()
     * @param list<array<string, mixed>> $sources
     */
    public function comparison(array $rows, array $sources): string
    {
        $head = ['Група', 'Назва', 'Наша ціна'];

        foreach ($sources as $source) {
            $title = (string) $source['title'];
            array_push($head, $title . ': позиція', $title . ': ціна', $title . ': різниця %', $title . ': збіг');
        }

        $lines = [$head];

        foreach ($rows as $row) {
            $line = [(string) $row['group'], (string) $row['name'], self::number((float) $row['price'])];

            foreach ($sources as $source) {
                /** @var array<string, mixed>|null $cell */
                $cell = $row['cells'][$source['code']] ?? null;

                if ($cell === null || $cell['rejected']) {
                    array_push($line, '', '', '', $cell === null ? '' : 'не порівнюється');

                    continue;
                }

                array_push(
                    $line,
                    (string) $cell['name'] . ($cell['variants'] > 0 ? sprintf(' (+%d вар.)', $cell['variants']) : ''),
                    self::number((float) $cell['price']),
                    $cell['diff'] === null ? '' : self::number((float) $cell['diff']),
                    $cell['confirmed'] ? 'підтверджено' : (string) $cell['levelLabel'] . ($cell['review'] ? ', перевірити' : ''),
                );
            }

            $lines[] = $line;
        }

        return self::write($lines);
    }

    /** @param list<array<string, mixed>> $missing */
    public function missing(array $missing): string
    {
        $lines = [['Конкурент', 'Категорія', 'Назва', 'Ціна', 'Од.', 'Посилання']];

        foreach ($missing as $m) {
            $lines[] = [(string) $m['sourceTitle'], (string) $m['category'], (string) $m['name'], self::number((float) $m['price']), (string) $m['unit'], (string) ($m['url'] ?? '')];
        }

        return self::write($lines);
    }

    private static function number(float $value): string
    {
        return str_replace('.', ',', rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.'));
    }

    /** @param list<list<string>> $lines */
    private static function write(array $lines): string
    {
        $out = fopen('php://temp', 'r+');

        if ($out === false) {
            return '';
        }

        foreach ($lines as $line) {
            // Клітинка з «=», «+», «-», «@» — для Excel формула: екрануємо (назви з чужих сайтів).
            fputcsv($out, array_map(static fn (string $v) => preg_match('/^[=+\-@]/', $v) === 1 && ! is_numeric(str_replace(',', '.', $v)) ? "'" . $v : $v, $line), ';', '"', '');
        }

        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return "\xEF\xBB\xBF" . $csv;
    }
}
