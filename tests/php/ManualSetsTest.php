<?php

declare(strict_types=1);

namespace Studstash\Tests;

use Studstash\Library;
use Studstash\SetPage;
use Studstash\I18n;
use Studstash\Catalog;
use Studstash\Log;
use Studstash\ManualSets;
use Studstash\SetId;
use Studstash\SourceSim\Simulator;

final class ManualSetsTest extends TestCase
{
    private Library $lib;
    private Log $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new Log("{$this->dir}/studstash.log");
        $this->lib = new Library($this->dir, '/downloads', $this->log);
    }

    private function manual(int $max = 1048576): ManualSets
    {
        return new ManualSets($this->lib, $this->log, $max);
    }

    /** @return array{path: string, name: string} */
    private function upload(string $name, string $content): array
    {
        return ['path' => $this->file("uploads/$name", $content), 'name' => $name];
    }

    private function jpeg(): string
    {
        return (string) base64_decode(Simulator::JPEG);
    }

    private function png(): string
    {
        return (string) base64_decode(Simulator::PNG);
    }

    private function set(string $id): string
    {
        return (string) file_get_contents("{$this->dir}/sets/$id/set.txt");
    }

    public function testInstructionsPhotosAndCoverAreStored(): void
    {
        $r = $this->manual()->add(SetId::parse('nanoblock/NBH-123'), " Sample\nDragon ", [
            $this->upload('b.pdf', "%PDF-1.4\nb"),
            $this->upload('p1.jpg', $this->jpeg()),
            $this->upload('a.pdf', "%PDF-1.4\na"),
            $this->upload('p2.jpg', $this->jpeg()),
        ], $this->upload('front.png', $this->png()));
        $this->assertSame(['ok' => true, 'error' => null, 'status' => 200, 'id' => 'nanoblock/NBH-123'], $r);
        $folder = "{$this->dir}/sets/nanoblock/NBH-123";
        $this->assertSame(
            ['booklet.jpg', 'booklet.pdf', 'cover.png', 'instruction-1.pdf', 'instruction-2.pdf', 'page-001.jpg', 'page-002.jpg', 'set.txt', 'thumbs'],
            array_values(array_diff(scandir($folder), ['.', '..'])),
        );
        $this->assertSame("%PDF-1.4\nb", file_get_contents("$folder/instruction-1.pdf"), 'upload order');
        $this->assertStringContainsString('/Count 2', (string) file_get_contents("$folder/booklet.pdf"));
        $day = gmdate('Y-m-d');
        $this->assertSame("id: nanoblock/NBH-123\nbrand: nanoblock\nnumber: NBH-123\nname: Sample Dragon\nimage: cover.png\n"
            . "instruction: instruction-1.pdf\ninstruction: instruction-2.pdf\ninstruction: booklet.pdf\nsource: manual\nadded: $day\nupdated: $day\n", $this->set('nanoblock/NBH-123'));
        $set = $this->lib->list()[0];
        $this->assertSame('Nanoblock', $set['brand_name']);
        $this->assertSame('/downloads/sets/nanoblock/NBH-123/cover.png', $set['image']);
        $this->assertCount(3, $set['instructions']);
        $this->assertStringContainsString("[nanoblock/NBH-123] added by hand: 2 PDFs, 2 photos — 'Sample Dragon'", (string) file_get_contents($this->log->file));
    }

    public function testPhotosAloneGiveTheCoverAndABooklet(): void
    {
        $r = $this->manual()->add(SetId::parse('custom/grandmas-castle'), 'Castle', [$this->upload('x.jpeg', $this->jpeg())], null);
        $this->assertTrue($r['ok']);
        $this->assertStringContainsString("image: booklet.jpg\ninstruction: booklet.pdf\n", $this->set('custom/grandmas-castle'));
        $booklet = $this->lib->list()[0]['instructions'];
        $this->assertSame(['/downloads/sets/custom/grandmas-castle/booklet.pdf'], array_column($booklet, 'pdf'));
        $this->assertSame(['/downloads/sets/custom/grandmas-castle/booklet.jpg'], array_column($booklet, 'thumb'));
    }

    public function testASetWithoutFilesIsFine(): void
    {
        $this->assertTrue($this->manual()->add(SetId::parse('blocki/KB1'), 'Bare', [], null)['ok']);
        $this->assertSame("id: blocki/KB1\nbrand: blocki\nnumber: KB1\nname: Bare\nsource: manual\nadded: " . gmdate('Y-m-d') . "\nupdated: " . gmdate('Y-m-d') . "\n", $this->set('blocki/KB1'));
    }

    public function testRefusals(): void
    {
        $id = SetId::parse('custom/x');
        $pdf = $this->upload('a.pdf', '%PDF-1.4');
        $cases = [
            [400, 'A set needs a name', ['name' => ' ', 'docs' => [], 'cover' => null]],
            [400, 'Photos of the booklet must be JPEG files, PNG is only accepted as the cover', ['docs' => [$this->upload('p.png', $this->png())]]],
            [400, 'notes.txt is neither a PDF nor a JPEG photo', ['docs' => [$this->upload('notes.txt', 'hello')]]],
            [400, 'empty.pdf cannot be read or is empty', ['docs' => [$this->upload('empty.pdf', '')]]],
            [400, 'gone.pdf cannot be read or is empty', ['docs' => [['path' => "{$this->dir}/nothing", 'name' => 'gone.pdf']]]],
            [400, 'big.pdf is larger than 0 MB', ['docs' => [$this->upload('big.pdf', '%PDF-1.4 plenty of bytes')], 'max' => 10]],
            [400, 'The cover must be a JPEG or PNG picture', ['cover' => $pdf]],
            [400, 'c.txt is neither a PDF nor a JPEG photo', ['cover' => $this->upload('c.txt', 'x')]],
            [400, 'Too many files, at most 60', ['docs' => array_fill(0, 61, $pdf)]],
        ];
        foreach ($cases as [$status, $error, $args]) {
            $r = $this->manual($args['max'] ?? 1048576)->add($id, $args['name'] ?? 'Name', $args['docs'] ?? [], $args['cover'] ?? null);
            $this->assertSame([false, $error, $status], [$r['ok'], $r['error'], $r['status']], $error);
        }
        $this->assertSame([], $this->lib->list());
    }

    public function testAnExistingSetIsNotTouched(): void
    {
        $this->file('sets/custom/x/set.txt', "name: Mine\n");
        $r = $this->manual()->add(SetId::parse('custom/x'), 'Other', [$this->upload('a.pdf', '%PDF')], null);
        $this->assertSame([false, 409], [$r['ok'], $r['status']]);
        $this->assertSame("name: Mine\n", $this->set('custom/x'));
        $this->assertSame(['set.txt'], array_values(array_diff(scandir("{$this->dir}/sets/custom/x"), ['.', '..'])));
        $this->assertSame(['x'], array_values(array_diff(scandir("{$this->dir}/sets/custom"), ['.', '..'])), 'no temporary folder left');
    }

    public function testASetWithoutInstructionsOnlineGetsThemByHand(): void
    {
        $this->file('sets/cobi/9005/set.txt', "name: My Truck\ntag: Attic\nimage: 9005-box-front.png\ninstructions_missing: 2026-12-24\nsource: cobi.eu\nsource_url: https://cobi.com/products/x\n");
        $this->file('sets/cobi/9005/9005-box-front.png', $this->png());
        $r = $this->manual()->add(SetId::parse('cobi/9005'), 'Other name', [$this->upload('a.pdf', "%PDF-1.4\na"), $this->upload('p1.jpg', $this->jpeg())], $this->upload('front.png', $this->png()));
        $this->assertSame(['ok' => true, 'error' => null, 'status' => 200, 'id' => 'cobi/9005'], $r);
        $meta = $this->set('cobi/9005');
        $this->assertStringContainsString("name: My Truck\ntag: Attic\n", $meta, 'name and tags stay');
        $this->assertStringContainsString("instruction: instruction-1.pdf\ninstruction: booklet.pdf\n", $meta);
        $this->assertStringContainsString("source: manual\n", $meta);
        $this->assertStringNotContainsString('instructions_missing', $meta);
        $this->assertStringNotContainsString('source_url', $meta);
        $this->assertStringNotContainsString('image: cover.png', $meta, 'the set has a picture: the cover is not used');
        $this->assertFileDoesNotExist("{$this->dir}/sets/cobi/9005/cover.png");
        $this->assertStringContainsString('[cobi/9005] instructions added by hand: 1 PDFs, 1 photos', (string) file_get_contents($this->log->file));
        // now it has instructions: a second time is refused
        $this->assertSame(409, $this->manual()->add(SetId::parse('cobi/9005'), 'x', [$this->upload('b.pdf', '%PDF')], null)['status']);

        // a set without a picture takes the cover
        $this->file('sets/cobi/9003/set.txt', "name: Gone\ninstructions_missing: 2026-12-24\n");
        $this->manual()->add(SetId::parse('cobi/9003'), 'x', [$this->upload('c.pdf', '%PDF-1.4')], $this->upload('front.png', $this->png()));
        $this->assertStringContainsString('image: cover.png', $this->set('cobi/9003'));
        // a file of that name in the way
        $this->file('sets/cobi/9008/set.txt', "instructions_missing: 2026-12-24\n");
        $this->file('sets/cobi/9008/booklet.jpg', 'in the way');
        $r = $this->manual()->add(SetId::parse('cobi/9008'), 'x', [$this->upload('p.jpg', $this->jpeg())], null);
        $this->assertSame([500, 'Cannot write booklet.jpg'], [$r['status'], $r['error']]);
        $this->assertSame('in the way', file_get_contents("{$this->dir}/sets/cobi/9008/booklet.jpg"));
    }

    public function testTheSetPageSaysWhyACobiSetHasNoInstructions(): void
    {
        $this->file('sets/cobi/9005/set.txt', "name: Truck\ninstructions_missing: 2026-12-24\n");
        $this->file('sets/lego/10004/set.txt', "name: Retired\ninstructions_missing: 2026-12-24\n");
        $page = fn (string $id, bool $manuals): string => SetPage::render($this->lib, new Catalog($this->dir), new I18n('en'), [], '1', $id, null, null, false, '', $manuals)[1];
        $html = $page('cobi/9005', false);
        $this->assertStringContainsString('<p id="set-no-cobi-manuals" class="set-note">COBI offers no building instructions online at the moment.', $html);
        $this->assertStringContainsString('brand COBI, number 9005.</p>', $html);
        $this->assertStringNotContainsString('set-no-cobi-manuals', $page('cobi/9005', true), 'manuals switched on');
        $this->assertStringNotContainsString('set-no-cobi-manuals', $page('lego/10004', false));
        $this->file('sets/cobi/9005/a.pdf', '%PDF');
        $this->assertStringNotContainsString('set-no-cobi-manuals', $page('cobi/9005', false), 'it has instructions');
    }

    public function testStorageProblems(): void
    {
        $missing = new ManualSets(new Library("{$this->dir}/missing"), $this->log);
        $this->assertSame([500, 'The data folder does not exist'], [$missing->add(SetId::parse('custom/x'), 'N', [], null)['status'], $missing->add(SetId::parse('custom/x'), 'N', [], null)['error']]);
        $this->file('sets', 'a file where the folder should be');
        $this->assertStringStartsWith('Cannot create the set folder', $this->manual()->add(SetId::parse('custom/x'), 'N', [], null)['error'] ?? '');
        unlink("{$this->dir}/sets");
        $this->file('sets/custom/y', 'a file in the way');
        $r = $this->manual()->add(SetId::parse('custom/y'), 'N', [], null);
        $this->assertStringStartsWith('Cannot move the set to', (string) $r['error']);
        $this->assertSame('a file in the way', file_get_contents("{$this->dir}/sets/custom/y"));
    }

    public function testNumberFromAName(): void
    {
        $this->assertSame('grandma-s-castle', ManualSets::numberFor("Grandma's Castle"));
        $this->assertSame('set', ManualSets::numberFor('日本'));
        $this->assertLessThanOrEqual(40, strlen(ManualSets::numberFor(str_repeat('ab ', 30))));
    }
}
