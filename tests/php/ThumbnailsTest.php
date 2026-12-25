<?php

declare(strict_types=1);

namespace Studstash\Tests;

use Studstash\Backfill;
use Studstash\Downloader;
use Studstash\HttpClient;
use Studstash\Library;
use Studstash\Log;
use Studstash\Meta;
use Studstash\Page;
use Studstash\I18n;
use Studstash\Mode;
use Studstash\SetId;
use Studstash\SourceChain;
use Studstash\Thumbnails;

/** Small copies of the set pictures (#124): made on save and by the backfill, used by the cards. */
final class ThumbnailsTest extends TestCase
{
    /** A noisy picture, so that it is large like a product photo. */
    private function picture(string $path, int $w, int $h, string $kind = 'jpg'): void
    {
        $img = imagecreatetruecolor($w, $h);
        for ($i = 0; $i < 400; $i++) {
            imagefilledrectangle($img, mt_rand(0, $w), mt_rand(0, $h), mt_rand(0, $w), mt_rand(0, $h), (int) imagecolorallocate($img, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255)));
        }
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        $kind === 'png' ? imagepng($img, $path) : imagejpeg($img, $path, 95);
    }

    public function testMakesTwoSizesAndNeverEnlarges(): void
    {
        $dir = $this->dir . '/sets/lego/10001';
        $this->picture("$dir/10001_Prod.jpg", 1600, 1200);
        $this->picture("$dir/small.jpg", 300, 200);
        $this->assertSame(2, Thumbnails::make($dir, '10001_Prod.jpg', Thumbnails::PICTURE));
        $this->assertSame([400, 300], array_slice((array) getimagesize(Thumbnails::path($dir, '10001_Prod.jpg', 400)), 0, 2));
        $this->assertSame([800, 600], array_slice((array) getimagesize(Thumbnails::path($dir, '10001_Prod.jpg', 800)), 0, 2));
        $this->assertLessThan(filesize("$dir/10001_Prod.jpg") / 4, filesize(Thumbnails::path($dir, '10001_Prod.jpg', 400)));
        Thumbnails::make($dir, 'small.jpg', Thumbnails::PICTURE);
        $this->assertSame(300, getimagesize(Thumbnails::path($dir, 'small.jpg', 800))[0]);
        // nothing to do the second time
        $this->assertSame(0, Thumbnails::make($dir, '10001_Prod.jpg', Thumbnails::PICTURE));
        // a changed original gets new copies
        touch("$dir/10001_Prod.jpg", time() + 60);
        $this->assertSame(2, Thumbnails::make($dir, '10001_Prod.jpg', Thumbnails::PICTURE));
    }

    public function testTransparentPngGoesOnWhite(): void
    {
        $dir = $this->dir . '/set';
        mkdir($dir);
        $img = imagecreatetruecolor(50, 50);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, (int) imagecolorallocatealpha($img, 0, 0, 0, 127));
        imagepng($img, "$dir/clear.png");
        $this->assertSame(2, Thumbnails::make($dir, 'clear.png', [40, 80]));
        $copy = imagecreatefromjpeg(Thumbnails::path($dir, 'clear.png', 40));
        $rgb = imagecolorat($copy, 5, 5);
        $this->assertGreaterThan(250, ($rgb >> 16) & 255);
        $this->assertGreaterThan(250, $rgb & 255);
    }

    public function testRefusesWhatIsNotAPictureOrTooBig(): void
    {
        $dir = $this->dir . '/set';
        $this->file('set/broken.jpg', 'not a picture');
        $this->assertSame(0, Thumbnails::make($dir, 'broken.jpg', [400]));
        $this->assertSame(0, Thumbnails::make($dir, 'missing.jpg', [400]));
        $this->assertSame(0, Thumbnails::forSet($this->dir . '/nothing'));
        $this->assertFalse(is_dir("$dir/thumbs"));
        // a file that cannot be copied does not stop the others
        $this->picture("$dir/ok.png", 100, 100, 'png');
        $this->assertSame(1, Thumbnails::make($dir, 'ok.png', [50]));
    }

    public function testSaveMakesThumbnailsAndTheCardUsesThem(): void
    {
        $lib = new Library($this->dir);
        $dir = $this->dir . '/sets/lego/10001';
        $this->picture("$dir/10001_Prod.jpg", 1200, 900);
        $this->picture("$dir/1100001.png", 600, 800, 'png');
        $this->file('sets/lego/10001/1100001.pdf', '%PDF-1.4');
        $meta = Meta::parse("id: lego/10001\nname: Plane\nimage: 10001_Prod.jpg\ninstruction: 1100001.pdf\n");
        $this->assertTrue($lib->save($dir, $meta));
        $this->assertFileExists("$dir/thumbs/10001_Prod.jpg.400.jpg");
        $this->assertFileExists("$dir/thumbs/1100001.png.200.jpg");
        $info = $lib->info($dir, SetId::parse('lego/10001'));
        $this->assertMatchesRegularExpression('#^/downloads/sets/lego/10001/thumbs/10001_Prod\.jpg\.400\.jpg\?v=\d+$#', $info['image_thumb']['src']);
        $this->assertStringContainsString('.800.jpg?v=', $info['image_thumb']['srcset']);
        $this->assertStringEndsWith(' 2x', $info['image_thumb']['srcset']);
        $this->assertStringContainsString('1100001.png.200.jpg', $info['instructions'][0]['thumb_small']['src']);
        $this->assertSame('/downloads/sets/lego/10001/10001_Prod.jpg', $info['image']);
        // the card names the small copy; the first ones load at once, the next ones when they come near
        $html = Page::index($lib, new I18n('en'), [Mode::COOKIE => 'advanced'], '1');
        $this->assertStringContainsString('fetchpriority="high" src="/downloads/sets/lego/10001/thumbs/10001_Prod.jpg.400.jpg', $html);
        $this->assertStringNotContainsString('src="/downloads/sets/lego/10001/10001_Prod.jpg"', $html);
    }

    public function testNoCopiesMeansTheOriginalIsUsed(): void
    {
        $this->file('sets/lego/10001/set.txt', "id: lego/10001\nname: Plane\n");
        $this->file('sets/lego/10001/10001_Prod.jpg', 'x');
        $info = (new Library($this->dir))->info($this->dir . '/sets/lego/10001', SetId::parse('lego/10001'));
        $this->assertNull($info['image_thumb']);
        $html = Page::index(new Library($this->dir), new I18n('en'), [], '1');
        $this->assertStringContainsString('src="/downloads/sets/lego/10001/10001_Prod.jpg"', $html);
    }

    public function testBackfillMakesCopiesForSetsThatAreUpToDate(): void
    {
        $lib = new Library($this->dir);
        $log = new Log("{$this->dir}/studstash.log");
        $dir = $this->dir . '/sets/lego/10001';
        $this->picture("$dir/10001_Prod.jpg", 800, 600);
        $this->file('sets/lego/10001/1100001.pdf', '%PDF-1.4');
        $this->file('sets/lego/10001/set.txt', "id: lego/10001\nname: Plane\nimage: 10001_Prod.jpg\ninstruction: 1100001.pdf\n");
        // already "done" in an earlier run: still gets its copies
        file_put_contents($this->dir . '/backfill.tsv', "id\tstatus\tdate\tattempts\tnote\nlego/10001\tdone\t" . gmdate('Y-m-d') . "\t0\tcomplete\n");
        $http = new HttpClient(5, 0);
        $backfill = new Backfill($lib, new Downloader($lib, new SourceChain([]), $http, $log), null, $log);
        $backfill->run();
        $this->assertFileExists("$dir/thumbs/10001_Prod.jpg.400.jpg");
        $this->assertFileExists("$dir/thumbs/10001_Prod.jpg.800.jpg");
        // the original and the set's own data are not touched
        $this->assertStringContainsString('name: Plane', (string) file_get_contents("$dir/set.txt"));
        $this->assertFileExists("$dir/10001_Prod.jpg");
    }

    public function testTheOtherPicturesOfTheGalleryGetSmallCopiesAndTransparencyGoesOnWhite(): void
    {
        // #217: Rebrickable's 71829-1.jpg is a transparent PNG; stored as a PNG, its copy sits on white
        $dir = $this->dir . '/sets/lego/10001';
        mkdir($dir, 0777, true);
        $img = imagecreatetruecolor(300, 200);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, (int) imagecolorallocatealpha($img, 0, 0, 0, 127));
        imagepng($img, "$dir/catalog-image.png");
        $this->picture("$dir/10001_Box1_v29.png", 500, 400, 'png');
        $made = Thumbnails::forSet($dir, Meta::parse("image: catalog-image.png\n"), '10001');
        $this->assertSame(4, $made);
        $this->assertFileExists("$dir/thumbs/10001_Box1_v29.png.200.jpg");
        $this->assertFileExists("$dir/thumbs/10001_Box1_v29.png.400.jpg");
        $copy = imagecreatefromjpeg("$dir/thumbs/catalog-image.png.400.jpg");
        $this->assertNotFalse($copy);
        $rgb = imagecolorat($copy, 10, 10);
        $this->assertGreaterThan(240, ($rgb >> 16) & 0xFF, 'white, not black');
    }
}
