<?php

declare(strict_types=1);

namespace Studstash\Tests;

use Studstash\Library;
use Studstash\Log;
use Studstash\SetId;

final class LibraryTest extends TestCase
{
    private Library $lib;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lib = new Library($this->dir, '/downloads', new Log("{$this->dir}/test.log"));
    }

    public function testBrandNamesComeFromTheBuiltInsAndTheBrandFiles(): void
    {
        $this->file('brands/sluban.txt', "name: Sluban\n");
        foreach (['nanoblock/NBH-1', 'sluban/S-1', 'ghost/G-1', 'lego/31099'] as $id) {
            $this->file("sets/$id/set.txt", "name: x\n");
        }
        $this->assertSame(['LEGO', 'ghost', 'Nanoblock', 'Sluban'], array_column($this->lib->list(), 'brand_name'));
    }

    public function testSetWithoutInstructionsSaysSoAndNamesWhereToLook(): void
    {
        $this->file('sets/lego/6083/set.txt', "name: Old Lighthouse\nsource: lego.com\ninstructions_missing: 2026-12-06\n");
        $this->file('sets/lego/6084/set.txt', "name: With PDF\nsource: archive.org\ninstruction: a.pdf\n");
        $this->file('sets/lego/6084/a.pdf');
        [$none, $has] = $this->lib->list();
        $this->assertTrue($none['no_instructions']);
        $this->assertSame('lego.com', $none['source']);
        $this->assertSame('https://lego.brickinstructions.com/lego_instructions/set/6083', end($none['where_to_look'])['url']);
        $this->assertFalse($has['no_instructions']);
        $this->assertSame([], $has['where_to_look']);
        $this->assertSame('archive.org', $has['source']);
    }

    private function fixtures(): void
    {
        // v1, legacy location
        $this->file('31099/data.json', self::dataJson(['de-de' => ['display_title' => 'Propellerflugzeug']]));
        $this->file('31099/31099_Prod.jpg');
        $this->file('31099/6308552.pdf');
        $this->file('31099/6308552.png');
        $this->file('31099/6309236.pdf');
        // v2, legacy location, sold
        $this->file('30640/name.txt', "Cute Pug\n");
        $this->file('30640/sold.txt', "2026-09-28\n");
        // new format
        $this->file('sets/lego/10001/set.txt', "id: lego/10001\nname: Sample Plane\nimage: missing.jpg\ninstruction: b.pdf\ninstruction: gone.pdf\nquantity: 2\n");
        $this->file('sets/lego/10001/a.pdf');
        $this->file('sets/lego/10001/b.pdf');
        $this->file('sets/lego/10001/10001_Prod.png');
        $this->file('sets/lego/6080-1/set.txt', "name:\n");
        $this->file('sets/nanoblock/NBH-1/set.txt', "name: Tiny Tower\nsold: soon\nimage: photo 1.jpg\n");
        $this->file('sets/nanoblock/NBH-1/photo 1.jpg');
        // not sets
        $this->file('sets/nanoblock/NBH-2/readme.doc');
        $this->file('sets/lego/abc/set.txt', "name: x\n");
        $this->file('sets/.tmp-1-abc/set.txt', "name: x\n");
        $this->file('random/a.pdf');
        $this->file('@eaDir/a.pdf');
        $this->file('123456789/a.pdf');
    }

    public function testListReadsEveryFormatAndLocation(): void
    {
        $this->fixtures();
        $sets = $this->lib->list();
        $this->assertSame(['lego/6080-1', 'lego/10001', 'lego/30640', 'lego/31099', 'nanoblock/NBH-1'], array_column($sets, 'id'));
        [$variant, $new, $v2, $v1, $nano] = $sets;

        $this->assertSame('Set 6080-1', $variant['title']);
        $this->assertSame('6080-1', $variant['number']);

        $this->assertSame('Sample Plane', $new['title']);
        $this->assertSame('/downloads/sets/lego/10001/10001_Prod.png', $new['image']);
        $this->assertSame([['pdf' => '/downloads/sets/lego/10001/b.pdf', 'extra' => false, 'thumb' => null, 'thumb_small' => null]], $new['instructions']);
        $this->assertSame(2, $new['quantity']);
        $this->assertFalse($new['legacy']);
        $this->assertCount(5, $new['links']);

        $this->assertSame('Cute Pug', $v2['title']);
        $this->assertTrue($v2['sold']);
        $this->assertSame('2026-09-28', $v2['sold_on']);
        $this->assertTrue($v2['legacy']);
        $this->assertNull($v2['image']);

        $this->assertSame('Propellerflugzeug', $v1['title']);
        $this->assertSame('/downloads/31099/31099_Prod.jpg', $v1['image']);
        $this->assertSame([
            ['pdf' => '/downloads/31099/6308552.pdf', 'extra' => false, 'thumb' => '/downloads/31099/6308552.png', 'thumb_small' => null],
            ['pdf' => '/downloads/31099/6309236.pdf', 'extra' => false, 'thumb' => null, 'thumb_small' => null],
        ], $v1['instructions']);
        $this->assertSame(1, $v1['quantity']);

        $this->assertSame('/downloads/sets/nanoblock/NBH-1/photo%201.jpg', $nano['image']);
        $this->assertTrue($nano['sold']);
        $this->assertNull($nano['sold_on']);
        $this->assertSame([], $nano['links']);
    }

    public function testNewLocationWinsOverAnOldFolderOfTheSameSet(): void
    {
        $this->file('31099/name.txt', 'Old');
        $this->file('sets/lego/31099/set.txt', "name: New\n");
        $sets = $this->lib->list();
        $this->assertSame(['New'], array_column($sets, 'title'));
        $this->assertStringContainsString('also in sets/lego/31099', (string) file_get_contents("{$this->dir}/test.log"));
    }

    public function testNewInstructionsShowForThirtyDays(): void
    {
        $now = (int) strtotime('2026-12-31 10:00:00 UTC');
        $this->assertSame('2026-12-02', Library::recent('2026-12-02', $now));
        $this->assertNull(Library::recent('2026-12-01', $now), 'thirty days and ten hours');
        $this->assertNull(Library::recent('soon', $now));
        $this->assertNull(Library::recent(null, $now));
    }

    public function testListOfAMissingFolderIsEmpty(): void
    {
        $this->assertSame([], (new Library("{$this->dir}/missing"))->list());
    }

    public function testDirOf(): void
    {
        $this->fixtures();
        $this->assertSame("{$this->dir}/31099", $this->lib->dirOf(SetId::parse('31099')));
        $this->assertSame("{$this->dir}/sets/lego/10001", $this->lib->dirOf(SetId::parse('10001')));
        $this->assertNull($this->lib->dirOf(SetId::parse('6080-2')));
        $this->assertNull($this->lib->dirOf(SetId::parse('nanoblock/31099')));
        $this->assertNull($this->lib->info("{$this->dir}/sets/nanoblock/NBH-2", SetId::parse('nanoblock/NBH-2')));
    }

    public function testRenameWritesSetTxtAndKeepsOldFiles(): void
    {
        $this->fixtures();
        $r = $this->lib->rename('lego/31099', "  Renamed\n\tPlane \x01");
        $this->assertSame(['ok' => true, 'error' => null, 'name' => 'Renamed Plane'], $r);
        $this->assertStringContainsString("name: Renamed Plane\n", (string) file_get_contents("{$this->dir}/31099/set.txt"));
        $this->assertFileExists("{$this->dir}/31099/data.json");
        $this->assertSame('Renamed Plane', $this->lib->info("{$this->dir}/31099", SetId::parse('31099'))['title']);
        // the data.json filter is kept with the name
        $this->assertStringContainsString('migrated_from: data.json', (string) file_get_contents("{$this->dir}/31099/set.txt"));
    }

    public function testRenameCapsTheLength(): void
    {
        $this->fixtures();
        $this->assertSame(200, mb_strlen((string) $this->lib->rename('10001', str_repeat('ä', 250))['name']));
    }

    public function testRenameErrors(): void
    {
        $this->fixtures();
        $this->assertSame('Name cannot be empty', $this->lib->rename('10001', " \n\t")['error']);
        $this->assertSame('Invalid set id: ../etc', $this->lib->rename('../etc', 'x')['error']);
        $this->assertSame('Invalid set id: 1; rm -rf /', $this->lib->rename('1; rm -rf /', 'x')['error']);
        $this->assertSame('Set not found', $this->lib->rename('99999', 'x')['error']);
        $this->assertSame('Data folder does not exist', (new Library("{$this->dir}/missing"))->rename('1', 'x')['error']);
    }

    public function testRenameOfAFolderWithoutMetadataCreatesIt(): void
    {
        mkdir("{$this->dir}/sets/custom/empty", 0777, true);
        $this->assertTrue($this->lib->rename('custom/empty', 'Hand made')['ok']);
        $this->assertSame("id: custom/empty\nbrand: custom\nnumber: empty\nname: Hand made\n", file_get_contents("{$this->dir}/sets/custom/empty/set.txt"));
    }

    public function testRenameReportsAnUnwritableFolder(): void
    {
        if (self::isRoot()) {
            $this->markTestSkipped('root can write everywhere');
        }
        $this->fixtures();
        chmod("{$this->dir}/30640", 0555);
        $this->assertSame('Could not write set.txt', $this->lib->rename('30640', 'x')['error']);
    }

    public function testSoldRoundTripKeepsTheFirstDate(): void
    {
        $this->fixtures();
        $r = $this->lib->setSold('10001', true);
        $this->assertSame(['ok' => true, 'error' => null, 'sold' => true, 'sold_on' => date('Y-m-d')], $r);
        $this->file('sets/lego/10001/set.txt', str_replace('sold: ' . date('Y-m-d'), 'sold: 2020-01-01', (string) file_get_contents("{$this->dir}/sets/lego/10001/set.txt")));
        $this->assertSame('2020-01-01', $this->lib->setSold('10001', true)['sold_on']);
        $this->assertSame(['ok' => true, 'error' => null, 'sold' => false, 'sold_on' => null], $this->lib->setSold('10001', false));
        $this->assertStringNotContainsString('sold:', (string) file_get_contents("{$this->dir}/sets/lego/10001/set.txt"));
        $this->assertTrue($this->lib->setSold('10001', false)['ok']);
    }

    public function testSoldWithoutADateGetsToday(): void
    {
        $this->fixtures();
        $this->assertSame(date('Y-m-d'), $this->lib->setSold('nanoblock/NBH-1', true)['sold_on']);
    }

    public function testSoldErrors(): void
    {
        $this->assertSame(['ok' => false, 'error' => 'Invalid set id: x/../y', 'sold' => false, 'sold_on' => null], $this->lib->setSold('x/../y', true));
        $this->assertSame('Set not found', $this->lib->setSold('1', true)['error']);
    }

    public function testRemoveDeletesNewAndOldFolders(): void
    {
        $this->fixtures();
        $this->assertSame(['ok' => true, 'error' => null], $this->lib->remove('lego/10001'));
        $this->assertDirectoryDoesNotExist("{$this->dir}/sets/lego/10001");
        $this->assertTrue($this->lib->remove('31099')['ok']);
        $this->assertDirectoryDoesNotExist("{$this->dir}/31099");
        $this->assertTrue($this->lib->remove('31099')['ok'], 'a missing set is gone already');
        $this->assertDirectoryExists("{$this->dir}/30640");
    }

    public function testRemoveRefusesBadIdsAndTraversal(): void
    {
        $this->fixtures();
        foreach (['', '../30640', '30640/..', '/etc', '..', '1 2', '$(id)'] as $bad) {
            $this->assertFalse($this->lib->remove($bad)['ok'], $bad);
        }
        $this->assertSame('Data folder does not exist', (new Library("{$this->dir}/missing"))->remove('1')['error']);
        $this->assertDirectoryExists("{$this->dir}/30640");
    }

    public function testRemoveReportsAFailure(): void
    {
        if (self::isRoot()) {
            $this->markTestSkipped('root can delete everywhere');
        }
        $this->fixtures();
        chmod("{$this->dir}/30640", 0555);
        $this->assertSame('Could not delete all files of the set', $this->lib->remove('30640')['error']);
    }

    public function testEnsureFormat(): void
    {
        $this->assertTrue($this->lib->ensureFormat());
        $this->assertStringContainsString("format: 1\n", (string) file_get_contents("{$this->dir}/studstash.txt"));
        $this->assertTrue($this->lib->ensureFormat());
    }

    public function testDiagnose(): void
    {
        $this->assertSame('missing', (new Library("{$this->dir}/missing"))->diagnose()['kind']);
        $this->assertSame('empty', $this->lib->diagnose()['kind']);
        $this->file('studstash.txt', 'format: 1');
        $this->file('config.json', '{}');
        mkdir("{$this->dir}/sets/lego", 0777, true);
        $this->assertSame('empty', $this->lib->diagnose()['kind']);
        $this->file('random/x.txt');
        $this->assertSame(['kind' => 'no-sets', 'detail' => "1 entries in {$this->dir}, none look like set folders"], $this->lib->diagnose());
    }

    public function testDiagnoseUnreadable(): void
    {
        if (self::isRoot()) {
            $this->markTestSkipped('root can read everywhere');
        }
        mkdir("{$this->dir}/locked");
        chmod("{$this->dir}/locked", 0000);
        $diag = (new Library("{$this->dir}/locked"))->diagnose();
        $this->assertSame('unreadable', $diag['kind']);
        $this->assertStringContainsString('mode 0000', $diag['detail']);
    }
}
