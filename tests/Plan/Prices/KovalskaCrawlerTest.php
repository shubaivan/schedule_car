<?php

namespace App\Tests\Plan\Prices;

use App\Plan\Prices\Service\KovalskaCrawler;
use App\Plan\Prices\Service\PricesCollectException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class KovalskaCrawlerTest extends TestCase
{
    public function testParsesCardsVariantsAndPages(): void
    {
        $html = (string) file_get_contents(__DIR__ . '/fixtures/kovalska-jumpers-bar.html');
        $offers = KovalskaCrawler::parse($html, 'jumpers-bar');

        self::assertCount(2, $offers);
        self::assertSame('10 ПБ 27-27-п', $offers[0]->name);
        self::assertSame(2883.0, $offers[0]->price);
        self::assertSame('шт', $offers[0]->unit);
        self::assertSame('https://shop.kovalska.com/jumpers-bar/10-pb-27-27-p/', $offers[0]->url);
        self::assertSame(1150.0, $offers[1]->price, 'без списку варіантів — ціна з картки');
        self::assertSame(2, KovalskaCrawler::lastPage($html, 'jumpers-bar'));
    }

    public function testPoliteCrawlRobotsUserAgentAndPauses(): void
    {
        $html = (string) file_get_contents(__DIR__ . '/fixtures/kovalska-jumpers-bar.html');
        $requests = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests, $html): MockResponse {
            $requests[] = [$url, implode("\n", $options['headers'] ?? [])];

            return match (true) {
                str_ends_with($url, '/robots.txt') => new MockResponse("User-agent: *\nDisallow: /jumpers-bar/page-2/\nCrawl-delay: 5\n"),
                str_ends_with($url, '/jumpers-bar/') => new MockResponse($html),
                default => new MockResponse('', ['http_code' => 404]),
            };
        });
        $pauses = [];
        $crawler = new KovalskaCrawler($http, new NullLogger(), 3.5, static function (float $s) use (&$pauses): void {
            $pauses[] = $s;
        });

        $result = $crawler->crawl(['jumpers-bar', 'slab-jumpers']);

        self::assertCount(2, $result['offers']);
        self::assertSame([
            'https://shop.kovalska.com/robots.txt',
            'https://shop.kovalska.com/jumpers-bar/',
            'https://shop.kovalska.com/slab-jumpers/',
        ], array_column($requests, 0), 'page-2 закрита robots.txt — не відкриваємо');
        self::assertStringContainsString('BuddetalPriceCheck/1.0', $requests[1][1]);
        self::assertCount(2, $pauses, 'пауза перед кожною сторінкою');
        self::assertGreaterThan(4.9, max($pauses), 'Crawl-delay сайту довший за наш — чекаємо стільки, скільки просить');
        self::assertCount(2, $result['warnings']);
        self::assertStringContainsString('robots.txt', $result['warnings'][0]);
        self::assertStringContainsString('не знайдена', $result['warnings'][1]);
    }

    public function testStopsOnTooManyRequests(): void
    {
        $http = new MockHttpClient([new MockResponse(''), new MockResponse('', ['http_code' => 429])]);
        $crawler = new KovalskaCrawler($http, new NullLogger(), 0.0, static function (float $s): void {
        });

        $this->expectException(PricesCollectException::class);
        $this->expectExceptionMessageIsOrContains('429');
        $crawler->crawl(['jumpers-bar']);
    }
}
