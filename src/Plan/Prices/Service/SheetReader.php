<?php

namespace App\Plan\Prices\Service;

use DOMDocument;
use DOMElement;
use DOMXPath;
use ZipArchive;

/**
 * Рядки першого аркуша прайсу: CSV (UTF-8 або Windows-1251, «;» чи «,») або XLSX.
 * XLSX читаємо як архів OOXML (спільні рядки + аркуш) — як SheetFit у задачах.
 */
final class SheetReader
{
    private const string NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const string NS_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const int MAX_XML_BYTES = 30_000_000;

    /** @return list<list<string>> */
    public function rows(string $path, string $originalName): array
    {
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        return match ($extension) {
            'xlsx' => $this->xlsx($path),
            'csv', 'txt' => $this->csv((string) file_get_contents($path)),
            default => throw new PriceImportException('Потрібен файл .xlsx або .csv (старий .xls збережіть як .xlsx).'),
        };
    }

    /** @return list<list<string>> */
    public function csv(string $content): array
    {
        $content = (string) preg_replace('/^\xEF\xBB\xBF/', '', $content);

        if (! mb_check_encoding($content, 'UTF-8')) {
            $content = (string) mb_convert_encoding($content, 'UTF-8', 'Windows-1251');
        }

        $lines = preg_split('/\R/u', $content) ?: [];
        $sample = implode("\n", array_slice($lines, 0, 5));
        $delimiter = substr_count($sample, ';') >= substr_count($sample, ',') ? ';' : ',';
        $rows = [];

        foreach ($lines as $line) {
            if (trim($line) !== '') {
                $rows[] = array_map(static fn (?string $v) => trim((string) $v), str_getcsv($line, $delimiter, '"', ''));
            }
        }

        return $rows;
    }

    /** @return list<list<string>> */
    private function xlsx(string $path): array
    {
        $zip = new ZipArchive();

        if ($zip->open($path) !== true) {
            throw new PriceImportException('Файл не схожий на .xlsx — збережіть його в Excel ще раз.');
        }

        try {
            $strings = $this->sharedStrings($zip);
            $sheet = $this->firstSheet($zip);
            $xml = $sheet === null ? false : $zip->getFromName($sheet);

            if (! is_string($xml) || strlen($xml) > self::MAX_XML_BYTES) {
                throw new PriceImportException('У файлі не знайдено аркуша з даними.');
            }

            return $this->sheetRows($xml, $strings);
        } finally {
            $zip->close();
        }
    }

    /** @return list<string> */
    private function sharedStrings(ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/sharedStrings.xml');

        if (! is_string($xml) || $xml === '') {
            return [];
        }

        $xpath = $this->xpath($xml);
        $out = [];

        foreach ($xpath->query('/m:sst/m:si') ?: [] as $si) {
            $out[] = implode('', array_map(static fn ($t) => $t->textContent, iterator_to_array($xpath->query('.//m:t', $si) ?: [])));
        }

        return $out;
    }

    /** Перший аркуш за порядком у книзі (workbook.xml + звʼязки), а не за назвою файла. */
    private function firstSheet(ZipArchive $zip): ?string
    {
        $workbook = $zip->getFromName('xl/workbook.xml');
        $rels = $zip->getFromName('xl/_rels/workbook.xml.rels');

        if (is_string($workbook) && is_string($rels)) {
            $sheet = $this->xpath($workbook)->query('/m:workbook/m:sheets/m:sheet')?->item(0);
            $id = $sheet instanceof DOMElement ? $sheet->getAttributeNS(self::NS_REL, 'id') : '';
            $relations = new DOMDocument();

            if ($id !== '' && $relations->loadXML($rels, LIBXML_NONET) !== false) {
                foreach ($relations->getElementsByTagName('Relationship') as $rel) {
                    if ($rel->getAttribute('Id') === $id) {
                        $target = ltrim($rel->getAttribute('Target'), '/');

                        return str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
                    }
                }
            }
        }

        return $zip->locateName('xl/worksheets/sheet1.xml') !== false ? 'xl/worksheets/sheet1.xml' : null;
    }

    /**
     * @param list<string> $strings
     *
     * @return list<list<string>>
     */
    private function sheetRows(string $xml, array $strings): array
    {
        $xpath = $this->xpath($xml);
        $rows = [];

        foreach ($xpath->query('/m:worksheet/m:sheetData/m:row') ?: [] as $row) {
            $cells = [];

            foreach ($xpath->query('m:c', $row) ?: [] as $cell) {
                if (! $cell instanceof DOMElement) {
                    continue;
                }

                $index = self::column($cell->getAttribute('r'));
                $type = $cell->getAttribute('t');
                $value = match ($type) {
                    's' => $strings[(int) $xpath->evaluate('string(m:v)', $cell)] ?? '',
                    'inlineStr' => (string) $xpath->evaluate('string(m:is)', $cell),
                    default => (string) $xpath->evaluate('string(m:v)', $cell),
                };
                $cells[$index ?? count($cells)] = trim($value);
            }

            if ($cells === [] || implode('', $cells) === '') {
                continue;
            }

            $line = array_fill(0, max(array_keys($cells)) + 1, '');

            foreach ($cells as $i => $v) {
                $line[$i] = $v;
            }

            $rows[] = $line;
        }

        return $rows;
    }

    /** «C12» → 2. */
    private static function column(string $ref): ?int
    {
        if (preg_match('/^([A-Z]+)\d*$/', $ref, $m) !== 1) {
            return null;
        }

        $n = 0;

        foreach (str_split($m[1]) as $letter) {
            $n = $n * 26 + (ord($letter[0]) - 64);
        }

        return $n - 1;
    }

    private function xpath(string $xml): DOMXPath
    {
        $doc = new DOMDocument();

        if ($doc->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT) === false) {
            throw new PriceImportException('Файл пошкоджений: не вдалося прочитати таблицю.');
        }

        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('m', self::NS);

        return $xpath;
    }
}
