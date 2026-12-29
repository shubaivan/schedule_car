<?php

namespace App\Tests\Plan\Prices;

use App\Plan\Prices\Service\RobotsTxt;
use PHPUnit\Framework\TestCase;

class RobotsTxtTest extends TestCase
{
    /** Скорочена копія shop.kovalska.com/robots.txt (28.12.2026). */
    private const string KOVALSKA = <<<'TXT'
        User-Agent: *
        Host: https://shop.kovalska.com/
        Allow: *.css
        Disallow: /backend/
        Disallow: */order/
        Disallow: /api/
        Disallow: /*?keyword
        Disallow: /cart

        User-agent: Googlebot
        Disallow: /
        TXT;

    public function testKovalskaCatalogIsOpenServicePagesAreNot(): void
    {
        $robots = RobotsTxt::parse(self::KOVALSKA, 'BuddetalPriceCheck');

        self::assertTrue($robots->allows('/jumpers-bar/'));
        self::assertTrue($robots->allows('/jumpers-bar/page-2/'));
        self::assertFalse($robots->allows('/api/products'));
        self::assertFalse($robots->allows('/cart'));
        self::assertFalse($robots->allows('/jumpers-bar/?keyword=пб'));
        self::assertFalse($robots->allows('/uk/order/12/'));
        self::assertNull($robots->crawlDelay);
    }

    public function testOwnGroupLongestRuleAndDelay(): void
    {
        $robots = RobotsTxt::parse("User-agent: *\nDisallow: /\n\nUser-agent: buddetalpricecheck\nCrawl-delay: 10\nDisallow: /shop/\nAllow: /shop/catalog/\nDisallow: /*.pdf$\n", 'BuddetalPriceCheck');

        self::assertTrue($robots->allows('/'));
        self::assertFalse($robots->allows('/shop/cart'));
        self::assertTrue($robots->allows('/shop/catalog/pk/'));
        self::assertFalse($robots->allows('/files/price.pdf'));
        self::assertTrue($robots->allows('/files/price.pdf?x=1'));
        self::assertSame(10.0, $robots->crawlDelay);
        self::assertFalse(RobotsTxt::denyAll()->allows('/jumpers-bar/'));
    }
}
