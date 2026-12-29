<?php

namespace App\Plan\Prices\Service;

use JsonException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Наш прайс — ті самі JSON, що живлять сайт і консультанта (`price_zbv.json`,
 * `price_beton.json`). Окремого прайсу в «Плані» немає, тож він не розійдеться із сайтом.
 * Папку задає PLAN_OUR_PRICES_DIR (порожньо — розділ показує, що прайс не підключено).
 */
final class OurPriceList
{
    private const array SEASONS = ['summer' => 'літо', 'winter' => 'зима'];

    public function __construct(
        #[Autowire('%env(PLAN_OUR_PRICES_DIR)%')]
        private readonly string $dir,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    public function configured(): bool
    {
        return $this->dir !== '' && is_file($this->path('price_zbv.json'));
    }

    /** @return list<OurPrice> */
    public function all(): array
    {
        if (! $this->configured()) {
            return [];
        }

        $out = [];

        foreach ($this->read('price_zbv.json')['groups'] ?? [] as $group) {
            foreach ($group['rows'] ?? [] as $row) {
                if (is_numeric($row['price'] ?? null) && $row['price'] > 0) {
                    $out[] = new OurPrice((string) $group['group'], (string) $row['name'], (float) $row['price'], OurPrice::ZBV);
                }
            }
        }

        $concrete = is_file($this->path('price_beton.json')) ? $this->read('price_beton.json') : [];

        foreach (['beton' => [OurPrice::CONCRETE, 'Бетон'], 'mortar' => [OurPrice::MORTAR, 'Розчин']] as $section => [$kind, $title]) {
            foreach ($concrete[$section] ?? [] as $group) {
                foreach ($group['rows'] ?? [] as $row) {
                    foreach (self::SEASONS as $column => $season) {
                        if (is_numeric($row[$column] ?? null) && $row[$column] > 0) {
                            $out[] = new OurPrice(sprintf('%s (%s)', $title, $season), (string) $row['name'], (float) $row[$column], $kind, $season);
                        }
                    }
                }
            }
        }

        return $out;
    }

    /** Дата прайсу ЗБВ і бетону — як у файлах («23.12.2026»). */
    public function dates(): array
    {
        if (! $this->configured()) {
            return [];
        }

        $concrete = is_file($this->path('price_beton.json')) ? $this->read('price_beton.json') : [];

        return array_filter([
            'zbv' => $this->read('price_zbv.json')['date'] ?? null,
            'beton' => $concrete['date'] ?? null,
        ]);
    }

    private function path(string $file): string
    {
        $dir = str_starts_with($this->dir, '/') ? $this->dir : $this->projectDir . '/' . $this->dir;

        return rtrim($dir, '/') . '/' . $file;
    }

    /** @return array<string, mixed> */
    private function read(string $file): array
    {
        try {
            $data = json_decode((string) file_get_contents($this->path($file)), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        return is_array($data) ? $data : [];
    }
}
