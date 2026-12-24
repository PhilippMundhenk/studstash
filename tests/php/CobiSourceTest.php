<?php

declare(strict_types=1);

namespace Studstash\Tests;

use Studstash\CobiShop;
use Studstash\CobiSource;
use Studstash\HttpClient;
use Studstash\Log;
use Studstash\SetId;
use Studstash\SourceException;
use Studstash\SourceSim\CobiSim;
use Studstash\SourceSim\Simulator;

final class CobiSourceTest extends TestCase
{
    /** The manuals as they were before December 2026 (switched on, no shop). */
    private function source(string $catalog = ''): CobiSource
    {
        return new CobiSource(new HttpClient(5, 0), $this->dir, SimServer::url() . $catalog, SimServer::url(), new Log("{$this->dir}/test.log"), null, true);
    }

    /** As configured since #207: the shop for names and pictures, manuals as asked for. */
    private function withShop(bool $manuals = false, string $catalog = ''): CobiSource
    {
        $http = new HttpClient(5, 0);
        $log = new Log("{$this->dir}/test.log");
        return new CobiSource($http, $this->dir, SimServer::url() . $catalog, SimServer::url(), $log, new CobiShop($http, $this->dir, SimServer::url(), $log), $manuals);
    }

    public function testWhileManualsAreOffNamesAndPicturesComeFromTheShop(): void
    {
        $sim = SimServer::url();
        $source = $this->withShop();
        $this->assertFalse($source->manualsOn());
        $found = $source->lookup(self::id('cobi/9001'));
        $this->assertSame(['Sample Tank', "$sim/products/cobi-sample-tank-set-9001"], [$found->name, $found->pageUrl]);
        $this->assertSame(["$sim/cdn/shop/files/9001-box-front.png?v=17"], $found->assets);
        $this->assertSame($found->assets, $found->pictures);
        $this->assertFalse($found->hasInstructions());
        $this->assertFileDoesNotExist("{$this->dir}/cache/cobi-manuals.tsv", 'the manuals are not asked for');
        $this->assertSame([], $source->lookup(self::id('cobi/9007'))->pictures, 'a picture elsewhere is not taken');
        try {
            $source->lookup(self::id('cobi/9003'));
            $this->fail('not in the shop');
        } catch (SourceException $e) {
            $this->assertSame("COBI manuals are switched off, and cobi.com's shop has no set 9003", $e->getMessage());
        }
    }

    public function testManualsOnWithTheShopsPicture(): void
    {
        $sim = SimServer::url();
        $source = $this->withShop(true);
        $this->assertTrue($source->manualsOn());
        $found = $source->lookup(self::id('cobi/9001'));
        $this->assertSame('Sample Tank', $found->name);
        $this->assertCount(3, $found->assets, 'two manuals and the shop\'s picture instead of the cover');
        $this->assertSame(["$sim/cdn/shop/files/9001-box-front.png?v=17"], $found->pictures);
        $this->assertSame('Shop Only Truck', $source->lookup(self::id('cobi/9005'))->name, 'no manual: the shop still knows it');
        $this->assertSame("$sim/instructions/planes/9002-cobi/files/assets/cover300.jpg", $source->lookup(self::id('cobi/9002'))->pictures[0], 'not in the shop: the cover');
        // the old catalog is gone: the shop answers
        $gone = $this->withShop(true, '/broken');
        unlink("{$this->dir}/cache/cobi-manuals.tsv");
        $this->assertSame([], array_filter($gone->lookup(self::id('cobi/9004'))->assets, fn (string $u): bool => str_ends_with($u, '.pdf')));
        try {
            $gone->lookup(self::id('cobi/1234'));
            $this->fail('nowhere');
        } catch (SourceException $e) {
            $this->assertSame("cannot read COBI's manuals catalog at $sim/broken/manuals-catalog, and cobi.com's shop has no set 1234", $e->getMessage());
        }
    }

    private static function id(string $raw): SetId
    {
        return SetId::parse($raw) ?? throw new \LogicException($raw);
    }

    public function testVersionsOfOneSetAreAllFetched(): void
    {
        $source = $this->source();
        $this->assertSame('cobi.eu', $source->name());
        $found = $source->lookup(self::id('cobi/9001'));
        $sim = SimServer::url();
        $this->assertSame('Sample Tank', $found->name);
        $this->assertSame('cobi.eu', $found->source);
        $this->assertSame("$sim/instructions/tanks/9001-v1-cobi/", $found->pageUrl, 'a relative link is rebuilt on the manuals host');
        $this->assertSame([
            "$sim/instructions/tanks/9001-v1-cobi/files/assets/common/downloads/publication.pdf",
            "$sim/instructions/tanks/9001-v2-cobi/files/assets/common/downloads/publication.pdf",
            "$sim/instructions/tanks/9001-v1-cobi/files/assets/cover300.jpg",
        ], $found->assets);
        $this->assertSame(["$sim/instructions/tanks/9001-v1-cobi/files/assets/cover300.jpg"], $found->pictures);
        $this->assertTrue($found->hasInstructions());
        // editions and the "-&nbsp;" of the real pages
        $this->assertSame('Sample Plane', $source->lookup(self::id('cobi/9002'))->name);
        $this->assertSame('Sample Plane Gold', $source->lookup(self::id('cobi/9002-s2'))->name);
        $this->assertSame('Sample Boat', $source->lookup(self::id('cobi/9004'))->name, 'a theme from the second catalog page');
        $this->assertStringContainsString('[cobi] manuals catalog: 6 manuals', (string) file_get_contents("{$this->dir}/test.log"));
        $this->assertSame(6, count(file("{$this->dir}/cache/cobi-manuals.tsv") ?: []));
    }

