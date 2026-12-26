<?php

namespace App\Tasks\Service;

use DOMDocument;
use DOMElement;
use DOMXPath;
use ZipArchive;

/**
 * Excel-таблиця для превʼю (Олександр 26.11): LibreOffice друкує аркуш за його налаштуваннями
 * друку, і широка таблиця розрізається на кілька сторінок — стовпці опиняються на різних
 * аркушах, як на фото «прорахунку». Перед перетворенням на PDF у копії файла ставимо кожному
 * аркушу «вмістити по ширині на одну сторінку» (висота — скільки треба), широким — альбомну
 * орієнтацію, і прибираємо ручні розриви за стовпцями. Оригінал не змінюється.
 */
final class SheetFit
{
    private const string NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    /** Strict OOXML має інший простір імен — підтримуємо обидва. */
    private const string NS_STRICT = 'http://purl.oclc.org/ooxml/spreadsheetml/main';
    private const int MAX_SHEET_BYTES = 15_000_000;
    /** Стільки стовпців і більше — альбомна орієнтація. */
    private const int WIDE_COLUMNS = 8;

    public static function isSheet(string $name): bool
    {
        return in_array(AttachmentStorage::extension($name), ['xls', 'xlsx', 'ods'], true);
    }

    /** Чи треба спершу перетворити на xlsx (старий xls, ods), щоб змінити налаштування друку. */
    public static function needsXlsx(string $name): bool
    {
        return in_array(AttachmentStorage::extension($name), ['xls', 'ods'], true);
    }

    /** Копія xlsx у $target з налаштуванням «вмістити по ширині». false — файл не xlsx-архів. */
    public static function fit(string $xlsx, string $target): bool
    {
        if (! copy($xlsx, $target)) {
            return false;
        }

        $zip = new ZipArchive();

        if ($zip->open($target) !== true) {
            @unlink($target);

            return false;
        }

        $changed = 0;

        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $name = (string) $zip->getNameIndex($i);

            // Аркуші — xl/worksheets/*.xml; дуже великий (десятки тисяч рядків) не чіпаємo: DOM з'їсть памʼять.
            $size = (int) ($zip->statIndex($i)['size'] ?? 0);

            if (preg_match('#^xl/worksheets/[^/]+\.xml$#', $name) !== 1 || $size > self::MAX_SHEET_BYTES) {
                continue;
            }

            $xml = $zip->getFromIndex($i);
            $fitted = is_string($xml) ? self::fitSheet($xml) : null;

            if ($fitted !== null) {
                $zip->addFromString($name, $fitted);
                ++$changed;
            }
        }

        $zip->close();

        if ($changed === 0) {
            @unlink($target);

            return false;
        }

        return true;
    }

    /** Аркуш XML → той самий аркуш із «вмістити по ширині»; null — не вдалося розібрати. */
    public static function fitSheet(string $xml): ?string
    {
        $doc = new DOMDocument();

        if (! @$doc->loadXML($xml, LIBXML_NONET)) {
            return null;
        }

        $root = $doc->documentElement;

        if ($root === null) {
            return null;
        }

        $ns = $root->namespaceURI === self::NS_STRICT ? self::NS_STRICT : self::NS;

        if ($root->namespaceURI !== $ns) {
            return null;
        }

        $xp = new DOMXPath($doc);
        $xp->registerNamespace('m', $ns);

        // <sheetPr> — перший елемент аркуша; у ньому <pageSetUpPr fitToPage="1"/> (після tabColor, outlinePr).
        $sheetPr = $xp->query('m:sheetPr', $root)?->item(0);

        if (! $sheetPr instanceof DOMElement) {
            $sheetPr = $doc->createElementNS($ns, 'sheetPr');
            $root->insertBefore($sheetPr, $root->firstChild);
        }

        $setUpPr = $xp->query('m:pageSetUpPr', $sheetPr)?->item(0);

        if (! $setUpPr instanceof DOMElement) {
            $setUpPr = $doc->createElementNS($ns, 'pageSetUpPr');
            $after = null;

            foreach ($sheetPr->childNodes as $child) {
                if ($child instanceof DOMElement && in_array($child->localName, ['tabColor', 'outlinePr'], true)) {
                    $after = $child;
                }
            }
            $after !== null ? $sheetPr->insertBefore($setUpPr, $after->nextSibling) : $sheetPr->insertBefore($setUpPr, $sheetPr->firstChild);
        }
        $setUpPr->setAttribute('fitToPage', '1');

        // <pageSetup> — після printOptions / pageMargins, перед headerFooter, розривами й рештою.
        $pageSetup = $xp->query('m:pageSetup', $root)?->item(0);

        if (! $pageSetup instanceof DOMElement) {
            $pageSetup = $doc->createElementNS($ns, 'pageSetup');
            $before = null;

            foreach ($root->childNodes as $child) {
                if ($child instanceof DOMElement && ! in_array($child->localName, self::BEFORE_PAGE_SETUP, true)) {
                    $before = $child;

                    break;
                }
            }
            $root->insertBefore($pageSetup, $before);
        }
        $pageSetup->setAttribute('fitToWidth', '1');
        $pageSetup->setAttribute('fitToHeight', '0');

        if (self::columns($xp, $root) >= self::WIDE_COLUMNS) {
            $pageSetup->setAttribute('orientation', 'landscape');
        }

        // Ручні розриви за стовпцями знову порізали б таблицю по ширині.
        foreach (iterator_to_array($xp->query('m:colBreaks', $root) ?? []) as $breaks) {
            $root->removeChild($breaks);
        }

        $out = $doc->saveXML();

        return is_string($out) ? $out : null;
    }

    /** Елементи, що в аркуші стоять ПЕРЕД pageSetup (порядок схеми OOXML). */
    private const array BEFORE_PAGE_SETUP = [
        'sheetPr', 'dimension', 'sheetViews', 'sheetFormatPr', 'cols', 'sheetData', 'sheetCalcPr',
        'sheetProtection', 'protectedRanges', 'scenarios', 'autoFilter', 'sortState', 'dataConsolidate',
        'customSheetViews', 'mergeCells', 'phoneticPr', 'conditionalFormatting', 'dataValidations',
        'hyperlinks', 'printOptions', 'pageMargins',
    ];

    private static function columns(DOMXPath $xp, DOMElement $root): int
    {
        $ref = $xp->query('m:dimension/@ref', $root)?->item(0)->nodeValue ?? '';

        if (preg_match('/^([A-Z]+)\d+:([A-Z]+)\d+$/', $ref, $m) !== 1) {
            return 0;
        }

        return self::col($m[2]) - self::col($m[1]) + 1;
    }

    private static function col(string $letters): int
    {
        $n = 0;

        foreach (str_split($letters) as $ch) {
            $n = $n * 26 + (ord($ch[0]) - 64);
        }

        return $n;
    }
}
