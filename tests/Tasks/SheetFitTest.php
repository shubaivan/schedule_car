<?php

namespace App\Tests\Tasks;

use App\Tasks\Service\SheetFit;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/** Excel у превʼю «по ширині на сторінку» (Олександр 26.11: широка таблиця різалась на 5 сторінок). */
class SheetFitTest extends TestCase
{
    private const string HEAD = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">';

    public function testWideSheetWithoutPrintSettingsFitsToWidthInLandscape(): void
    {
        $xml = self::HEAD . '<dimension ref="E4:AE22"/><sheetData/>'
            . '<pageMargins left="0.7" right="0.7" top="0.75" bottom="0.75" header="0.3" footer="0.3"/>'
            . '<pageSetup paperSize="9" orientation="portrait" r:id="rId1"/><colBreaks count="1"><brk id="10" max="1048575" man="1"/></colBreaks></worksheet>';
        $out = SheetFit::fitSheet($xml) ?? self::fail('not parsed');

        self::assertStringContainsString('<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr><dimension', $out);
        self::assertMatchesRegularExpression('/<pageSetup [^>]*fitToWidth="1"[^>]*fitToHeight="0"[^>]*orientation="landscape"|<pageSetup [^>]*orientation="landscape"[^>]*fitToWidth="1"/', $out);
        self::assertStringContainsString('r:id="rId1"', $out);
        self::assertStringNotContainsString('colBreaks', $out);
    }

    public function testExistingSheetPrKeepsSchemaOrderAndNarrowSheetStaysPortrait(): void
    {
        $xml = self::HEAD . '<sheetPr><tabColor rgb="FFFF0000"/><outlinePr summaryBelow="0"/></sheetPr>'
            . '<dimension ref="A1:C40"/><sheetData/><pageMargins left="0.7" right="0.7" top="0.75" bottom="0.75" header="0.3" footer="0.3"/>'
            . '<headerFooter/></worksheet>';
        $out = SheetFit::fitSheet($xml) ?? self::fail('not parsed');

        self::assertStringContainsString('<sheetPr><tabColor rgb="FFFF0000"/><outlinePr summaryBelow="0"/><pageSetUpPr fitToPage="1"/></sheetPr>', $out);
        // pageSetup з'являється після pageMargins і перед headerFooter (порядок схеми).
        self::assertMatchesRegularExpression('#<pageMargins[^>]*/><pageSetup fitToWidth="1" fitToHeight="0"/><headerFooter/>#', $out);
        self::assertStringNotContainsString('landscape', $out);
    }

    public function testExistingPageSetUpPrIsReused(): void
    {
        $xml = self::HEAD . '<sheetPr><pageSetUpPr autoPageBreaks="0"/></sheetPr><dimension ref="A1:B2"/><sheetData/></worksheet>';
        $out = SheetFit::fitSheet($xml) ?? self::fail('not parsed');

        self::assertSame(1, substr_count($out, '<pageSetUpPr'));
        self::assertStringContainsString('<pageSetUpPr autoPageBreaks="0" fitToPage="1"/>', $out);
    }

    public function testFitCopiesWorkbookAndLeavesOriginalUntouched(): void
    {
        $dir = sys_get_temp_dir() . '/sheetfit-' . uniqid();
        mkdir($dir);
        $original = $dir . '/a.xlsx';
        $zip = new ZipArchive();
        $zip->open($original, ZipArchive::CREATE);
        $zip->addFromString('xl/worksheets/sheet1.xml', self::HEAD . '<dimension ref="A1:Z5"/><sheetData/></worksheet>');
        $zip->addFromString('xl/workbook.xml', '<workbook/>');
        $zip->close();
        $before = (string) file_get_contents($original);

        self::assertTrue(SheetFit::fit($original, $dir . '/fit.xlsx'));
        self::assertSame($before, (string) file_get_contents($original));
        $zip->open($dir . '/fit.xlsx');
        self::assertStringContainsString('fitToPage="1"', (string) $zip->getFromName('xl/worksheets/sheet1.xml'));
        self::assertSame('<workbook/>', $zip->getFromName('xl/workbook.xml'));
        $zip->close();

        // Не xlsx (битий архів) — false, копії не лишається.
        file_put_contents($dir . '/bad.xlsx', 'not a zip');
        self::assertFalse(SheetFit::fit($dir . '/bad.xlsx', $dir . '/bad-fit.xlsx'));
        self::assertFileDoesNotExist($dir . '/bad-fit.xlsx');

        array_map('unlink', glob($dir . '/*') ?: []);
        rmdir($dir);
    }

    public function testOnlySpreadsheetsAreFitted(): void
    {
        self::assertTrue(SheetFit::isSheet('Прорахунок.XLSX'));
        self::assertTrue(SheetFit::isSheet('old.xls'));
        self::assertFalse(SheetFit::isSheet('Договір.docx'));
        self::assertTrue(SheetFit::needsXlsx('old.xls'));
        self::assertFalse(SheetFit::needsXlsx('new.xlsx'));
    }
}