    public function testRefusals(): void
    {
        try {
            $this->source()->lookup(self::id('6080'));
            $this->fail('a LEGO set');
        } catch (SourceException $e) {
            $this->assertSame('cobi.eu only has COBI sets', $e->getMessage());
        }
        try {
            $this->source()->lookup(self::id('cobi/1234'));
            $this->fail('unknown set');
        } catch (SourceException $e) {
            $this->assertSame("COBI's manuals catalog has no set 1234", $e->getMessage());
        }
    }

    public function testTheListIsCachedAndAnOldOneKept(): void
    {
        $this->source()->manuals();
        // a catalog that fails: the recent list is used without asking
        $this->assertCount(6, $this->source('/broken')->manuals());
        // an old list: asked again, the failure keeps the old one
        touch("{$this->dir}/cache/cobi-manuals.tsv", time() - (CobiSource::LIST_DAYS + 1) * 86400);
        $this->assertCount(6, $this->source('/broken')->manuals());
        $this->assertStringContainsString('/broken/manuals-catalog answered HTTP 500', (string) file_get_contents("{$this->dir}/test.log"));
        // nothing at all
        unlink("{$this->dir}/cache/cobi-manuals.tsv");
        $this->expectException(SourceException::class);
        $this->source('/broken')->manuals();
    }

    public function testParsers(): void
    {
        $this->assertSame(['tanks,1', 'planes,2'], CobiSource::parseThemes('<a href="/manuals-catalog/tanks,1">x</a><a href="https://x/manuals-catalog/planes,2">y</a><a href="/manuals-catalog/tanks,1">z</a><a href="/manuals-catalog/page,2">2</a>'));
        $html = '<a href="https://cobi.eu/instructions/ww2/2149-v1-cobi/">2149 BMW R75 (v.1)</a>'
            . '<a title="t" href="/instructions/boeing/26609-cobi/" target="_blank">26609 -&nbsp;Boeing 747</a>'
            . '<a href="https://cobi.eu/instructions/boeing/26600-s3-cobi/">26600/s3 - Boeing 787</a>'
            . '<a href="https://evil.example/instructions/a/1234-cobi/">1234 Elsewhere</a>'
            . '<a href="https://cobi.eu/instructions/a/catalogue/">Catalogue 2026</a>';
        $this->assertSame([
            ['number' => '2149', 'name' => 'BMW R75 (v.1)', 'url' => 'https://mirror.example/instructions/ww2/2149-v1-cobi/'],
            ['number' => '26609', 'name' => 'Boeing 747', 'url' => 'https://mirror.example/instructions/boeing/26609-cobi/'],
            ['number' => '26600-s3', 'name' => 'Boeing 787', 'url' => 'https://mirror.example/instructions/boeing/26600-s3-cobi/'],
        ], CobiSource::parseManuals($html, 'https://mirror.example/'));
    }

    public function testSimulatorPages(): void
    {
        $sim = new Simulator(dirname(__DIR__, 2) . '/tools/source-sim/sets.json');
        $get = fn (string $path): array => $sim->handle('GET', $path, 'http://sim');
        $this->assertSame(['tanks,1', 'planes,2'], CobiSource::parseThemes($get('/manuals-catalog')[2]));
        $this->assertSame(['tanks,1'], CobiSource::parseThemes($get('/manuals-catalog/page,3')[2]));
        $this->assertSame(404, $get('/manuals-catalog/nope,9')[0]);
        $this->assertCount(3, CobiSource::parseManuals($get('/manuals-catalog/tanks,1')[2], 'http://sim'));
        $this->assertStringStartsWith('%PDF', $get('/instructions/tanks/9001-v2-cobi/files/assets/common/downloads/publication.pdf')[2]);
        $this->assertSame('image/jpeg', $get('/instructions/boats/9004-cobi/files/assets/cover300.jpg')[1]);
        $this->assertSame(404, $get('/instructions/tanks/9003-cobi/files/assets/common/downloads/publication.pdf')[0]);
        $this->assertSame(404, $get('/instructions/tanks/9999-cobi/files/assets/cover300.jpg')[0]);
        $this->assertSame(500, $get('/broken/manuals-catalog')[0]);
        $this->assertNull((new CobiSim())->handle('/other', 'http://sim'));
        // the shop (#207)
        $this->assertStringContainsString('<loc>http://sim/sitemap_products_1.xml?from=1&amp;to=9</loc>', $get('/sitemap.xml')[2]);
        $this->assertCount(5, CobiShop::parseProducts($get('/sitemap_products_1.xml')[2], 'http://sim'));
        $this->assertSame([200, 'image/png'], array_slice($get('/cdn/shop/files/9001-box-front.png'), 0, 2));
        $this->assertSame([429, ['Retry-After' => '120']], [$get('/limited/sitemap.xml')[0], $get('/limited/sitemap.xml')[3]]);
        $this->assertSame(404, $get('/service')[0]);
        $this->assertStringContainsString('9001-manual.pdf', $get('/back/service')[2]);
        $this->assertStringNotContainsString('/pages/building-instructions', $get('/sitemap_pages_1.xml')[2]);
        $this->assertStringContainsString('http://sim/pagesback/pages/building-instructions', $get('/pagesback/sitemap_pages_1.xml')[2]);
    }
}
