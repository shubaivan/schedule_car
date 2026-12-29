<?php

namespace App\Tests\Plan\Prices;

use App\Plan\Prices\Service\PriceImportException;
use App\Plan\Prices\Service\PriceListParser;
use App\Plan\Prices\Service\SheetReader;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/** Прайс конкурента файлом: CSV у двох кодуваннях і XLSX з розділами між позиціями. */
class PriceImportTest extends TestCase
{
    public function testCsvInWindows1251WithSections(): void
    {
        $csv = (string) mb_convert_encoding("Прайс від 20.12.2026;;\nНайменування;Од.;Ціна без ПДВ, грн;Ціна з ПДВ, грн\nПлити перекриття;;;\nПК 90-15-8 плита перекриття;шт;22 774,00;27 328,80\nПК 90-12-8;шт;18210;21852\nЗа запитом;шт;;\n", 'Windows-1251', 'UTF-8');

        $offers = new PriceListParser()->parse(new SheetReader()->csv($csv));

        self::assertCount(2, $offers);
        self::assertSame('ПК 90-15-8 плита перекриття', $offers[0]->name);
        self::assertSame(27328.8, $offers[0]->price, 'стовпець «з ПДВ»');
        self::assertSame('Плити перекриття', $offers[0]->category, 'рядок-розділ');
        self::assertSame('шт', $offers[1]->unit);
    }

    public function testXlsxFirstSheet(): void
    {
        $path = $this->xlsx([['Назва', 'Категорія', 'Ціна'], ['ФБС 24.4.6-Т', 'Фундаментні блоки', '4800'], ['3 ПБ 34-4-п', 'Перемички', '1100.5']]);

        try {
            $offers = new PriceListParser()->parse(new SheetReader()->rows($path, 'ukfreewell-price.xlsx'));
        } finally {
            unlink($path);
        }

        self::assertCount(2, $offers);
        self::assertSame('ФБС 24.4.6-Т', $offers[0]->name);
        self::assertSame(4800.0, $offers[0]->price);
        self::assertSame('Перемички', $offers[1]->category);
        self::assertSame(1100.5, $offers[1]->price);
    }

    public function testRefusesFileWithoutHeaders(): void
    {
        $this->expectException(PriceImportException::class);
        new PriceListParser()->parse([['ПК 90-15-8', '27328'], ['ПК 90-12-8', '21852']]);
    }

    public function testRefusesOldXls(): void
    {
        $this->expectException(PriceImportException::class);
        $this->expectExceptionMessageIsOrContains('.xlsx');
        new SheetReader()->rows('/dev/null', 'price.xls');
    }

    /** @param list<list<string>> $rows */
    private function xlsx(array $rows): string
    {
        $strings = [];
        $sheet = '';

        foreach ($rows as $r => $row) {
            $sheet .= sprintf('<row r="%d">', $r + 1);

            foreach ($row as $c => $value) {
                $ref = chr(65 + $c) . ($r + 1);

                if (is_numeric($value)) {
                    $sheet .= sprintf('<c r="%s"><v>%s</v></c>', $ref, $value);
                } else {
                    $strings[] = $value;
                    $sheet .= sprintf('<c r="%s" t="s"><v>%d</v></c>', $ref, count($strings) - 1);
                }
            }

            $sheet .= '</row>';
        }

        $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $path = (string) tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('xl/workbook.xml', sprintf('<workbook xmlns="%s" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Прайс" sheetId="1" r:id="rId1"/></sheets></workbook>', $ns));
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        $zip->addFromString('xl/sharedStrings.xml', sprintf('<sst xmlns="%s">%s</sst>', $ns, implode('', array_map(static fn (string $s) => '<si><t>' . htmlspecialchars($s) . '</t></si>', $strings))));
        $zip->addFromString('xl/worksheets/sheet1.xml', sprintf('<worksheet xmlns="%s"><sheetData>%s</sheetData></worksheet>', $ns, $sheet));
        $zip->close();

        return $path;
    }
}
