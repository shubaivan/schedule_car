<?php

namespace App\Plan\Prices\Service;

use Closure;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Публічні ціни shop.kovalska.com: сторінки категорій `/<категорія>/` і `/<категорія>/page-N/`.
 *
 * Чемно: спершу robots.txt (шляхи, які він закриває, не відкриваємо), один запит на 3–4 с
 * (або довше, якщо сайт просить Crawl-delay), власний User-Agent з адресою нашого сайту.
 * 403 / 429 / 5xx — зупиняємось одразу й не повторюємо: збір позначається помилкою.
 */
final class KovalskaCrawler
{
    public const string BASE_URL = 'https://shop.kovalska.com';
    public const string USER_AGENT = 'BuddetalPriceCheck/1.0 (+https://zavodbuddetal.com.ua/; price-check)';
    private const string AGENT_TOKEN = 'BuddetalPriceCheck';
    private const int MAX_PAGES = 30;

    /** Категорії з ЗБВ, бетоном і розчинами — ті, що є в нашому прайсі або поряд із ним. */
    public const array CATEGORIES = [
        'multi-hollow-serial' => 'Плити перекриття ПК',
        'deckless-molding-plates' => 'Плити безопалубного формування ПБ',
        'jumpers-bar' => 'Перетинки брускові',
        'slab-jumpers' => 'Перетинки плитні',
        'wall-foundation-blocks' => 'Фундаментні блоки ФБС',
        'tape-foundations' => 'Фундаментні подушки ФЛ',
        'rings-for-wells' => 'Кільця колодязів',
        'covers-for-wells' => 'Кришки колодязів',
        'bottoms-for-wells' => 'Днища колодязів',
        'road-slabs' => 'Плити дорожні',
        'staircases' => 'Сходові марші',
        'stair-platform' => 'Сходові майданчики',
        'ready-mix-concrete' => 'Бетон',
        'building-mortar' => 'Розчини',
        'sporudi-ukrittya' => 'Укриття',
    ];

    private float $lastRequest = 0.0;

    /** @param (Closure(float): void)|null $pause для тестів — без справжнього очікування */
    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly LoggerInterface $logger,
        private readonly float $delaySeconds = 3.5,
        private readonly ?Closure $pause = null,
    ) {
    }

    /**
     * @param list<string>|null $only лише ці категорії
     *
     * @return array{offers: list<Offer>, warnings: list<string>}
     */
    public function crawl(?array $only = null): array
    {
        $robots = $this->robots();
        $delay = max($this->delaySeconds, $robots->crawlDelay ?? 0.0);
        $offers = [];
        $warnings = [];

        foreach (self::CATEGORIES as $category => $label) {
            if ($only !== null && ! in_array($category, $only, true)) {
                continue;
            }

            $page = 1;
            $last = 1;

            while ($page <= min($last, self::MAX_PAGES)) {
                $path = $page === 1 ? sprintf('/%s/', $category) : sprintf('/%s/page-%d/', $category, $page);

                if (! $robots->allows($path)) {
                    $warnings[] = sprintf('%s: robots.txt закриває %s — пропущено.', $label, $path);

                    break;
                }

                $html = $this->get($path, $delay);

                if ($html === null) {
                    $warnings[] = sprintf('%s: сторінка %s не знайдена — категорію пропущено.', $label, $path);

                    break;
                }

                if ($page === 1) {
                    $last = self::lastPage($html, $category);
                }

                array_push($offers, ...self::parse($html, $category));
                ++$page;
            }
        }

        return ['offers' => $offers, 'warnings' => $warnings];
    }

    /** @return list<Offer> */
    public static function parse(string $html, string $category): array
    {
        $out = [];

        foreach (array_slice(explode('class="product_preview fn_product"', $html), 1) as $card) {
            if (preg_match('/product_preview__name_link"[^>]*href="([^"]+)"[^>]*>(.*?)<\/a>/su', $card, $m) !== 1) {
                continue;
            }

            $base = self::text($m[2]);
            $url = self::BASE_URL . $m[1];
            $unit = preg_match('/fn_units">\s*\/\s*([^<\s]+)/u', $card, $u) === 1 ? $u[1] : '';

            preg_match_all('/<option value="\d+" data-price="([^"]+)"[^>]*>(.*?)<\/option>/su', $card, $options, PREG_SET_ORDER);

            if ($options === [] && preg_match('/fn_price">\s*([^<]+)</u', $card, $p) === 1) {
                $options = [[$p[0], $p[1], $base]];
            }

            foreach ($options as $option) {
                $price = self::price($option[1]);
                $name = self::text($option[2]);

                if ($price > 0) {
                    $out[] = new Offer($name !== '' ? $name : $base, $price, $category, $unit, $url);
                }
            }
        }

        return $out;
    }

    public static function lastPage(string $html, string $category): int
    {
        preg_match_all(sprintf('#href="/%s/page-(\d+)/"#', preg_quote($category, '#')), $html, $m);

        return max([1, ...array_map(intval(...), $m[1])]);
    }

    /** «2 883,00» (з нерозривними пробілами) → 2883.0. */
    private static function price(string $raw): float
    {
        $clean = str_replace(',', '.', (string) preg_replace('/[^\d,.]/u', '', html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        return is_numeric($clean) ? (float) $clean : 0.0;
    }

    private static function text(string $html): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    private function robots(): RobotsTxt
    {
        try {
            $response = $this->http->request('GET', self::BASE_URL . '/robots.txt', ['headers' => ['User-Agent' => self::USER_AGENT], 'timeout' => 30]);
            $this->lastRequest = microtime(true);
            $status = $response->getStatusCode();

            return match (true) {
                $status === 200 => RobotsTxt::parse($response->getContent(), self::AGENT_TOKEN),
                $status >= 400 && $status < 500 => RobotsTxt::allowAll(),
                default => throw new PricesCollectException(sprintf('robots.txt відповів %d — збір не починали.', $status)),
            };
        } catch (ExceptionInterface $e) {
            throw new PricesCollectException('robots.txt недоступний: ' . $e->getMessage(), previous: $e);
        }
    }

    /** null — 404 (категорію перейменували); інша помилка — зупинка всього збору. */
    private function get(string $path, float $delay): ?string
    {
        $wait = $this->lastRequest + $delay - microtime(true);

        if ($wait > 0) {
            ($this->pause ?? static fn (float $s) => usleep((int) ($s * 1_000_000)))($wait);
        }

        try {
            $response = $this->http->request('GET', self::BASE_URL . $path, ['headers' => ['User-Agent' => self::USER_AGENT], 'timeout' => 40]);
            $status = $response->getStatusCode();
            $this->lastRequest = microtime(true);

            if ($status === 404) {
                return null;
            }

            if ($status !== 200) {
                throw new PricesCollectException(sprintf('%s відповів %d — збір зупинено, щоб не навантажувати сайт.', $path, $status));
            }

            return $response->getContent();
        } catch (ExceptionInterface $e) {
            $this->logger->warning('Ковальська: {path} — {error}', ['path' => $path, 'error' => $e->getMessage()]);

            throw new PricesCollectException(sprintf('%s: %s', $path, $e->getMessage()), previous: $e);
        }
    }
}
