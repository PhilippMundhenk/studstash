<?php

declare(strict_types=1);

namespace Studstash\Tests;

use Studstash\SourceSim\Simulator;

final class SimulatorTest extends TestCase
{
    private Simulator $sim;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sim = new Simulator(dirname(__DIR__, 2) . '/tools/source-sim/sets.json');
    }

    public function testPageCarriesNameAssetsAndSrcset(): void
    {
        [$status, $type, $body] = $this->sim->handle('GET', '/de-de/service/building-instructions/10001?x=1', 'http://sim');
        $this->assertSame(200, $status);
        $this->assertStringStartsWith('text/html', $type);
        $this->assertStringContainsString('{"name":"Neu","__typename":"Badge"}', $body);
        $this->assertStringContainsString('"name":"Sample Propeller Plane","setNumber":"10001"', $body);
        $this->assertStringContainsString('http://sim/cdn/product-assets/product.bi.core.pdf/6000003.pdf', $body);
        $this->assertStringContainsString('srcset="http://sim/cdn/product-assets/product.img.pri/10001_Prod.jpg?q=80 1x', $body);
    }

    public function testTheJsonPageOfDecember2026(): void
    {
        [$status, $type, $body] = $this->sim->handle('GET', '/en-us/service/building-instructions/10032', 'http://sim');
        $this->assertSame([200, 'text/html; charset=utf-8'], [$status, $type]);
        $this->assertSame(1, preg_match('#<script id="__NEXT_DATA__" type="application/json">(.*?)</script>#', $body, $m));
        $state = json_decode($m[1], true)['props']['pageProps']['initialApolloState']['customerService'];
        $data = $state['getBuildingInstructionsForSet({"setNumber":"10032"})']['data'];
        $this->assertSame(['Json Race Car', '10032'], [$data['name'], $data['setNumber']]);
        $this->assertSame('http://sim/legocdn/live/cdn/cs/catalog/assets/blt0000sim10032/1/LEGO_10032_Box1_v29_1488.png', $data['setImage']['src']);
        $this->assertSame(['http://sim/pdf/10032/6000320.pdf', 'http://sim/pdf/10032/6000321.pdf', 'http://sim/pdf/10032/6000322.pdf'], array_column(array_column($data['buildingInstructions'], 'pdf'), 'pdfUrl'), 'listed in reverse');
        $this->assertSame([true, false, false], array_column($data['buildingInstructions'], 'isAdditionalInfoBooklet'));
        $this->assertSame(['1', '2', '1'], array_column(array_column($data['buildingInstructions'], 'sequence'), 'element'));

        $tree = $this->sim->handle('GET', '/en-us/service/building-instructions/10031', 'http://sim')[2];
        $this->assertStringContainsString('"coverImage":{"src":"http://sim/legocdn/live/cdn/cs/catalog/assets/blt0000sim10031/1/10031_Box1_v29.png"', $tree, 'the cover is the set picture');
        $this->assertStringContainsString('"setImage":null', $this->sim->handle('GET', '/en-us/service/building-instructions/10033', 'http://sim')[2]);

        $get = fn (string $path): array => array_slice($this->sim->handle('GET', $path, 'http://sim'), 0, 2);
        $this->assertSame([200, 'application/pdf'], $get('/pdf/10032/6000321.pdf'));
        $this->assertSame([200, 'image/png'], $get('/products/pdf/10032/6000321.png'));
        $this->assertSame([200, 'image/png'], $get('/legocdn/live/cdn/cs/catalog/assets/blt0000sim10031/1/10031_Box1_v29.png'));
        $this->assertSame(404, $get('/pdf/10032/6000321.exe')[0]);
    }

    public function testThumbnailsAndLdrawRenders(): void
    {
        $get = fn (string $path): int => $this->sim->handle('GET', $path, 'http://sim')[0];
        $this->assertSame(404, $get('/media/parts/elements/4073-14.jpg'), 'the full picture is gone');
        $this->assertSame(200, $get('/media/thumbs/parts/elements/4073-14.jpg/250x250p.jpg'));
        $this->assertSame(404, $get('/media/thumbs/parts/elements/3024-0.jpg/250x250p.jpg'));
        $this->assertSame(404, $get('/media/thumbs/parts/elements/3001-4.jpg'), 'a thumbnail needs its size');
        $this->assertSame(200, $get('/media/parts/ldraw/0/3024.png'));
        $this->assertSame(404, $get('/media/parts/ldraw/4/3001.png'));
    }

    public function testSlowPicturesButFastDumps(): void
    {
        $start = microtime(true);
        [$status, $type] = $this->sim->handle('GET', '/slow/media/parts/elements/3001-4.jpg', 'http://sim');
        $this->assertSame([200, 'image/jpeg'], [$status, $type]);
        $this->assertGreaterThanOrEqual(Simulator::SLOW_MS / 1000, microtime(true) - $start);
        $start = microtime(true);
        [$status, , , $headers] = $this->sim->handle('GET', '/slow/media/downloads/colors.csv.gz', 'http://sim');
        $this->assertSame(200, $status);
        $this->assertLessThan(1.0, microtime(true) - $start);
        $this->assertStringContainsString('http://sim/slow/media/', (string) gzdecode($this->sim->handle('GET', '/slow/media/downloads/inventory_parts.csv.gz', 'http://sim')[2]));
        $this->assertSame(Simulator::DUMP_DATE, $headers['Last-Modified']);
    }

    public function testOgTitleOnlyPage(): void
    {
        [, , $body] = $this->sim->handle('GET', '/en-us/service/building-instructions/10006', 'http://sim');
        $this->assertStringNotContainsString('setNumber', $body);
        $this->assertStringContainsString('og:title" content="Only In Og Title"', $body);
    }

    public function testTheGenericPageOfASetLegoComDoesNotKnow(): void
    {
        [$status, , $body] = $this->sim->handle('GET', '/en-us/service/building-instructions/6093', 'http://sim');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('"setNumber":""', $body);
        $this->assertStringContainsString('"buildingInstructions":[]', $body);
        $this->assertStringContainsString('og:title" content="Building Instructions | Official Shop"', $body);
        $this->assertStringContainsString('Old Saucer', $this->sim->handle('GET', '/lego_instructions/set/6093', 'http://sim')[2], 'the scan archive has it');
    }

    public function testFailuresAndUnknownPaths(): void
    {
        $this->assertSame(500, $this->sim->handle('GET', '/de-de/service/building-instructions/10005', 'http://sim')[0]);
        $this->assertSame(404, $this->sim->handle('GET', '/de-de/service/building-instructions/99999', 'http://sim')[0]);
        $this->assertSame(404, $this->sim->handle('GET', '/elsewhere', 'http://sim')[0]);
        $this->assertSame(405, $this->sim->handle('POST', '/elsewhere', 'http://sim')[0]);
        $this->assertSame(404, $this->sim->handle('GET', '/cdn/product-assets/product.bi.core.pdf/6000022.pdf', 'http://sim')[0]);
    }

    public function testAssets(): void
    {
        [$status, $type, $body] = $this->sim->handle('HEAD', '/cdn/product-assets/product.bi.core.pdf/6000001.pdf', 'http://sim');
        $this->assertSame([200, 'application/pdf'], [$status, $type]);
        $this->assertStringStartsWith('%PDF-1.4', $body);
        // a real PDF of four pages, which the viewer draws
        $this->assertSame(4, preg_match_all('#/Type /Page /#', $body));
        $this->assertStringContainsString('(Step 3) Tj', $body);
        $this->assertStringContainsString('simulated instructions 6000001.pdf', $body);
        $this->assertSame(2, preg_match_all('#/Type /Page /#', Simulator::pdf('a (b) \\ c', 2)));
        $this->assertStringContainsString('(a \\(b\\) \\\\ c) Tj', Simulator::pdf('a (b) \\ c', 2));
        $this->assertSame('image/png', $this->sim->handle('GET', '/cdn/product-assets/product.bi.core.png/6000001.png', 'x')[1]);
        [, $type, $body] = $this->sim->handle('GET', '/cdn/product-assets/product.img.pri/10001_Prod.jpg', 'x');
        $this->assertSame('image/jpeg', $type);
        $this->assertStringStartsWith("\x89PNG", $body);
    }

    private function get(string $uri): array
    {
        return $this->sim->handle('GET', $uri, 'http://sim');
    }

    public function testArchiveSearchMetadataAndDownload(): void
    {
        [$status, $type, $body] = $this->get('/advancedsearch.php?q=' . rawurlencode('title:(6081) AND title:lego') . '&output=json');
        $this->assertSame([200, 'application/json'], [$status, $type]);
        $this->assertSame([['identifier' => 'lego-6081-old-harbor', 'title' => 'LEGO 6081 Old Harbor']], json_decode($body, true)['response']['docs']);
        $this->assertSame([], json_decode($this->get('/advancedsearch.php?q=nothing')[2], true)['response']['docs']);
        $this->assertSame(500, $this->get('/advancedsearch.php?q=' . rawurlencode('title:(6084)'))[0]);

        $files = json_decode($this->get('/metadata/lego-6081-old-harbor')[2], true)['files'];
        $this->assertSame('Old Harbor 6081.pdf', $files[0]['name']);
        $this->assertSame(404, $this->get('/metadata/unknown')[0]);
        $this->assertSame(404, $this->get('/metadata/lego-6087-bridge')[0], 'simulated status');
        $this->assertSame('text/html', $this->get('/metadata/lego-6091-maintenance')[1]);

        [$status, $type, $body] = $this->get('/download/lego-6081-old-harbor/Old%20Harbor%206081.pdf');
        $this->assertSame([200, 'application/pdf'], [$status, $type]);
        $this->assertStringContainsString('simulated archive item lego-6081-old-harbor', $body);
        $this->assertSame('image/jpeg', $this->get('/download/lego-6081-old-harbor/cover.jpg')[1]);
        $this->assertSame(404, $this->get('/download/lego-6081-old-harbor/other.pdf')[0], 'not in the item');
        $this->assertSame(404, $this->get('/download/lego-6088-gone/gone.pdf')[0], 'listed but missing');
        $this->assertSame(404, $this->get('/download/nope/x.pdf')[0]);
    }

    public function testScanPagesAndScans(): void
    {
        [$status, , $body] = $this->get('/lego_instructions/set/6082');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('<title>LEGO Instructions for set 6082 Old Windmill, Castle - Sub Theme</title>', $body);
        $this->assertStringContainsString('href="http://sim/instructions/06000/6082/003.jpg"', $body);
        $this->assertSame(404, $this->get('/lego_instructions/set/99999')[0]);
        $this->assertSame(503, $this->get('/lego_instructions/set/6091')[0]);

        [$status, $type, $jpeg] = $this->get('/instructions/06000/6082/001.jpg');
        $this->assertSame([200, 'image/jpeg'], [$status, $type]);
        $this->assertStringStartsWith("\xFF\xD8", $jpeg);
        $this->assertStringStartsWith("\x89PNG", $this->get('/instructions/06000/6090/001.jpg')[2], 'not a JPEG on purpose');
        $this->assertSame(404, $this->get('/instructions/06000/6089/002.jpg')[0], 'a missing page');
        $this->assertSame(404, $this->get('/instructions/06000/6082/004.jpg')[0]);
        $this->assertSame(404, $this->get('/instructions/06000/99999/001.jpg')[0]);
    }

    public function testSetsWithoutALegoPage(): void
    {
        $this->assertSame(404, $this->get('/de-de/service/building-instructions/6081')[0]);
    }

    public function testPicturesAreSyntheticPngsByFileName(): void
    {
        [, , $product] = $this->sim->handle('GET', '/cdn/product-assets/product.img.pri/10001_Prod.jpg', 'x');
        [, , $thumb] = $this->sim->handle('GET', '/cdn/product-assets/product.bi.core.png/6000001.png', 'x');
        $this->assertSame([320, 240, 'image/png'], [...array_slice((array) getimagesizefromstring($product), 0, 2), getimagesizefromstring($product)['mime']]);
        $this->assertSame([96, 128], array_slice((array) getimagesizefromstring($thumb), 0, 2));
        $this->assertSame($product, Simulator::picture('10001_Prod.jpg', false), 'the same file gives the same picture');
        $this->assertNotSame($product, Simulator::picture('10002_Prod.png', false));
    }

    public function testCatalogPicturesAreGreyShapesByCategory(): void
    {
        $pictures = [];
        foreach (['3001-4', '3023-15', '3062b-47', '2780-0', '3626c-14', '973c01-4', '970c00-1', 'sticker-001--1', 'unknown-0'] as $file) {
            [$status, $type, $body] = $this->sim->handle('GET', "/media/parts/elements/$file.jpg", 'x');
            $info = (array) getimagesizefromstring($body);
            $this->assertSame([200, 'image/jpeg', 128, 128, 'image/png'], [$status, $type, $info[0], $info[1], $info['mime']], $file);
            $pictures[$file] = $body;
        }
        $this->assertCount(9, array_unique($pictures), 'every category and size has its own shape');
        $this->assertSame($pictures['3001-4'], $this->sim->handle('GET', '/broken/media/parts/elements/3001-14.jpg', 'x')[2], 'grey in every colour');
        $bare = new Simulator(dirname(__DIR__, 2) . '/tools/source-sim/sets.json', '/nonexistent');
        $this->assertSame($pictures['unknown-0'], $bare->partPicture('3001'), 'without dumps every part is a plain brick');
        [, , $fig] = $this->sim->handle('GET', '/media/sets/fig-000001.jpg', 'x');
        $this->assertSame(Simulator::minifigPicture(), $fig);
        [, , $set] = $this->sim->handle('GET', '/media/sets/6080-1.jpg', 'x');
        $this->assertSame(Simulator::picture('6080-1.jpg', false), $set);
    }

    public function testRebrickableDumps(): void
    {
        $r = $this->sim->handle('GET', '/media/downloads/sets.csv.gz', 'http://sim');
        $this->assertSame([200, ['Last-Modified' => Simulator::DUMP_DATE]], [$r[0], $r[3]]);
        $csv = (string) gzdecode($r[2]);
        $this->assertStringStartsWith("set_num,name,year,theme_id,num_parts,img_url\n", $csv);
        $this->assertStringContainsString('6080-1,Old Castle,1984,2,679,http://sim/media/sets/6080-1.jpg', $csv);
        $this->assertSame(200, $this->sim->handle('HEAD', '/broken/media/downloads/inventory_parts.csv.gz', 'http://sim')[0]);
        $this->assertSame(500, $this->sim->handle('GET', '/broken/media/downloads/inventory_parts.csv.gz', 'http://sim')[0]);
        $parts = $this->sim->handle('GET', '/broken/media/downloads/inventory_parts.csv.gz', 'http://sim');
        $this->assertSame('simulated failure', $parts[2]);
        $ok = (string) gzdecode($this->sim->handle('GET', '/broken/media/downloads/inventory_sets.csv.gz', 'http://sim')[2]);
        $this->assertStringStartsWith('inventory_id,set_num,quantity', $ok);
        $this->assertStringStartsWith('set_num,', $this->sim->handle('GET', '/corrupt/media/downloads/sets.csv.gz', 'http://sim')[2], 'not gzip');
        $wrong = (string) gzdecode($this->sim->handle('GET', '/wrongcols/media/downloads/sets.csv.gz', 'http://sim')[2]);
        $this->assertStringStartsWith('set_number,', $wrong);
        $this->assertStringContainsString('http://sim/wrongcols/media/sets/', $wrong);
        $this->assertSame(404, $this->sim->handle('GET', '/media/downloads/nothing.csv.gz', 'http://sim')[0]);
        $this->assertSame([200, 'image/jpeg'], array_slice($this->sim->handle('GET', '/media/parts/elements/3001-4.jpg', 'x'), 0, 2));
        $this->assertSame(200, $this->sim->handle('GET', '/broken/media/sets/6080-1.jpg', 'x')[0]);
    }

    public function testASlowSetTakesItsTime(): void
    {
        $start = microtime(true);
        $this->assertSame(200, $this->sim->handle('GET', '/cdn/product-assets/product.bi.core.pdf/6000211.pdf', 'x')[0]);
        $this->assertSame(200, $this->sim->handle('GET', '/cdn/product-assets/product.img.pri/10021_Prod.jpg', 'x')[0]);
        $this->assertGreaterThanOrEqual(0.8, microtime(true) - $start);
    }

    public function testPictureStyles(): void
    {
        [, , $tall] = $this->sim->handle('GET', '/cdn/product-assets/product.img.pri/10017_Prod.png', 'x');
        $this->assertSame([240, 320], array_slice((array) getimagesizefromstring($tall), 0, 2), 'portrait');
        $this->assertSame(6, ord($tall[25]), 'RGBA: a transparent background');
        [, , $dark] = $this->sim->handle('GET', '/cdn/product-assets/product.img.pri/10018_Prod.jpg', 'x');
        $this->assertSame([320, 240], array_slice((array) getimagesizefromstring($dark), 0, 2));
        $this->assertNotSame(Simulator::picture('10018_Prod.jpg', false), $dark, 'a dark backdrop');
    }
}
