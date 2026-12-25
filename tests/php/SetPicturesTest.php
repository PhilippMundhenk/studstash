<?php

declare(strict_types=1);

namespace Studstash\Tests;

use Studstash\Library;
use Studstash\Meta;
use Studstash\SetPictures;

/** The pictures of a set (#217): kinds, gallery, a main picture chosen by hand, pictures added by hand, the shop link. */
final class SetPicturesTest extends TestCase
{
    private function picture(string $path, string $type = 'png', int $w = 40, int $h = 30): string
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        $image = imagecreatetruecolor($w, $h);
        $type === 'png' ? imagepng($image, $path) : imagejpeg($image, $path);
        return $path;
    }

    public function testNames(): void
    {
        $this->assertTrue(SetPictures::isBoxName('71829_Box1_v29.png'));
        $this->assertTrue(SetPictures::isBoxName('https://imageresizer.prod.dbix.i.lego.com/legocdn/live/cdn/cs/catalog/assets/blt1/2/71829_BOX1_v29.png?x=1'));
        $this->assertFalse(SetPictures::isBoxName('10001_Prod.jpg'));
        $this->assertTrue(SetPictures::isSetPhotoName('catalog-image.png'));
        $this->assertTrue(SetPictures::isSetPhotoName('10001_Prod.jpg'));
        $this->assertTrue(SetPictures::isSetPhotoName('10001_WEB_PRI.png'));
        $this->assertFalse(SetPictures::isSetPhotoName('Prod_box.png'));
        $this->assertFalse(SetPictures::isSetPhotoName('a1b2.png'));
        $this->assertSame('catalog-image.png', SetPictures::catalogFile('https://cdn.rebrickable.com/media/sets/71829-1.png'));
        $this->assertSame('catalog-image.jpg', SetPictures::catalogFile('https://cdn.rebrickable.com/media/sets/71829-1.webp'));
    }

    public function testClassify(): void
    {
        $kind = fn (string $meta, array $files): string => SetPictures::classify(Meta::parse($meta), $files, '10001')['kind'];
        $this->assertSame('none', $kind('', ['a.pdf']));
        $this->assertSame('chosen', $kind("image: a.png\nimage_chosen: 2026-12-01\n", ['a.png']));
        $this->assertSame('hand', $kind("image: added-1.png\nadded_picture: added-1.png\n", ['added-1.png']));
        $this->assertSame('hand', $kind("image: x.png\nimage_source: by hand\n", ['x.png']));
        $this->assertSame('hand', $kind("source: manual\nimage: cover.jpg\n", ['cover.jpg']));
        $this->assertSame('box', $kind("image: front.png\nimage_source: lego.com box\n", ['front.png']));
        $this->assertSame('box', $kind('', ['10001_Box1_v29.png']), 'found by its name when set.txt names none');
        $this->assertSame('box', $kind("image: 7f3a.png\nimage_url: https://x/10001_box_v2.png\n", ['7f3a.png']));
        $this->assertSame('set', $kind("image: catalog-image.png\n", ['catalog-image.png']));
        $this->assertSame('set', $kind("image: z.png\nimage_source: rebrickable\n", ['z.png']));
        $this->assertSame('unknown', $kind("image: 2007_10001_front.png\n", ['2007_10001_front.png']));
        $this->assertSame('none', $kind("image: gone.png\n", []));
    }

    public function testGalleryLeavesOutCoversAndScansWithTheMainPictureFirst(): void
    {
        $files = ['6000001.pdf', '6000001.png', 'scans.pdf', 'scans.jpg', 'scan-001.jpg', 'b.png', 'catalog-image.png', 'a.jpg', 'set.txt'];
        $this->assertSame(['catalog-image.png', 'a.jpg', 'b.png'], SetPictures::gallery($files, 'catalog-image.png'));
    }

    public function testChooseByHand(): void
    {
        $lib = new Library($this->dir);
        $this->file('sets/lego/10001/set.txt', "name: Plane\nimage: catalog-image.png\n");
        $this->file('sets/lego/10001/catalog-image.png', 'png');
        $this->file('sets/lego/10001/10001_Box1_v29.png', 'png');
        $this->file('sets/lego/10001/6000001.pdf', '%PDF');
        $this->file('sets/lego/10001/6000001.png', 'png');
        $this->assertNull(SetPictures::choose($lib, 'lego/10001', '10001_Box1_v29.png'));
        $this->assertStringContainsString("image: 10001_Box1_v29.png\n", (string) file_get_contents("{$this->dir}/sets/lego/10001/set.txt"));
        $this->assertStringContainsString('image_chosen: ' . gmdate('Y-m-d') . "\n", (string) file_get_contents("{$this->dir}/sets/lego/10001/set.txt"));
        $this->assertSame('Not a picture of this set', SetPictures::choose($lib, 'lego/10001', '6000001.png'), 'a booklet cover is no picture of the set');
        $this->assertSame('Not a picture of this set', SetPictures::choose($lib, 'lego/10001', '../../x.png'));
        $this->assertSame('Set not found', SetPictures::choose($lib, 'lego/10009', 'a.png'));
        $this->assertSame('Invalid set id: ../x', SetPictures::choose($lib, '../x', 'a.png'));
    }

    public function testAddByHand(): void
    {
        $lib = new Library($this->dir);
        $this->file('sets/lego/10001/set.txt', "name: Plane\n");
        $png = $this->picture("{$this->dir}/up/a.png");
        $jpg = $this->picture("{$this->dir}/up/b.jpg", 'jpeg');
        $r = SetPictures::add($lib, 'lego/10001', [['path' => $png, 'name' => 'image.png'], ['path' => $jpg, 'name' => 'b.jpg']], 1048576);
        $this->assertTrue($r['ok']);
        $this->assertCount(2, $r['added']);
        $this->assertMatchesRegularExpression('/^added-\d{8}-\d{6}-1\.png$/', $r['added'][0]);
        $this->assertMatchesRegularExpression('/^added-\d{8}-\d{6}-2\.jpg$/', $r['added'][1]);
        $meta = (string) file_get_contents("{$this->dir}/sets/lego/10001/set.txt");
        $this->assertStringContainsString("added_picture: {$r['added'][0]}\nadded_picture: {$r['added'][1]}\n", $meta);
        $this->assertStringContainsString("image: {$r['added'][0]}\nimage_source: by hand\n", $meta, 'the first one is the main picture of a set without one');

        // more pictures join the gallery and leave the main picture alone
        $again = SetPictures::add($lib, 'lego/10001', [['path' => $png, 'name' => 'c.png']], 1048576);
        $this->assertTrue($again['ok']);
        $meta = (string) file_get_contents("{$this->dir}/sets/lego/10001/set.txt");
        $this->assertSame(3, substr_count($meta, 'added_picture:'));
        $this->assertStringContainsString("image: {$r['added'][0]}\n", $meta);
    }

    public function testAddRefusesWhatIsNoPicture(): void
    {
        $lib = new Library($this->dir);
        $this->file('sets/lego/10001/set.txt', "name: Plane\n");
        $png = $this->picture("{$this->dir}/up/a.png");
        $text = $this->file('up/t.png', 'not a picture');
        $empty = $this->file('up/e.png', '');
        $gif = $this->file('up/g.gif', base64_decode('R0lGODlhAQABAAAAACw=', true) ?: '');
        // a PNG header that claims 10000 x 10000 pixels
        $huge = $this->file('up/h.png', "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', 10000, 10000) . "\x08\x02\x00\x00\x00" . pack('N', 0));
        $refuse = fn (array $file, int $max = 1048576): ?string => SetPictures::add($lib, 'lego/10001', [$file], $max)['error'];
        $this->assertSame('t.png is not a JPEG or PNG picture', $refuse(['path' => $text, 'name' => 't.png']));
        $this->assertSame('g.gif is not a JPEG or PNG picture', $refuse(['path' => $gif, 'name' => 'g.gif']));
        $this->assertSame('e.png is empty', $refuse(['path' => $empty, 'name' => 'e.png']));
        $this->assertSame('h.png has too many pixels', $refuse(['path' => $huge, 'name' => 'h.png']));
        $this->assertSame('a.png is larger than 0 MB', $refuse(['path' => $png, 'name' => 'a.png'], 10));
        $this->assertSame('No picture given', SetPictures::add($lib, 'lego/10001', [], 10)['error']);
        $this->assertSame('Set not found', SetPictures::add($lib, 'lego/10009', [['path' => $png, 'name' => 'a.png']], 10)['error']);
        $this->assertSame('Invalid set id: ../x', SetPictures::add($lib, '../x', [['path' => $png, 'name' => 'a.png']], 10)['error']);
        $this->assertSame([], SetPictures::gallery(scandir("{$this->dir}/sets/lego/10001") ?: [], null), 'nothing was added');
    }

    public function testAFolderThatCannotBeWrittenRefusesTheUpload(): void
    {
        if (self::isRoot()) {
            $this->markTestSkipped('root writes everywhere');
        }
        $lib = new Library($this->dir);
        $this->file('sets/lego/10001/set.txt', "name: Plane\n");
        $png = $this->picture("{$this->dir}/up/a.png");
        chmod("{$this->dir}/sets/lego/10001", 0555);
        $r = SetPictures::add($lib, 'lego/10001', [['path' => $png, 'name' => 'a.png']], 1048576);
        chmod("{$this->dir}/sets/lego/10001", 0777);
        $this->assertFalse($r['ok']);
        $this->assertStringStartsWith('Could not write added-', (string) $r['error']);
    }

    public function testRealExtension(): void
    {
        $this->picture("{$this->dir}/p/catalog-image.jpg");
        $this->assertSame('catalog-image.png', SetPictures::realExtension("{$this->dir}/p", 'catalog-image.jpg'));
        $this->assertFileExists("{$this->dir}/p/catalog-image.png");
        $this->assertSame('catalog-image.png', SetPictures::realExtension("{$this->dir}/p", 'catalog-image.png'));
        $this->picture("{$this->dir}/p/x.jpeg", 'jpeg');
        $this->assertSame('x.jpeg', SetPictures::realExtension("{$this->dir}/p", 'x.jpeg'));
        $this->file('p/t.jpg', 'text');
        $this->assertSame('t.jpg', SetPictures::realExtension("{$this->dir}/p", 't.jpg'));
    }

    public function testShopAddress(): void
    {
        $lib = new Library($this->dir);
        $this->file('sets/lego/10001/set.txt', "name: Plane\n");
        $this->file('sets/nanoblock/NBH-1/set.txt', "name: Bird\n");
        $full = 'https://www.lego.com/en-gb/product/sample-propeller-plane-10001';
        $this->assertSame(['ok' => true, 'error' => null, 'url' => $full], SetPictures::setShopUrl($lib, 'lego/10001', " $full ", 'en-gb'));
        $this->assertStringContainsString("shop_url: $full\n", (string) file_get_contents("{$this->dir}/sets/lego/10001/set.txt"));
        $this->assertSame('https://www.lego.com/en-gb/product/10001', SetPictures::setShopUrl($lib, 'lego/10001', '', 'en-gb')['url'], 'empty brings back the usual address');
        foreach (['javascript:alert(1)', 'https://evil.example/lego.com', 'https://www.lego.com.evil.example/x', 'https://www.lego.com/a b'] as $bad) {
            $this->assertSame('The address must be a page on lego.com', SetPictures::setShopUrl($lib, 'lego/10001', $bad, 'en-gb')['error'], $bad);
        }
        $this->assertSame('Only LEGO sets have a LEGO shop page', SetPictures::setShopUrl($lib, 'nanoblock/NBH-1', $full, 'en-gb')['error']);
        $this->assertSame('Set not found', SetPictures::setShopUrl($lib, 'lego/10009', $full, 'en-gb')['error']);
    }
}
