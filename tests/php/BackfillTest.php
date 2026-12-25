<?php

declare(strict_types=1);

namespace Studstash\Tests;

use Studstash\Backfill;
use Studstash\BackfillState;
use Studstash\Config;
use Studstash\Downloader;
use Studstash\HttpClient;
use Studstash\Library;
use Studstash\Log;
use Studstash\Migrator;
use Studstash\RebrickableSets;
use Studstash\SourceChain;

/** Sets of every earlier format, migrated and then backfilled against the source simulator. */
final class BackfillTest extends TestCase
{
    private Library $lib;
    private Log $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new Log("{$this->dir}/studstash.log");
        $this->lib = new Library($this->dir, '/downloads', $this->log);
    }

    private function backfill(int $retryDays = 30): Backfill
    {
        $sim = SimServer::url();
        $config = Config::load([
            'STUDSTASH_DATA_DIR' => $this->dir,
            'STUDSTASH_LEGO_BASE_URL' => $sim, 'STUDSTASH_CATALOG_PICTURES_BASE_URL' => SimServer::url() . '/fallback-sets',
            'STUDSTASH_SOURCES_ARCHIVE_ORG_BASE_URL' => $sim,
            'STUDSTASH_HTTP_DELAY_MS' => '0',
        ]);
        $http = new HttpClient(5, 0);
        $catalog = new RebrickableSets("{$this->dir}/catalog/rebrickable/sets.csv");
        $chain = SourceChain::fromConfig($config, $http, $this->log) ?? $this->fail('no chain');
        return new Backfill($this->lib, new Downloader($this->lib, $chain, $http, $this->log, $catalog), $catalog, $this->log, 0, $retryDays);
    }

    private function logText(): string
    {
        return (string) @file_get_contents($this->log->file);
    }

    private function setTxt(string $id): string
    {
        return (string) file_get_contents("{$this->dir}/sets/$id/set.txt");
    }

    /** One set per format: v2 name.txt, v1 data.json, v0 only files, new format. */
    private function collection(): void
    {
        $this->file('catalog/rebrickable/sets.csv', "set_num,name,year,theme_id,num_parts,img_url\n"
            . "6081-1,Old Harbor,1985,1,250,\n6085-1,Old Dock,1986,1,90,\n6080-1,Old Castle,1984,1,600,\n6080-2,Old Castle Again,1990,1,610,\n");
        // v2, renamed by the person, sold, nothing downloaded yet
        $this->file('10002/name.txt', 'My car');
        $this->file('10002/sold.txt', '2026-01-01');
        // v1, complete: instructions and a picture
        $this->file('10001/data.json', self::dataJson(['de-de' => ['display_title' => 'Mein Flugzeug']], [['building_instructions' => [['file' => ['url' => 'https://x/6000001.pdf'], 'sequence' => ['element' => 1]]]]]));
        $this->file('10001/6000001.pdf', '%PDF-1.4');
        $this->file('10001/10001_Prod.jpg', 'jpg');
        // v0, only a PDF that lego.com no longer has; the catalog knows the name
        $this->file('6081/6000099.pdf', '%PDF-1.4');
        // v0, only a stray picture, no source has instructions
        $this->file('6083/6083_Prod.jpg', 'jpg');
        // new format, an empty folder that only the catalog knows
        $this->file('sets/lego/6085/set.txt', "name: Set 6085\n");
        // other brand: nothing to look up
        $this->file('sets/nanoblock/NBH-1/set.txt', "name: Bird\nsource: manual\n");
        // a bare number the catalog knows under two variants
        $this->file('sets/lego/6080/set.txt', "name: Castle\ninstruction: a.pdf\nimage: a.jpg\n");
        $this->file('sets/lego/6080/a.pdf', '%PDF');
        $this->file('sets/lego/6080/a.jpg', 'jpg');
        (new Migrator($this->lib, $this->log))->run();
    }

    public function testEveryFormatIsBackfilledAndUserEditsSurvive(): void
    {
        $this->collection();
        $r = $this->backfill()->run();
        $this->assertSame(['running' => false, 'checked' => 7, 'changed' => 6, 'skipped' => 0], $r);

        // renamed, sold: kept; instructions and picture came in
        $meta = $this->setTxt('lego/10002');
        $this->assertStringContainsString("name: My car\n", $meta);
        $this->assertStringContainsString("sold: 2026-01-01\n", $meta);
        $this->assertStringContainsString("instruction: 6000011.pdf\n", $meta);
        $this->assertFileExists("{$this->dir}/sets/lego/10002/10002_Prod.png");

        // complete set: nothing asked
        $this->assertStringNotContainsString('[lego/10001] backfill: no', $this->logText());
        $this->assertStringContainsString("name: Mein Flugzeug\n", $this->setTxt('lego/10001'));

        // the placeholder name is replaced, year and pieces filled, the old PDF kept, the archive's added
        $meta = $this->setTxt('lego/6081');
        $this->assertStringContainsString("name: Old Harbor\n", $meta);
        $this->assertStringContainsString("year: 1985\npieces: 250\n", $meta);
        $this->assertStringContainsString('instruction: 6000099.pdf', $meta);
        $this->assertStringContainsString('source: archive.org', $meta);

        // no source has instructions: remembered on the set, name from lego.com
        $meta = $this->setTxt('lego/6083');
        $this->assertStringContainsString("name: Old Lighthouse\n", $meta);
        $this->assertStringContainsString('instructions_missing: ' . gmdate('Y-m-d'), $meta);

        // only the catalog knows it
        $meta = $this->setTxt('lego/6085');
        $this->assertStringContainsString("name: Old Dock\n", $meta);
        $this->assertStringContainsString("year: 1986\npieces: 90\n", $meta);
        $this->assertStringContainsString('instructions_missing: ', $meta);

        $this->assertSame("name: Bird\nsource: manual\nid: nanoblock/NBH-1\nbrand: nanoblock\nnumber: NBH-1\n", $this->setTxt('nanoblock/NBH-1'), 'only the missing id is added');

        $rows = (new BackfillState("{$this->dir}/backfill.tsv"))->read();
        $this->assertSame(
            ['lego/6080' => 'done', 'lego/6081' => 'done', 'lego/6083' => 'missing', 'lego/6085' => 'missing', 'lego/10001' => 'done', 'lego/10002' => 'done', 'nanoblock/NBH-1' => 'done'],
            array_map(fn (array $row): string => $row['status'], $rows),
        );
    }

    public function testASecondRunAsksNobodyAndIsQuiet(): void
    {
        $this->collection();
        $this->backfill()->run();
        $asked = substr_count($this->logText(), 'asking the sources');
        $r = $this->backfill()->run();
        $this->assertSame(['running' => false, 'checked' => 0, 'changed' => 0, 'skipped' => 7], $r);
        $this->assertSame($asked, substr_count($this->logText(), 'asking the sources'));
    }

    public function testInstructionsMissingForLongAreAskedAgain(): void
    {
        $this->collection();
        $this->backfill()->run();
        $state = new BackfillState("{$this->dir}/backfill.tsv");
        $rows = $state->read();
        $rows['lego/6083']['date'] = '2020-01-01';
        $state->write($rows);
        $r = $this->backfill()->run();
        $this->assertSame(1, $r['checked']);
        $this->assertSame(gmdate('Y-m-d'), $state->read()['lego/6083']['date']);
        $this->assertSame('missing', $state->read()['lego/6083']['status']);
    }

    public function testASetFlaggedMissingEarlierIsNotAskedAgainAtOnce(): void
    {
        $this->file('sets/lego/6083/set.txt', "name: Old Lighthouse\ninstructions_missing: " . gmdate('Y-m-d') . "\n");
        $r = $this->backfill()->run();
        $this->assertSame(1, $r['checked']);
        $this->assertStringNotContainsString('asking the sources', $this->logText());
        $this->assertSame('missing', (new BackfillState("{$this->dir}/backfill.tsv"))->read()['lego/6083']['status']);
    }

    public function testASetMarkedAsHavingNoInstructionsOnlineIsNeverAskedAgain(): void
    {
        $this->file('sets/lego/6083/set.txt', "name: Old Lighthouse\ninstructions_ignored: 2026-12-01\n");
        $r = $this->backfill()->run();
        $this->assertSame(1, $r['checked']);
        $this->assertStringNotContainsString('asking the sources', $this->logText());
        $this->assertStringNotContainsString('queued for the sources', $this->logText());
        $this->assertSame('done', (new BackfillState("{$this->dir}/backfill.tsv"))->read()['lego/6083']['status']);
    }

    public function testFailuresAreRetriedThenRemembered(): void
    {
        $this->file('99999/name.txt', 'Unknown to every source');
        (new Migrator($this->lib, $this->log))->run();
        $state = new BackfillState("{$this->dir}/backfill.tsv");
        $this->backfill()->run();
        $this->assertSame(['error', 1], [$state->read()['lego/99999']['status'], $state->read()['lego/99999']['attempts']]);
        $this->backfill()->run();
        $this->assertSame(2, $state->read()['lego/99999']['attempts']);
        $this->assertStringNotContainsString('instructions_missing', $this->setTxt('lego/99999'));
        $r = $this->backfill()->run();
        $this->assertSame(1, $r['changed']);
        $this->assertSame(['missing', 3], [$state->read()['lego/99999']['status'], $state->read()['lego/99999']['attempts']]);
        $this->assertStringContainsString('instructions_missing: ' . gmdate('Y-m-d'), $this->setTxt('lego/99999'));
        $this->assertStringContainsString("name: Unknown to every source\n", $this->setTxt('lego/99999'));
        $this->assertSame(0, $this->backfill()->run()['checked'], 'not retried forever');
        $this->assertStringContainsString('[lego/99999] backfill: attempt 3 failed: no source knows this set', $this->logText());
    }

    public function testASetWithInstructionsThatCannotGetAPictureIsLeftAlone(): void
    {
        $this->file('sets/lego/99999/set.txt', "name: Mine\ninstruction: a.pdf\n");
        $this->file('sets/lego/99999/a.pdf', '%PDF');
        for ($i = 0; $i < 3; $i++) {
            $this->backfill()->run();
        }
        $this->assertSame("name: Mine\ninstruction: a.pdf\nid: lego/99999\nbrand: lego\nnumber: 99999\n", $this->setTxt('lego/99999'));
        $this->assertSame('done', (new BackfillState("{$this->dir}/backfill.tsv"))->read()['lego/99999']['status']);
    }

    public function testResumesWithALimit(): void
    {
        $this->collection();
        $this->assertSame(3, $this->backfill()->run(3)['checked']);
        $this->assertCount(3, (new BackfillState("{$this->dir}/backfill.tsv"))->read());
        $second = $this->backfill()->run(3);
        $this->assertSame([3, 3], [$second['checked'], $second['skipped']]);
        $this->assertSame(1, $this->backfill()->run(3)['checked']);
        $this->assertSame(0, $this->backfill()->run()['checked']);
    }

    public function testAnotherRunHoldsTheLock(): void
    {
        $this->collection();
        if (!is_dir("{$this->dir}/locks")) {
            mkdir("{$this->dir}/locks", 0777, true);
        }
        $held = fopen("{$this->dir}/locks/backfill.lock", 'c');
        $this->assertTrue(flock($held, LOCK_EX));
        $r = $this->backfill()->run();
        $this->assertSame(['running' => true, 'checked' => 0, 'changed' => 0, 'skipped' => 0], $r);
        $this->assertTrue($this->backfill()->status()['running']);
        $this->assertStringContainsString('[backfill] already running', $this->logText());
        flock($held, LOCK_UN);
        $this->assertFalse($this->backfill()->status()['running']);
    }

    public function testStatusListsTheAmbiguousNumbersForThePerson(): void
    {
        $this->collection();
        $this->backfill()->run();
        $status = $this->backfill()->status();
        $this->assertSame(['lego/6080'], $status['ambiguous']);
        $this->assertSame(['done' => 5, 'missing' => 2, 'error' => 0], $status['counts']);
        $this->assertFalse($status['running']);
    }

    public function testMissingDataFolder(): void
    {
        $lib = new Library("{$this->dir}/nowhere", '/downloads', $this->log);
        $http = new HttpClient(1, 0);
        $backfill = new Backfill($lib, new Downloader($lib, new SourceChain([]), $http, $this->log), null, $this->log);
        $this->assertSame(['running' => false, 'checked' => 0, 'changed' => 0, 'skipped' => 0], $backfill->run());
        $this->assertStringContainsString("[backfill] ERROR: cannot use the data folder '{$this->dir}/nowhere'", $this->logText());
        $this->assertSame([], $backfill->status()['ambiguous']);
    }

    public function testFromConfigBuildsTheSameThing(): void
    {
        $config = Config::load(['STUDSTASH_DATA_DIR' => $this->dir, 'STUDSTASH_LEGO_BASE_URL' => SimServer::url(), 'STUDSTASH_CATALOG_PICTURES_BASE_URL' => SimServer::url() . '/fallback-sets', 'STUDSTASH_SOURCES_ARCHIVE_ORG' => '0', 'STUDSTASH_HTTP_DELAY_MS' => '0', 'STUDSTASH_BACKFILL_DELAY_MS' => '0']);
        $this->file('10002/name.txt', 'x');
        (new Migrator($this->lib, $this->log))->run();
        $config = Config::load(['STUDSTASH_QUEUE_AUTOSTART' => '0', 'STUDSTASH_DATA_DIR' => $this->dir, 'STUDSTASH_LEGO_BASE_URL' => SimServer::url(), 'STUDSTASH_CATALOG_PICTURES_BASE_URL' => SimServer::url() . '/fallback-sets', 'STUDSTASH_SOURCES_ARCHIVE_ORG' => '0', 'STUDSTASH_HTTP_DELAY_MS' => '0', 'STUDSTASH_BACKFILL_DELAY_MS' => '0']);
        $this->assertSame(1, Backfill::fromConfig($config, $this->log)->run()['checked']);
        // the download is a job of the queue; the worker does it and writes the outcome into the state
        $this->assertFileDoesNotExist("{$this->dir}/sets/lego/10002/6000011.pdf");
        $this->assertSame('queued', (new BackfillState("{$this->dir}/backfill.tsv"))->read()['lego/10002']['status']);
        $this->assertSame(1, \Studstash\QueueWorker::fromConfig($config, $this->log)->run()['done']);
        $this->assertFileExists("{$this->dir}/sets/lego/10002/6000011.pdf");
        $this->assertSame('done', (new BackfillState("{$this->dir}/backfill.tsv"))->read()['lego/10002']['status']);
    }
}
