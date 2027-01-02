<?php

declare(strict_types=1);

namespace Studstash\Tests;

use Studstash\Config;
use Studstash\Downloader;
use Studstash\HttpClient;
use Studstash\LegoSource;
use Studstash\Library;
use Studstash\RebrickableSets;
use Studstash\Log;
use Studstash\SetId;
use Studstash\Source;
use Studstash\SourceChain;
use Studstash\SourceResult;

final class DownloaderTest extends TestCase
{
    private Library $lib;
    private Log $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new Log("{$this->dir}/studstash.log");
        $this->lib = new Library($this->dir, '/downloads', $this->log);
    }

    private function downloader(?Source $source = null): Downloader
    {
        $http = new HttpClient(5, 0);
        return new Downloader($this->lib, $source ?? new LegoSource($http, SimServer::url()), $http, $this->log);
    }

    private function logText(): string
    {
        return (string) file_get_contents($this->log->file);
    }

    public function testNewSetIsAssembledAndMovedIntoPlace(): void
    {
        $r = $this->downloader()->download(SetId::parse('10001'));
        $this->assertSame(['ok' => true, 'error' => null, 'downloaded' => 8, 'failed' => 0, 'no_instructions' => false, 'source' => 'lego.com'], $r);
        $set = $this->lib->list()[0];
        $this->assertSame('Sample Propeller Plane', $set['title']);
        $this->assertSame('/downloads/sets/lego/10001/10001_Prod.jpg', $set['image']);
        $this->assertSame('/downloads/sets/lego/10001/6000001.png', $set['instructions'][0]['thumb']);
        $this->assertCount(3, $set['instructions']);
        $meta = (string) file_get_contents("{$this->dir}/sets/lego/10001/set.txt");
        $this->assertStringContainsString("source: lego.com\nsource_url: " . SimServer::url() . "/de-de/service/building-instructions/10001\n", $meta);
        $this->assertStringContainsString('added: ' . gmdate('Y-m-d'), $meta);
        $this->assertSame(['10001'], array_values(array_diff(scandir("{$this->dir}/sets/lego"), ['.', '..'])), 'no temporary folder left');
        $this->assertStringContainsString("[lego/10001] completed — 8 ok, 0 failed — 'Sample Propeller Plane'", $this->logText());
    }

    public function testTheJsonPageOfLegoComInItsBookletOrderWithTheExtraBooklet(): void
    {
        $r = $this->downloader()->download(SetId::parse('10032'));
        $this->assertSame(['ok' => true, 'error' => null, 'downloaded' => 7, 'failed' => 0, 'no_instructions' => false, 'source' => 'lego.com'], $r);
        $set = $this->lib->list()[0];
        $this->assertSame('Json Race Car', $set['title']);
        $this->assertSame('/downloads/sets/lego/10032/LEGO_10032_Box1_v29_1488.png', $set['image']);
        $this->assertSame(['6000322.pdf', '6000321.pdf', '6000320.pdf'], array_map(fn (array $i): string => basename($i['pdf']), $set['instructions']), 'the order of the page, not of the numbers');
        $this->assertSame([false, false, true], array_column($set['instructions'], 'extra'));
        $this->assertSame('/downloads/sets/lego/10032/6000321.png', $set['instructions'][1]['thumb'], 'the cover is stored under the name of its PDF');
        $meta = (string) file_get_contents("{$this->dir}/sets/lego/10032/set.txt");
        $this->assertStringContainsString("instruction: 6000322.pdf\ninstruction: 6000321.pdf\ninstruction: 6000320.pdf\n", $meta);
        $this->assertStringContainsString("extra_booklet: 6000320.pdf\n", $meta);
        $this->assertStringNotContainsString('instructions_missing', $meta);

        // downloaded again: the lines stay as they are, once
        $this->downloader()->download(SetId::parse('10032'));
        $meta = (string) file_get_contents("{$this->dir}/sets/lego/10032/set.txt");
        $this->assertSame(1, substr_count($meta, 'extra_booklet:'));
        $this->assertSame(3, substr_count($meta, 'instruction:'));
    }

    public function testTheOnlyCoverIsTheSetsPicture(): void
    {
        $this->downloader()->download(SetId::parse('10031'));
        $set = $this->lib->list()[0];
        $this->assertSame('/downloads/sets/lego/10031/10031_Box1_v29.png', $set['image']);
        $this->assertSame(['6000311.pdf'], array_map(fn (array $i): string => basename($i['pdf']), $set['instructions']));
        $this->assertNull($set['instructions'][0]['thumb'], 'no cover at the derived address: the PDF placeholder');
        $this->assertFalse($set['instructions'][0]['extra']);
        $this->assertStringContainsString('[lego/10031] no booklet cover at ' . SimServer::url() . '/products/pdf/10031/6000311.png (HTTP 404)', $this->logText());
        $this->assertStringContainsString("[lego/10031] completed — 2 ok, 0 failed — 'Json Tree House'", $this->logText(), 'a missing cover is no failure');
        $meta = $this->setTxt('lego/10031');
        $this->assertStringContainsString("image_source: lego.com box\n", $meta);
        $this->assertStringContainsString("shop_url: https://www.lego.com/de-de/product/10031\n", $meta);
    }

    public function testTheBookletCoverComesFromTheAddressOfItsPdf(): void
    {
        // 71829 (#217): the page lists the box as the cover; the booklet's own cover is at /products/pdf/
        $r = $this->downloader()->download(SetId::parse('10034'));
        $this->assertTrue($r['ok']);
        $set = $this->lib->list()[0];
        $this->assertSame('/downloads/sets/lego/10034/6000341.png', $set['instructions'][0]['thumb']);
        $this->assertSame('/downloads/sets/lego/10034/10034_Box1_v29.png', $set['image'], 'without the catalog the box is all there is');
    }

    public function testInstructionsThatComeLaterAreMarkedAsNew(): void
    {
        $this->file('sets/lego/10002/set.txt', "name: My car\ninstructions_missing: 2026-12-01\nadded: 2026-12-01\n");
        $this->downloader()->download(SetId::parse('10002'));
        $meta = $this->setTxt('lego/10002');
        $this->assertStringContainsString('instructions_arrived: ' . gmdate('Y-m-d') . "\n", $meta);
        $this->assertStringNotContainsString('instructions_missing', $meta);
        $this->assertStringContainsString('[lego/10002] new instructions arrived from lego.com', $this->logText());
        $this->assertArrayNotHasKey('new_instructions', $this->lib->list()[0], 'no "New instructions" badge (#228)');

        // a set that had its instructions all along is not "new"
        $this->downloader()->download(SetId::parse('10001'));
        $this->assertStringNotContainsString('instructions_arrived', $this->setTxt('lego/10001'));
    }

    public function testInOrder(): void
    {
        $this->assertSame(['b.pdf', 'a.pdf', 'c.pdf', 'scans.pdf'], Downloader::inOrder(['a.pdf', 'b.pdf', 'c.pdf', 'scans.pdf'], ['x.png', 'b.pdf', 'a.pdf', 'c.pdf']));
        $this->assertSame(['a.pdf', 'z.pdf'], Downloader::inOrder(['a.pdf', 'z.pdf'], []));
    }

    public function testDownloadAgainKeepsTheUsersNameSoldAndAddedDate(): void
    {
        $this->file('10002/name.txt', 'My car');
        $this->file('10002/sold.txt', '2026-01-01');
        $r = $this->downloader()->download(SetId::parse('10002'));
        $this->assertTrue($r['ok']);
        $meta = (string) file_get_contents("{$this->dir}/10002/set.txt");
        $this->assertStringContainsString("name: My car\n", $meta);
        $this->assertStringContainsString("sold: 2026-01-01\n", $meta);
        $this->assertFileExists("{$this->dir}/10002/6000011.pdf");
        $this->assertSame('My car', $this->lib->list()[0]['title']);
    }

    public function testPlaceholderNameIsReplaced(): void
    {
        $this->file('sets/lego/10006/set.txt', "name: Set 10006\ninstruction: old.pdf\n");
        $this->file('sets/lego/10006/old.pdf');
        $this->assertTrue($this->downloader()->download(SetId::parse('10006'))['ok']);
        $meta = (string) file_get_contents("{$this->dir}/sets/lego/10006/set.txt");
        $this->assertStringContainsString("name: Only In Og Title\n", $meta);
        $this->assertStringContainsString("instruction: old.pdf\ninstruction: 6000061.pdf\n", $meta);
    }

    public function testPdfsAlreadyInTheFolderStayShownWhenNewOnesComeIn(): void
    {
        // a set.txt without instruction lines shows every PDF of the folder; the lines must not hide them
        $this->file('sets/lego/10002/set.txt', "name: Mine\n");
        $this->file('sets/lego/10002/old.pdf', '%PDF');
        $this->assertTrue($this->downloader()->download(SetId::parse('10002'))['ok']);
        $this->assertStringContainsString("instruction: old.pdf\ninstruction: 6000011.pdf\n", $this->setTxt('lego/10002'));
        $this->assertCount(2, $this->lib->list()[0]['instructions']);
    }

    public function testPartialFailureKeepsTheSetAndReports(): void
    {
        $r = $this->downloader()->download(SetId::parse('10003'));
        $this->assertSame(['ok' => false, 'error' => '1 of 5 files failed', 'downloaded' => 4, 'failed' => 1, 'no_instructions' => false, 'source' => 'lego.com'], $r);
        $this->assertStringContainsString('ERROR: ' . SimServer::url() . '/cdn/product-assets/product.bi.core.pdf/6000022.pdf: HTTP 404', $this->logText());
        $this->assertSame('Half Broken Set', $this->lib->list()[0]['title']);
    }

    public function testFailuresLeaveNoSet(): void
    {
        $cases = [
            '10007' => 'all downloads failed',
            '99999' => 'HTTP 404',
            '10005' => 'HTTP 500',
            'nanoblock/NBH-1' => 'lego.com only has LEGO sets',
        ];
        foreach ($cases as $id => $error) {
            $r = $this->downloader()->download(SetId::parse((string) $id));
            $this->assertFalse($r['ok'], (string) $id);
            $this->assertStringContainsString($error, (string) $r['error']);
        }
        $this->assertSame([], $this->lib->list());
        $this->assertStringContainsString('[lego/10007] ERROR: all downloads failed', $this->logText());
        $this->assertSame([], array_values(array_diff(scandir("{$this->dir}/sets/lego"), ['.', '..'])));
    }

    public function testMissingDataFolder(): void
    {
        $lib = new Library("{$this->dir}/missing");
        $http = new HttpClient(1, 0);
        $r = (new Downloader($lib, new LegoSource($http, SimServer::url()), $http, $this->log))->download(SetId::parse('10001'));
        $this->assertStringContainsString('does not exist', (string) $r['error']);
    }

    public function testUnwritableDataFolder(): void
    {
        $this->file('sets', 'not a folder');
        $r = $this->downloader()->download(SetId::parse('10001'));
        $this->assertStringContainsString('cannot create', (string) $r['error']);
    }

    public function testTargetThatIsAFileIsNotOverwritten(): void
    {
        $this->file('sets/lego/10002', 'a file in the way');
        $r = $this->downloader()->download(SetId::parse('10002'));
        $this->assertStringContainsString('cannot move the download', (string) $r['error']);
        $this->assertSame('a file in the way', file_get_contents("{$this->dir}/sets/lego/10002"));
    }

    public function testUnwritableExistingSet(): void
    {
        if (self::isRoot()) {
            $this->markTestSkipped('root can write everywhere');
        }
        $this->file('sets/lego/10002/set.txt', "name: x\n");
        chmod("{$this->dir}/sets/lego/10002", 0555);
        $r = $this->downloader()->download(SetId::parse('10002'));
        $this->assertStringContainsString('cannot write', (string) $r['error']);
    }

    public function testSetTxtThatCannotBeReplaced(): void
    {
        mkdir("{$this->dir}/sets/lego/10002/set.txt/blocked", 0777, true);
        $r = $this->downloader()->download(SetId::parse('10002'));
        $this->assertStringContainsString('/set.txt', (string) $r['error']);
    }

    public function testThePictureOfTheSourceIsTheCoverWhateverItsName(): void
    {
        $source = new class (SimServer::url()) implements Source {
            public function __construct(private string $base)
            {
            }

            public function name(): string
            {
                return 'lego.com';
            }

            public function lookup(SetId $id): SourceResult
            {
                $pdf = $this->base . '/pdf/10032/6000321.pdf';
                $front = $this->base . '/legocdn/live/cdn/cs/catalog/assets/blt1/1/2007_10032_front.png';
                $gone = $this->base . '/nothing/here.png';
                return $id->number === '10032'
                    ? new SourceResult('Front', 'x', [$pdf, $front], null, [$front])
                    : new SourceResult('Gone', 'x', [$pdf, $gone], null, [$gone]);
            }
        };
        $this->downloader($source)->download(SetId::parse('10032'));
        $this->assertStringContainsString("image: 2007_10032_front.png\n", $this->setTxt('lego/10032'));
        $this->downloader($source)->download(SetId::parse('10031'));
        $this->assertStringNotContainsString('image:', $this->setTxt('lego/10031'), 'the picture did not arrive');
    }

    public function testSourceWithoutNameAndPictures(): void
    {
        $source = new class (SimServer::url()) implements Source {
            public function __construct(private string $base)
            {
            }

            public function name(): string
            {
                return 'manual-test';
            }

            public function lookup(SetId $id): SourceResult
            {
                return new SourceResult(null, 'local', [$this->base . '/cdn/product-assets/product.bi.core.pdf/6000001.pdf']);
            }
        };
        $this->assertTrue($this->downloader($source)->download(SetId::parse('custom/my-build'))['ok']);
        $set = $this->lib->list()[0];
        $this->assertSame('custom/my-build', $set['id']);
        $this->assertSame('Set my-build', $set['title']);
        $this->assertNull($set['image']);
        $this->assertStringContainsString('source: manual-test', (string) file_get_contents("{$this->dir}/sets/custom/my-build/set.txt"));
    }

    /** The catalog file of synthetic sets whose pictures are served by the simulator. */
    private function catalog(string $rows): RebrickableSets
    {
        $sim = SimServer::url() . '/cdn/product-assets/product.img.pri';
        $file = $this->file('catalog/rebrickable/sets.csv', "set_num,name,year,theme_id,num_parts,img_url\n" . str_replace('SIM', $sim, $rows));
        return new RebrickableSets($file);
    }

    /** The whole chain against the simulator; the scans only when asked. */
    private function chain(bool $scans = false, ?RebrickableSets $catalog = null): Downloader
    {
        $sim = SimServer::url();
        $config = Config::load([
            'STUDSTASH_DATA_DIR' => $this->dir,
            'STUDSTASH_LEGO_BASE_URL' => $sim, 'STUDSTASH_CATALOG_PICTURES_BASE_URL' => SimServer::url() . '/fallback-sets',
            'STUDSTASH_SOURCES_ARCHIVE_ORG_BASE_URL' => $sim,
            'STUDSTASH_SOURCES_BRICKINSTRUCTIONS_BASE_URL' => $sim,
            'STUDSTASH_SOURCES_BRICKINSTRUCTIONS' => $scans ? '1' : '0',
            'STUDSTASH_HTTP_DELAY_MS' => '0',
        ]);
        $http = new HttpClient(5, 0);
        return new Downloader($this->lib, SourceChain::fromConfig($config, $http, $this->log) ?? $this->fail('no chain'), $http, $this->log, $catalog);
    }

    private function setTxt(string $id): string
    {
        return (string) file_get_contents("{$this->dir}/sets/$id/set.txt");
    }

    public function testRetiredSetIsKeptWithoutInstructions(): void
    {
        $r = $this->downloader()->download(SetId::parse('10004'));
        $this->assertSame(['ok' => true, 'error' => null, 'downloaded' => 0, 'failed' => 0, 'no_instructions' => true, 'source' => 'lego.com'], $r);
        $meta = $this->setTxt('lego/10004');
        $this->assertStringContainsString("name: Retired Set\n", $meta);
        $this->assertStringContainsString('instructions_missing: ' . gmdate('Y-m-d') . "\n", $meta);
        $this->assertStringContainsString("source: lego.com\n", $meta);
        $set = $this->lib->list()[0];
        $this->assertTrue($set['no_instructions']);
        $this->assertSame([], $set['instructions']);
        $this->assertSame('lego.com', $set['source']);
        $this->assertSame('https://archive.org/search?query=lego+10004', $set['where_to_look'][5]['url']);
        $this->assertStringContainsString("[lego/10004] no instructions found, kept the set with what is known — 0 ok, 0 failed — 'Retired Set'", $this->logText());
    }

    public function testArchiveOrgBringsThePdfAndTheFileNameIsMadeSafe(): void
    {
        $r = $this->chain()->download(SetId::parse('6081'));
        $this->assertSame(['ok' => true, 'error' => null, 'downloaded' => 1, 'failed' => 0, 'no_instructions' => false, 'source' => 'archive.org'], $r);
        $this->assertFileExists("{$this->dir}/sets/lego/6081/Old_Harbor_6081.pdf");
        $meta = $this->setTxt('lego/6081');
        $this->assertStringContainsString("name: LEGO 6081 Old Harbor\n", $meta);
        $this->assertStringContainsString("instruction: Old_Harbor_6081.pdf\n", $meta);
        $this->assertStringContainsString("source: archive.org\nsource_url: " . SimServer::url() . "/details/lego-6081-old-harbor\n", $meta);
        $this->assertStringNotContainsString('instructions_missing', $meta);
        $this->assertStringContainsString('[lego/6081] ERROR: lego.com: failed to fetch', $this->logText());
        $this->assertStringContainsString('[lego/6081] found on archive.org: 1 asset URLs, 0 page scans', $this->logText());
    }

    public function testPicturesOfLegoComAndInstructionsOfArchiveOrg(): void
    {
        $this->assertTrue($this->chain()->download(SetId::parse('10008'))['ok']);
        $meta = $this->setTxt('lego/10008');
        $this->assertStringContainsString("name: Pictures Only\n", $meta);
        $this->assertStringContainsString("image: 10008_Prod.jpg\n", $meta);
        $this->assertStringContainsString("instruction: lego-10008.pdf\n", $meta);
        $this->assertStringContainsString("source: archive.org\n", $meta);
    }

    public function testScansBecomeABooklet(): void
    {
        $r = $this->chain(true)->download(SetId::parse('6082'));
        $this->assertSame(['ok' => true, 'error' => null, 'downloaded' => 3, 'failed' => 0, 'no_instructions' => false, 'source' => 'brickinstructions.com'], $r);
        $folder = "{$this->dir}/sets/lego/6082";
        $this->assertSame(['scan-001.jpg', 'scan-002.jpg', 'scan-003.jpg', 'scans.jpg', 'scans.pdf', 'set.txt', 'thumbs'], array_values(array_diff(scandir($folder), ['.', '..'])));
        $this->assertStringContainsString('/Count 3', (string) file_get_contents("$folder/scans.pdf"));
        $meta = $this->setTxt('lego/6082');
        $this->assertStringContainsString("name: Old Windmill\n", $meta);
        $this->assertStringContainsString("image: scans.jpg\ninstruction: scans.pdf\n", $meta);
        $this->assertStringContainsString("source: brickinstructions.com\n", $meta);
        $this->assertStringContainsString("scan_pages: 3\n", $meta);
        $set = $this->lib->list()[0];
        $this->assertSame(['/downloads/sets/lego/6082/scans.pdf'], array_column($set['instructions'], 'pdf'));
        $this->assertSame(['/downloads/sets/lego/6082/scans.jpg'], array_column($set['instructions'], 'thumb'));
        $this->assertStringContainsString('[lego/6082] made a booklet of 3 scanned pages', $this->logText());
    }

    public function testScansAreOffUnlessSwitchedOn(): void
    {
        $r = $this->chain()->download(SetId::parse('6082'));
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('no source knows this set', (string) $r['error']);
        $this->assertSame([], $this->lib->list());
    }

    public function testAMissingScanIsReportedAndTheRestKept(): void
    {
        $r = $this->chain(true)->download(SetId::parse('6089'));
        $this->assertSame(['ok' => false, 'error' => '1 of 3 files failed', 'downloaded' => 2, 'failed' => 1, 'no_instructions' => false, 'source' => 'brickinstructions.com'], $r);
        $this->assertStringContainsString('/Count 2', (string) file_get_contents("{$this->dir}/sets/lego/6089/scans.pdf"));
    }

    public function testScansThatAreNoJpegsMakeNoBooklet(): void
    {
        $r = $this->chain(true)->download(SetId::parse('6090'));
        $this->assertTrue($r['ok']);
        $this->assertTrue($r['no_instructions']);
        $this->assertFileDoesNotExist("{$this->dir}/sets/lego/6090/scans.pdf");
        $this->assertStringContainsString('instructions_missing: ', $this->setTxt('lego/6090'));
        $this->assertStringContainsString('ERROR: the page scans are not usable JPEG files', $this->logText());
    }

    public function testChainFailuresLeaveNoSet(): void
    {
        $cases = ['6085' => 'item lego-6085-no-pdf has no PDF', '6088' => 'all downloads failed', '6091' => 'metadata answer is not JSON', '6092' => 'no page scans on'];
        foreach ($cases as $id => $error) {
            $r = $this->chain(true)->download(SetId::parse((string) $id));
            $this->assertFalse($r['ok'], (string) $id);
            $this->assertStringContainsString($error, (string) $r['error']);
        }
        $this->assertSame([], $this->lib->list());
        $this->assertSame([], array_values(array_diff(scandir("{$this->dir}/sets/lego"), ['.', '..'])));
    }

    public function testNoInstructionsAnywhereKeepsTheNameThroughTheChain(): void
    {
        $r = $this->chain(true)->download(SetId::parse('6083'));
        $this->assertTrue($r['ok']);
        $this->assertTrue($r['no_instructions']);
        $this->assertSame('Old Lighthouse', $this->lib->list()[0]['title']);
    }

    public function testADownloadWithoutInstructionsKeepsWhatTheSetHas(): void
    {
        $this->file('sets/lego/6083/set.txt', "name: Mine\nsource: manual\ninstruction: a.pdf\n");
        $this->file('sets/lego/6083/a.pdf', '%PDF');
        $r = $this->downloader()->download(SetId::parse('6083'));
        $this->assertFalse($r['no_instructions']);
        $this->assertSame("name: Mine\nsource: manual\ninstruction: a.pdf\nid: lego/6083\nbrand: lego\nnumber: 6083\nshop_url: https://www.lego.com/de-de/product/6083\nadded: " . gmdate('Y-m-d') . "\nupdated: " . gmdate('Y-m-d') . "\n", $this->setTxt('lego/6083'));
    }

    public function testFileNamesAreSafeAndUnique(): void
    {
        $used = [];
        $this->assertSame('a.pdf', Downloader::fileName('https://h/x/a.pdf?v=1', $used));
        $this->assertSame('2-a.pdf', Downloader::fileName('https://other/a.pdf', $used));
        $this->assertSame('3-a.pdf', Downloader::fileName('https://other/a.pdf', $used));
        $this->assertSame('Old_Harbor_6081_.pdf', Downloader::fileName('https://h/Old%20Harbor%20%286081%29.pdf', $used));
        $this->assertSame('_x.pdf', Downloader::fileName('https://h/a/..%2Fx.pdf', $used));
        $this->assertSame('file', Downloader::fileName('https://h/', $used));
    }

    public function testAVariantKeepsItsFolderAndTheCatalogFillsInYearAndPieces(): void
    {
        $catalog = $this->catalog("6080-1,Old Castle,1984,1,600,SIM/6080_cat.jpg\n6080-2,Old Castle Again,1990,1,610,SIM/6080_cat2.jpg\n");
        $http = new HttpClient(5, 0);
        $r = (new Downloader($this->lib, new LegoSource($http, SimServer::url()), $http, $this->log, $catalog))->download(SetId::parse('6080-2'));
        $this->assertTrue($r['ok']);
        $meta = $this->setTxt('lego/6080-2');
        $this->assertStringContainsString("id: lego/6080-2\nbrand: lego\nnumber: 6080-2\n", $meta);
        $this->assertStringContainsString("name: Old Castle\n", $meta, 'the source names it, the catalog only fills gaps');
        $this->assertStringContainsString("year: 1990\npieces: 610\n", $meta);
        // #217: the catalog's picture of the built set is the main picture, lego.com's stays as a second one
        $this->assertFileExists("{$this->dir}/sets/lego/6080-2/catalog-image.png", 'the catalog\'s .jpg is a PNG and stored as one');
        $this->assertStringContainsString("image: catalog-image.png\n", $meta);
        $this->assertStringContainsString("image_source: rebrickable\nimage_url: " . SimServer::url() . "/cdn/product-assets/product.img.pri/6080_cat2.jpg\n", $this->setTxt('lego/6080-2'));
        $this->assertFileExists("{$this->dir}/sets/lego/6080-2/6080_Prod.jpg");
    }

    public function testTheUsersYearIsNotOverwritten(): void
    {
        $this->file('sets/lego/10002-1/set.txt', "name: Mine\nyear: 1999\n");
        $catalog = $this->catalog("10002-1,Tiny Car,2005,1,50,SIM/x.jpg\n");
        $http = new HttpClient(5, 0);
        (new Downloader($this->lib, new LegoSource($http, SimServer::url()), $http, $this->log, $catalog))->download(SetId::parse('10002-1'));
        $this->assertStringContainsString("year: 1999\n", $this->setTxt('lego/10002-1'));
        $this->assertStringContainsString("pieces: 50\n", $this->setTxt('lego/10002-1'));
    }

    public function testASetOnlyTheCatalogKnowsIsKeptWithItsPicture(): void
    {
        $catalog = $this->catalog("6085-1,Old Dock,1985,1,250,SIM/6085_cat.jpg\n");
        $r = $this->chain(true, $catalog)->download(SetId::parse('6085'));
        $this->assertSame(['ok' => true, 'error' => null, 'downloaded' => 0, 'failed' => 0, 'no_instructions' => true, 'source' => 'rebrickable-catalog'], $r);
        $meta = $this->setTxt('lego/6085');
        $this->assertStringContainsString("name: Old Dock\n", $meta);
        $this->assertStringContainsString("image: catalog-image.png\n", $meta);
        $this->assertStringContainsString("year: 1985\npieces: 250\n", $meta);
        $this->assertStringContainsString('instructions_missing: ', $meta);
        $this->assertFileExists("{$this->dir}/sets/lego/6085/catalog-image.png");
        $this->assertStringContainsString("[lego/6085] no source has the set, using the catalog entry 'Old Dock'", $this->logText());
        $this->assertStringContainsString('/downloads/sets/lego/6085/catalog-image.png', $this->lib->list()[0]['image']);
    }

    public function testTheCatalogPictureIsTheCoverOfAScannedBooklet(): void
    {
        $catalog = $this->catalog("6082-1,Old Windmill,1984,1,300,SIM/6082_cat.png\n");
        $this->assertTrue($this->chain(true, $catalog)->download(SetId::parse('6082'))['ok']);
        $meta = $this->setTxt('lego/6082');
        $this->assertStringContainsString("image: catalog-image.png\ninstruction: scans.pdf\n", $meta);
        $this->assertStringContainsString("source: brickinstructions.com\n", $meta);
    }

    public function testAMissingCatalogPictureDoesNotFailTheDownload(): void
    {
        $catalog = $this->catalog("6083-1,Old Lighthouse,1983,1,100,SIM/6000022.pdf\n");
        $r = $this->chain(false, $catalog)->download(SetId::parse('6083'));
        $this->assertTrue($r['ok']);
        $this->assertFileDoesNotExist("{$this->dir}/sets/lego/6083/catalog-image.jpg");
        $this->assertStringContainsString('ERROR: catalog picture ' . SimServer::url() . '/cdn/product-assets/product.img.pri/6000022.pdf: HTTP 404', $this->logText());
        $this->assertStringNotContainsString('image:', $this->setTxt('lego/6083'));
    }

    public function testTheRebrickablePictureIsPreferredToTheBox(): void
    {
        $catalog = $this->catalog("10031-1,Json Tree House,2026,1,90,SIM/10031_cat.jpg\n");
        $http = new HttpClient(5, 0);
        $downloader = new Downloader($this->lib, new LegoSource($http, SimServer::url()), $http, $this->log, $catalog, 'en-gb');
        $this->assertTrue($downloader->download(SetId::parse('10031'))['ok']);
        $meta = $this->setTxt('lego/10031');
        $this->assertStringContainsString("image: catalog-image.png\n", $meta);
        $this->assertStringContainsString("image_source: rebrickable\n", $meta);
        $this->assertStringContainsString("shop_url: https://www.lego.com/en-gb/product/10031\n", $meta);
        $this->assertFileExists("{$this->dir}/sets/lego/10031/10031_Box1_v29.png", 'the box stays as a second picture');

        // downloaded again: the picture is not fetched again, a shop address replaced by hand stays
        $this->lib->change('lego/10031', fn ($m) => $m->set('shop_url', 'https://www.lego.com/en-gb/product/lloyds-tree-house-10031'));
        $before = (string) file_get_contents($this->log->file);
        $this->assertTrue($downloader->download(SetId::parse('10031'))['ok']);
        $again = substr((string) file_get_contents($this->log->file), strlen($before));
        $this->assertStringNotContainsString('10031_cat.jpg', $again);
        $meta = $this->setTxt('lego/10031');
        $this->assertStringContainsString("image: catalog-image.png\n", $meta);
        $this->assertStringContainsString('image_url: ' . SimServer::url() . '/cdn/product-assets/product.img.pri/10031_cat.jpg', $meta);
        $this->assertStringContainsString("shop_url: https://www.lego.com/en-gb/product/lloyds-tree-house-10031\n", $meta);
    }

    public function testAMainPictureChosenByHandIsNeverReplaced(): void
    {
        $this->file('sets/lego/10031/set.txt', "name: Tree\nimage: 10031_Box1_v29.png\nimage_chosen: 2026-12-20\n");
        $this->file('sets/lego/10031/10031_Box1_v29.png', 'png');
        $catalog = $this->catalog("10031-1,Json Tree House,2026,1,90,SIM/10031_cat.jpg\n");
        $http = new HttpClient(5, 0);
        (new Downloader($this->lib, new LegoSource($http, SimServer::url()), $http, $this->log, $catalog))->download(SetId::parse('10031'));
        $meta = $this->setTxt('lego/10031');
        $this->assertStringContainsString("image: 10031_Box1_v29.png\nimage_chosen: 2026-12-20\n", $meta);
        $this->assertFileExists("{$this->dir}/sets/lego/10031/catalog-image.png", 'fetched, in the gallery, but not the main picture');

        // a set photo the set has already is not replaced by a box picture either
        $this->file('sets/lego/10034/set.txt', "name: Dragon\nimage: 10034_Prod.jpg\n");
        $this->file('sets/lego/10034/10034_Prod.jpg', 'jpg');
        $this->downloader()->download(SetId::parse('10034'));
        $this->assertStringContainsString("image: 10034_Prod.jpg\n", $this->setTxt('lego/10034'));
    }

    public function testASetTheCatalogDoesNotListYetGetsThePictureAtTheUsualAddress(): void
    {
        $catalog = $this->catalog("6080-1,Old Castle,1984,1,600,SIM/6080_cat.jpg\n");
        $http = new HttpClient(5, 0);
        $base = SimServer::url() . '/media/sets';
        (new Downloader($this->lib, new LegoSource($http, SimServer::url()), $http, $this->log, $catalog, 'de-de', $base))->download(SetId::parse('10034'));
        $meta = $this->setTxt('lego/10034');
        $this->assertStringContainsString("image: catalog-image.png\n", $meta);
        $this->assertStringContainsString("image_source: rebrickable\nimage_url: $base/10034-1.jpg\n", $meta);

        // not there (yet): the box, and no error
        (new Downloader($this->lib, new LegoSource($http, SimServer::url()), $http, $this->log, $catalog, 'de-de', SimServer::url() . '/fallback-sets'))->download(SetId::parse('10031'));
        $this->assertStringContainsString("image: 10031_Box1_v29.png\n", $this->setTxt('lego/10031'));
        $this->assertStringContainsString('[lego/10031] no Rebrickable set picture at ' . SimServer::url() . '/fallback-sets/10031-1.jpg: HTTP 404', $this->logText());

        // no guess without an installed catalog, or for a number the catalog knows without a picture
        $none = new Downloader($this->lib, new LegoSource($http, SimServer::url()), $http, $this->log, new RebrickableSets("{$this->dir}/none.csv"), 'de-de', $base);
        $none->download(SetId::parse('10032'));
        $this->assertStringNotContainsString('/media/sets/10032', $this->logText());
        $this->assertFileDoesNotExist("{$this->dir}/sets/lego/10032/catalog-image.png");
    }

    public function testAnOldSetOnLegoComsGenericPageIsKeptFromTheCatalog(): void
    {
        // #225: 2847 answered with a generic page and ended as "not found" although the catalog knows it
        $catalog = $this->catalog("6093-1,Old Saucer,1979,1,45,SIM/6093_cat.jpg\n");
        $r = $this->chain(false, $catalog)->download(SetId::parse('6093'));
        $this->assertSame(['ok' => true, 'error' => null, 'downloaded' => 0, 'failed' => 0, 'no_instructions' => true, 'source' => 'rebrickable-catalog'], $r);
        $meta = $this->setTxt('lego/6093');
        $this->assertStringContainsString("name: Old Saucer\n", $meta);
        $this->assertStringContainsString("image: catalog-image.png\n", $meta);
        $this->assertStringContainsString('instructions_missing: ' . gmdate('Y-m-d') . "\n", $meta);
        $this->assertStringNotContainsString('Building Instructions', $meta, 'never the generic og:title');
        $this->assertStringContainsString('[lego/6093] lego.com: does not know the set', $this->logText());
        $this->assertStringContainsString("[lego/6093] no source has the set, using the catalog entry 'Old Saucer'", $this->logText());
        $this->assertTrue($this->lib->list()[0]['no_instructions']);

        // the scans come later (switched on, or on the person's click): the set keeps its name and gets them
        $again = $this->chain(true, $catalog)->download(SetId::parse('6093'));
        $this->assertSame(['ok' => true, 'no_instructions' => false, 'source' => 'brickinstructions.com'], array_intersect_key($again, ['ok' => 1, 'no_instructions' => 1, 'source' => 1]));
        $meta = $this->setTxt('lego/6093');
        $this->assertStringContainsString("name: Old Saucer\n", $meta);
        $this->assertStringContainsString("instruction: scans.pdf\n", $meta);
        $this->assertStringContainsString('instructions_arrived: ', $meta);
        $this->assertStringNotContainsString('instructions_missing', $meta);
    }

    public function testAGenericPageWithoutACatalogEntryIsNotFound(): void
    {
        $r = $this->chain()->download(SetId::parse('6093'));
        $this->assertFalse($r['ok']);
        $this->assertStringStartsWith('no source knows this set', (string) $r['error']);
        $this->assertSame('not_found', \Studstash\Api::errorKind((string) $r['error']));
        $this->assertSame([], $this->lib->list());
    }

    public function testAnEmptyAnswerOfASingleSourceFallsBackToTheCatalog(): void
    {
        $empty = new class implements Source {
            public function name(): string
            {
                return 'empty';
            }

            public function lookup(SetId $id): SourceResult
            {
                return new SourceResult(null, 'http://x', []);
            }
        };
        $r = $this->downloader($empty)->download(SetId::parse('6093'));
        $this->assertSame('no asset URLs found: set may be retired or the page format changed', $r['error']);
        $http = new HttpClient(5, 0);
        $kept = (new Downloader($this->lib, $empty, $http, $this->log, $this->catalog("6093-1,Old Saucer,1979,1,45,SIM/6093_cat.jpg\n")))->download(SetId::parse('6093'));
        $this->assertSame([true, true, 'rebrickable-catalog'], [$kept['ok'], $kept['no_instructions'], $kept['source']]);
        $this->assertStringContainsString('[lego/6093] found on empty: nothing about the set', $this->logText());
    }

    public function testAnExistingFolderKeepsItsNameWhenTheCatalogStepsIn(): void
    {
        // a folder of an earlier version, without the fields of #212 and #217
        $this->file('sets/lego/6093/set.txt', "name: My saucer\nadded: 2026-01-01\n");
        $catalog = $this->catalog("6093-1,Old Saucer,1979,1,45,SIM/6093_cat.jpg\n");
        $this->assertTrue($this->chain(false, $catalog)->download(SetId::parse('6093'))['ok']);
        $this->assertSame('My saucer', $this->lib->list()[0]['title']);
    }
}
