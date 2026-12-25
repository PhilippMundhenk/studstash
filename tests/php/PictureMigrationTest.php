<?php

declare(strict_types=1);

namespace Studstash\Tests;

use Studstash\Config;
use Studstash\HttpClient;
use Studstash\Library;
use Studstash\Log;
use Studstash\PictureMigration;
use Studstash\RebrickableSets;

/** The migration of #217 on a data folder of old sets, against the source simulator, run twice. */
final class PictureMigrationTest extends TestCase
{
    private Library $lib;
    private Log $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new Log("{$this->dir}/studstash.log");
        $this->lib = new Library($this->dir, '/downloads', $this->log);
    }

    private function migration(string $base = ''): PictureMigration
    {
        $catalog = new RebrickableSets("{$this->dir}/catalog/rebrickable/sets.csv");
        return new PictureMigration($this->lib, new HttpClient(5, 0), $catalog, $this->log, $base !== '' ? $base : SimServer::url(), 'en-gb');
    }

    private function setTxt(string $id): string
    {
        return (string) file_get_contents("{$this->dir}/sets/$id/set.txt");
    }

    private function logText(): string
    {
        return (string) @file_get_contents($this->log->file);
    }

    /** Old sets: a box picture, a box picture under a name that says nothing, a choice by hand, … */
    private function collection(): void
    {
        $sim = SimServer::url() . '/cdn/product-assets/product.img.pri';
        $this->file('catalog/rebrickable/sets.csv', "set_num,name,year,theme_id,num_parts,img_url\n"
            . "10034-1,Json Forest Dragon,2026,1,128,$sim/10034_cat.jpg\n10031-1,Json Tree House,2026,1,90,$sim/10031_cat.jpg\n"
            . "10032-1,Json Race Car,2026,1,300,$sim/10032_cat.jpg\n10002-1,Tiny Car,2020,1,40,$sim/10002_cat.jpg\n10033-1,Json Without Booklets,2026,1,10,\n");
        // 71829: the box from the new page, a booklet without a cover, no shop link
        $this->file('sets/lego/10034/set.txt', "name: Dragon\nimage: 10034_Box1_v29.png\ninstruction: 6000341.pdf\n");
        $this->file('sets/lego/10034/10034_Box1_v29.png', 'png');
        $this->file('sets/lego/10034/6000341.pdf', '%PDF-1.4');
        // 21103: an old set, its box picture under a name that does not say so; its booklet has no cover online
        $this->file('sets/lego/10031/set.txt', "name: Tree\nimage: a1b2c3.png\n");
        $this->file('sets/lego/10031/a1b2c3.png', 'png');
        $this->file('sets/lego/10031/6000311.pdf', '%PDF-1.4');
        // the same without a catalog picture: nothing changes
        $this->file('sets/lego/10033/set.txt', "name: Empty\nimage: x9.png\n");
        $this->file('sets/lego/10033/x9.png', 'png');
        // a box picture chosen by hand stays
        $this->file('sets/lego/10032/set.txt', "name: Race\nimage: LEGO_10032_Box1_v29_1488.png\nimage_chosen: 2026-12-20\nshop_url: https://www.lego.com/en-gb/product/race-car-10032\n");
        $this->file('sets/lego/10032/LEGO_10032_Box1_v29_1488.png', 'png');
        // a picture of the built set stays; its booklet has a cover already
        $this->file('sets/lego/10002/set.txt', "name: Car\nimage: 10002_Prod.png\n");
        $this->file('sets/lego/10002/10002_Prod.png', 'png');
        $this->file('sets/lego/10002/6000011.pdf', '%PDF-1.4');
        $this->file('sets/lego/10002/6000011.png', 'png');
        // another brand: not touched
        $this->file('sets/nanoblock/NBH-1/set.txt', "name: Bird\nimage: box.png\n");
        $this->file('sets/nanoblock/NBH-1/box.png', 'png');
    }

    public function testOldSetsAreMigratedOnceAndASecondRunChangesNothing(): void
    {
        $this->collection();
        $r = $this->migration()->run();
        $this->assertSame(['running' => false, 'checked' => 5, 'changed' => 4, 'skipped' => 1], $r);

        // box picture: the Rebrickable set picture, the box kept; the cover from /products/pdf/; the shop link
        $meta = $this->setTxt('lego/10034');
        $this->assertStringContainsString("image: catalog-image.png\n", $meta);
        $this->assertStringContainsString("image_source: rebrickable\nimage_url: " . SimServer::url() . "/cdn/product-assets/product.img.pri/10034_cat.jpg\n", $meta);
        $this->assertStringContainsString("shop_url: https://www.lego.com/en-gb/product/10034\n", $meta);
        $this->assertFileExists("{$this->dir}/sets/lego/10034/10034_Box1_v29.png");
        $this->assertFileExists("{$this->dir}/sets/lego/10034/6000341.png");
        $this->assertStringContainsString("[lego/10034] migration (#217): shop link added; cover of 6000341.pdf fetched; main picture 10034_Box1_v29.png (the name contains 'box') -> Rebrickable set picture catalog-image.png, 10034_Box1_v29.png kept as a second picture", $this->logText());
        $set = array_values(array_filter($this->lib->list(), fn (array $s): bool => $s['id'] === 'lego/10034'))[0];
        $this->assertSame('/downloads/sets/lego/10034/catalog-image.png', $set['image']);
        $this->assertSame('/downloads/sets/lego/10034/6000341.png', $set['instructions'][0]['thumb']);

        // a box picture under a name that says nothing: the set picture too; no cover online
        $this->assertStringContainsString("image: catalog-image.png\n", $this->setTxt('lego/10031'));
        $this->assertFileExists("{$this->dir}/sets/lego/10031/a1b2c3.png");
        $this->assertFileDoesNotExist("{$this->dir}/sets/lego/10031/6000311.png");
        $this->assertStringContainsString('[lego/10031] migration (#217): shop link added; no cover for 6000311.pdf (HTTP 404); main picture a1b2c3.png (the name does not say what it shows, may be a box picture) -> Rebrickable set picture', $this->logText());

        // without a catalog picture nothing but the shop link
        $this->assertSame("name: Empty\nimage: x9.png\nshop_url: https://www.lego.com/en-gb/product/10033\n", $this->setTxt('lego/10033'));
        $this->assertStringContainsString('main picture x9.png (the name does not say what it shows, may be a box picture) kept: the catalog has no set picture', $this->logText());

        // hand-made choices stay, the shop address replaced by hand too
        $this->assertSame("name: Race\nimage: LEGO_10032_Box1_v29_1488.png\nimage_chosen: 2026-12-20\nshop_url: https://www.lego.com/en-gb/product/race-car-10032\n", $this->setTxt('lego/10032'));
        $this->assertFileDoesNotExist("{$this->dir}/sets/lego/10032/catalog-image.png");
        $this->assertStringContainsString('[lego/10032] migration (#217): main picture LEGO_10032_Box1_v29_1488.png (chosen by hand on 2026-12-20) kept', $this->logText());
        $this->assertStringContainsString("image: 10002_Prod.png\n", $this->setTxt('lego/10002'));
        $this->assertFileDoesNotExist("{$this->dir}/sets/lego/10002/catalog-image.png");
        $this->assertSame("name: Bird\nimage: box.png\n", $this->setTxt('nanoblock/NBH-1'));

        // the second run asks nobody and changes nothing
        $files = [];
        foreach (['10034', '10031', '10033', '10032', '10002'] as $n) {
            $files[$n] = $this->setTxt("lego/$n");
        }
        $log = $this->logText();
        $this->assertSame(['running' => false, 'checked' => 0, 'changed' => 0, 'skipped' => 6], $this->migration()->run());
        foreach ($files as $n => $text) {
            $this->assertSame($text, $this->setTxt("lego/$n"));
        }
        $this->assertSame($log, $this->logText());
        $this->assertStringContainsString("lego/10034\tdone\t", (string) file_get_contents("{$this->dir}/picture-migration.tsv"));
    }

    public function testANetworkErrorIsTriedAgainThenGivenUp(): void
    {
        $this->file('sets/lego/10034/set.txt', "name: Dragon\nshop_url: https://www.lego.com/de-de/product/10034\n");
        $this->file('sets/lego/10034/6000341.pdf', '%PDF-1.4');
        $closed = new PictureMigration($this->lib, new HttpClient(1, 0), null, $this->log, 'http://127.0.0.1:9');
        for ($run = 1; $run <= 3; $run++) {
            $this->assertSame(1, $closed->run()['checked']);
            $this->assertStringContainsString("lego/10034\t" . ($run < 3 ? 'error' : 'done') . "\t", (string) file_get_contents("{$this->dir}/picture-migration.tsv"));
        }
        $this->assertSame(0, $closed->run()['checked']);
        $this->assertStringContainsString('[lego/10034] migration (#217): ERROR: cover of 6000341.pdf: ', $this->logText());
        $this->assertStringContainsString('no main picture', $this->logText());
    }

    public function testAFailingSetPictureIsAnError(): void
    {
        $this->file('catalog/rebrickable/sets.csv', "set_num,name,year,theme_id,num_parts,img_url\n10031-1,Json Tree House,2026,1,90," . SimServer::url() . "/nothing/10031.jpg\n");
        $this->file('sets/lego/10031/set.txt', "name: Tree\nimage: 10031_Box1_v29.png\nshop_url: https://www.lego.com/de-de/product/10031\n");
        $this->file('sets/lego/10031/10031_Box1_v29.png', 'png');
        $this->migration()->run();
        $this->assertStringContainsString('ERROR: Rebrickable set picture ' . SimServer::url() . '/nothing/10031.jpg: HTTP 404', $this->logText());
        $this->assertStringContainsString("image: 10031_Box1_v29.png\n", $this->setTxt('lego/10031'));
        $this->assertStringContainsString("lego/10031\terror\t", (string) file_get_contents("{$this->dir}/picture-migration.tsv"));
    }

    public function testACatalogPictureInTheFolderIsUsedWithoutAsking(): void
    {
        $this->file('sets/lego/10031/set.txt', "name: Tree\nimage: 10031_Box1_v29.png\nshop_url: https://www.lego.com/de-de/product/10031\n");
        $this->file('sets/lego/10031/10031_Box1_v29.png', 'png');
        $this->file('sets/lego/10031/catalog-image.jpg', 'jpg');
        $this->migration('http://127.0.0.1:9')->run();
        $this->assertStringContainsString("image: catalog-image.jpg\nshop_url: https://www.lego.com/de-de/product/10031\nimage_source: rebrickable\n", $this->setTxt('lego/10031'));
    }

    public function testAnotherRunHoldsTheLockAndAMissingFolderIsReported(): void
    {
        mkdir("{$this->dir}/locks");
        $handle = fopen("{$this->dir}/locks/picture-migration.lock", 'c');
        $this->assertNotFalse($handle);
        flock($handle, LOCK_EX);
        $this->assertTrue($this->migration()->run()['running']);
        flock($handle, LOCK_UN);
        fclose($handle);

        $gone = new PictureMigration(new Library("{$this->dir}/gone"), new HttpClient(1, 0), null, $this->log);
        $this->assertSame(['running' => false, 'checked' => 0, 'changed' => 0, 'skipped' => 0], $gone->run());
        $this->assertStringContainsString("ERROR: pictures (#217): cannot use the data folder '{$this->dir}/gone'", $this->logText());
    }

    public function testFromConfig(): void
    {
        $this->file('sets/lego/10002/set.txt', "name: Car\n");
        $config = Config::load(['STUDSTASH_DATA_DIR' => $this->dir, 'STUDSTASH_LEGO_LOCALE' => 'fr-fr', 'STUDSTASH_BACKFILL_DELAY_MS' => '0']);
        $r = PictureMigration::fromConfig($config, $this->log)->run();
        $this->assertSame(1, $r['checked']);
        $this->assertStringContainsString("shop_url: https://www.lego.com/fr-fr/product/10002\n", $this->setTxt('lego/10002'));
    }

    public function testASetTheCatalogDoesNotListYetGetsThePictureAtTheUsualAddress(): void
    {
        $this->file('catalog/rebrickable/sets.csv', "set_num,name,year,theme_id,num_parts,img_url\n6080-1,Old Castle,1984,1,600,\n");
        $this->file('sets/lego/10034/set.txt', "name: Dragon\nimage: 10034_Box1_v29.png\nshop_url: https://www.lego.com/de-de/product/10034\n");
        $this->file('sets/lego/10034/10034_Box1_v29.png', 'png');
        $catalog = new RebrickableSets("{$this->dir}/catalog/rebrickable/sets.csv");
        (new PictureMigration($this->lib, new HttpClient(5, 0), $catalog, $this->log, SimServer::url(), 'de-de', 0, SimServer::url() . '/media/sets'))->run();
        $this->file('sets/lego/10031/set.txt', "name: Tree\nimage: 10031_Box1_v29.png\nshop_url: https://www.lego.com/de-de/product/10031\n");
        $this->file('sets/lego/10031/10031_Box1_v29.png', 'png');
        $this->assertStringContainsString("image: catalog-image.png\n", $this->setTxt('lego/10034'));
        $this->assertStringContainsString('image_url: ' . SimServer::url() . "/media/sets/10034-1.jpg\n", $this->setTxt('lego/10034'));
        unlink("{$this->dir}/picture-migration.tsv");
        (new PictureMigration($this->lib, new HttpClient(5, 0), $catalog, $this->log, SimServer::url(), 'de-de', 0, SimServer::url() . '/fallback-sets'))->run();
        $this->assertStringContainsString("image: 10031_Box1_v29.png\n", $this->setTxt('lego/10031'));
        $this->assertStringContainsString('kept: no Rebrickable set picture at ' . SimServer::url() . '/fallback-sets/10031-1.jpg (HTTP 404)', $this->logText());
        $this->assertStringContainsString("lego/10031\tdone\t", (string) file_get_contents("{$this->dir}/picture-migration.tsv"));
    }
}
