<?php

declare(strict_types=1);

namespace Studstash\Tests;

use Studstash\CobiShop;
use Studstash\HttpClient;
use Studstash\Log;

/** Names and pictures of COBI sets from the shop's product sitemap, politely (#207). */
final class CobiShopTest extends TestCase
{
    private function shop(string $prefix = ''): CobiShop
    {
        return new CobiShop(new HttpClient(5, 0), $this->dir, SimServer::url() . $prefix, new Log("{$this->dir}/test.log"));
    }

    private function logText(): string
    {
        return (string) @file_get_contents("{$this->dir}/test.log");
    }

    public function testTheSetsOfTheShopAreReadFromItsSitemap(): void
    {
        $sim = SimServer::url();
        $sets = $this->shop()->sets();
        $this->assertSame(['9001', '9004', '9005', '9006-s2', '9007'], array_column($sets, 'number'), 'the gift card has no number; the French copy is not read');
        $this->assertSame(['number' => '9005', 'name' => 'Shop Only Truck', 'image' => "$sim/cdn/shop/files/9005-box-front.png?v=17", 'url' => "$sim/products/cobi-shop-only-truck-set-9005"], $sets[2]);
        $this->assertSame('', $sets[4]['image'], 'a picture on another host is not taken');
        $this->assertSame('Elsewhere', $sets[4]['name']);
        $this->assertSame('Sample Jet Gold', $this->shop()->find('9006-S2')['name'] ?? null);
        $this->assertNull($this->shop()->find('2149'));
        $this->assertStringContainsString('[cobi] shop: 5 sets', $this->logText());
        $this->assertSame(1, substr_count($this->logText(), 'shop: 5 sets'), 'the list is cached: one fetch for all lookups');
    }

    public function testA429IsWaitedForAndTheOldListKept(): void
    {
        $now = 1798000000;
        $this->assertSame([], $this->shop('/limited')->sets($now), 'nothing cached yet');
        $this->assertStringContainsString('/limited/sitemap.xml answered HTTP 429, asking again in 2 minutes', $this->logText());
        $this->assertSame((string) ($now + 120), file_get_contents("{$this->dir}/cache/cobi-shop.wait"), 'Retry-After: 120');
        // while waiting, nothing is asked
        $this->shop('/limited')->sets($now + 60);
        $this->assertSame(1, substr_count($this->logText(), 'answered HTTP 429'));
        // a recent list from before is used as it is
        $this->shop()->sets();
        $this->assertCount(5, $this->shop('/limited')->sets());
        // an old one: asked again, the 429 keeps it
        touch("{$this->dir}/cache/cobi-shop.tsv", time() - (CobiShop::LIST_HOURS + 1) * 3600);
        $this->assertCount(5, $this->shop('/limited')->sets(time() + 200));
        $this->assertSame(2, substr_count($this->logText(), 'answered HTTP 429'));
        // another failure waits the default time
        // (a week after the real clock: a fixed date turned into the past on 2026-12-30 and made the list look fresh)
        @unlink("{$this->dir}/cache/cobi-shop.wait");
        $later = time() + 7 * 86400;
        $this->assertCount(5, $this->shop('/nowhere')->sets($later));
        $this->assertSame((string) ($later + CobiShop::WAIT_DEFAULT), file_get_contents("{$this->dir}/cache/cobi-shop.wait"));
        $this->assertStringContainsString('/nowhere/sitemap.xml answered HTTP 404, asking again in 60 minutes', $this->logText());
    }

    public function testAShopThatCannotBeReadKeepsTheOldList(): void
    {
        $this->file('cache/cobi-shop.tsv', "1234\tOld\t\thttps://cobi.com/products/old-set-1234\nbroken line\n");
        touch("{$this->dir}/cache/cobi-shop.tsv", time() - 2 * 86400);
        $this->assertSame([['number' => '1234', 'name' => 'Old', 'image' => '', 'url' => 'https://cobi.com/products/old-set-1234']], $this->shop('/pagesback-none')->sets());
        $this->assertSame([], CobiShop::productSitemaps('<sitemapindex><sitemap><loc>https://x/sitemap_pages_1.xml</loc></sitemap></sitemapindex>', 'https://cobi.com'), 'an index without product sitemaps');
    }

    public function testParsers(): void
    {
        $index = '<loc>https://cobi.com/sitemap_products_1.xml?from=1&amp;to=2</loc><loc>https://cobi.com/fr-fr/sitemap_products_1.xml?from=1&amp;to=2</loc>'
            . '<loc>https://cobi.com/sitemap_products_2.xml</loc><loc>https://cobi.com/sitemap_pages_1.xml</loc>';
        $this->assertSame(['https://cobi.com/sitemap_products_1.xml?from=1&to=2', 'https://cobi.com/sitemap_products_2.xml'], CobiShop::productSitemaps($index, 'https://cobi.com/'));
        $this->assertSame([], CobiShop::productSitemaps($index, 'https://mirror.example'), 'another host is not followed');
        $this->assertSame(['https://cobi.com/sitemap_pages_1.xml'], CobiShop::sitemaps($index, 'https://cobi.com', 'pages'));
        $xml = '<url><loc>https://cobi.com/products/cobi-u-boot-viib-u-47-submarine-set-4858</loc><image:image>'
            . '<image:loc>https://cdn.shopify.com/s/files/1/x/files/4858-box-front.png?v=1</image:loc><image:title>COBI U-Boot VIIB &amp; U-47 Submarine : Set #4858</image:title></image:image></url>'
            . '<url><loc>https://cobi.com/products/cobi-boeing-787-set-26600-s3</loc><image:image><image:loc>javascript:alert(1)</image:loc><image:title>COBI Boeing 787 – Set #26600-S3</image:title></image:image></url>'
            . '<url><loc>https://cobi.com/products/without-picture-2045</loc></url>'
            . '<url><loc>https://cobi.com/pages/faq</loc></url>';
        $this->assertSame([
            ['number' => '4858', 'name' => 'U-Boot VIIB & U-47 Submarine', 'image' => 'https://cdn.shopify.com/s/files/1/x/files/4858-box-front.png?v=1', 'url' => 'https://cobi.com/products/cobi-u-boot-viib-u-47-submarine-set-4858'],
            ['number' => '26600-s3', 'name' => 'Boeing 787', 'image' => '', 'url' => 'https://cobi.com/products/cobi-boeing-787-set-26600-s3'],
            ['number' => '2045', 'name' => '', 'image' => '', 'url' => 'https://cobi.com/products/without-picture-2045'],
        ], CobiShop::parseProducts($xml, 'https://cobi.com'));
    }
}
