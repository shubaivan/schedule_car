<?php

namespace App\Plan\Prices\Service;

use App\Plan\Prices\Entity\PriceSnapshot;
use App\Plan\Prices\Entity\PriceSource;
use App\Plan\Prices\Enum\SourceKind;

/** Збір цін з сайту джерела (зараз — лише Ковальська) у новий знімок. */
final readonly class PriceCollector
{
    public function __construct(
        private KovalskaCrawler $kovalska,
        private SnapshotWriter $writer,
    ) {
    }

    public function supports(PriceSource $source): bool
    {
        return $source->getKind() === SourceKind::Crawl && $source->getCode() === 'kovalska';
    }

    /**
     * @param list<string>|null $categories
     *
     * @return array{offers: list<Offer>, warnings: list<string>}
     */
    public function preview(PriceSource $source, ?array $categories = null): array
    {
        if (! $this->supports($source)) {
            throw new PricesCollectException(sprintf('«%s» збирається лише з файлу прайсу.', $source->getTitle()));
        }

        return $this->kovalska->crawl($categories);
    }

    /** @param list<string>|null $categories */
    public function collect(PriceSource $source, ?array $categories = null): PriceSnapshot
    {
        try {
            $result = $this->preview($source, $categories);
        } catch (PricesCollectException $e) {
            return $this->writer->failed($source, $e->getMessage());
        }

        if ($result['offers'] === []) {
            return $this->writer->failed($source, implode("\n", ['Жодної ціни не знайдено — можливо, сайт змінив верстку.', ...$result['warnings']]));
        }

        return $this->writer->store($source, $result['offers'], $result['warnings'] === [] ? null : implode("\n", $result['warnings']));
    }
}
