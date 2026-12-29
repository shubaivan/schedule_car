<?php

namespace App\Plan\Prices\Service;

use App\Entity\TelegramUser;
use App\Plan\Prices\Entity\PriceSnapshot;
use App\Plan\Prices\Entity\PriceSource;

/**
 * Прайс конкурента з файлу (CSV / XLSX) — для джерел, чий сайт закритий від автоматичного
 * читання (Ukfreewell). Новий файл — новий знімок; попередні лишаються в історії.
 */
final readonly class PriceListImporter
{
    public function __construct(
        private SheetReader $reader,
        private PriceListParser $parser,
        private SnapshotWriter $writer,
    ) {
    }

    public function import(PriceSource $source, string $path, string $originalName, ?TelegramUser $by): PriceSnapshot
    {
        $offers = $this->parser->parse($this->reader->rows($path, $originalName));

        return $this->writer->store($source, $offers, null, mb_substr($originalName, 0, 255), $by);
    }
}
