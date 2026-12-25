<?php

declare(strict_types=1);

namespace Studstash\Tests;

use Studstash\Catalog;
use Studstash\I18n;
use Studstash\Library;
use Studstash\PartsInventory;
use Studstash\Mode;
use Studstash\SetPage;

final class SetPageTest extends TestCase
{
    use CatalogFixture;

    /** @return array{0: int, 1: string} */
    private function render(string $id, string $locale = 'en'): array
    {
        // advanced mode (#14) unless a test says otherwise
        return SetPage::render(new Library($this->dir), new Catalog($this->dir), new I18n($locale), [Mode::COOKIE => 'advanced'], '5', $id);
    }

    public function testSimpleModeShowsTheCopiesWithoutTheForm(): void
    {
        $this->file('sets/lego/10002/set.txt', "name: Tiny Car\nquantity: 3\n");
        [$status, $html] = SetPage::render(new Library($this->dir), new Catalog($this->dir), new I18n('en'), [], '5', 'lego/10002');
        $this->assertSame(200, $status);
        $this->assertStringNotContainsString('id="quantity-form"', $html);
        $this->assertStringContainsString('<strong id="quantity-shown">3</strong>', $html);
        $this->assertStringContainsString('data-mode="simple"', $html);
    }

    public function testUnknownSet(): void
    {
        foreach (['9999', '../etc', ''] as $id) {
            [$status, $html] = $this->render($id);
            $this->assertSame(404, $status);
            $this->assertStringContainsString('This set does not exist.', $html);
            $this->assertStringNotContainsString('quantity-form', $html);
        }
    }

    public function testLinksToTheViewerOnlyWithInstructions(): void
    {
        $this->file('sets/lego/6080/set.txt', "name: Castle\n");
        $this->file('sets/lego/6080/a.pdf', '%PDF-1.4');
        $this->file('sets/lego/6080/b.pdf', '%PDF-1.4');
        $this->file('sets/lego/6081/set.txt', "name: Harbor\n");
        [, $html] = $this->render('lego/6080');
        $this->assertStringContainsString('href="viewer.php?id=lego%2F6080&amp;doc=2">', $html);
        $this->assertStringContainsString('<span class="booklet-name">Booklet 2</span>', $html);
        $this->assertStringNotContainsString('Open instructions', $html);
        [, $none] = $this->render('lego/6081');
        $this->assertStringNotContainsString('viewer.php', $none);
    }

    public function testSetWithItsPartsAndCopies(): void
    {
        $this->installCatalog();
        $this->file('sets/lego/6080/set.txt', "name: <Old> Castle\nquantity: 2\nyear: 1984\ntheme: Sample Castle\npieces: 679\nimage: 6080_Prod.jpg\n");
        $this->file('sets/lego/6080/6080_Prod.jpg', 'x');
        $inv = PartsInventory::fromCatalog(new Catalog($this->dir), '6080-1');
        PartsInventory::write("{$this->dir}/sets/lego/6080/parts.tsv", $inv['meta'], $inv['rows']);
        [$status, $html] = $this->render('lego/6080');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('<title>&lt;Old&gt; Castle · Studstash</title>', $html);
        $this->assertStringContainsString('<a class="nav-link" href="./" aria-current="page">Sets</a>', $html, 'a set belongs to Sets (#120)');
        $this->assertStringContainsString('<a id="set-back" class="set-back" href="./">← Back</a>', $html);
        $this->assertStringContainsString('#6080 · 1984 · Sample Castle · 679 pieces', $html);
        $this->assertStringContainsString('src="/downloads/sets/lego/6080/6080_Prod.jpg"', $html);
        $this->assertStringContainsString('data-id="lego/6080"', $html);
        $this->assertStringContainsString('max="999" step="1" value="2"', $html);
        $this->assertStringContainsString('Per copy; the parts library counts them 2 times.', $html);
        $this->assertStringContainsString('Inventory version 1 of 1.', $html);
        $this->assertStringContainsString('href="parts.php?set=lego%2F6080"', $html);
        $this->assertStringContainsString('<span class="part-name">Sample Knight</span>', $html);
        $this->assertStringContainsString('<div class="part-color">Minifigure</div>', $html);
        $this->assertStringContainsString('<span class="part-name">Brick 2 x 4</span>', $html);
        $this->assertStringContainsString('<span class="swatch" data-rgb="C91A09"></span>Red', $html);
        $this->assertStringContainsString('<span class="spare">spare</span>', $html);
        $this->assertStringContainsString('src="part-image.php?part=3001&amp;color=4"', $html);
        $this->assertStringContainsString('src="part-image.php?fig=fig-000001"', $html);
        $this->assertStringContainsString('<span class="part-img part-img--none" aria-hidden="true"></span>', $html);
        $this->assertStringContainsString('<script src="js/set.js?v=5"></script>', $html);
        $this->assertStringContainsString('"setpage.saved":"Saved: %d copies."', $html);
    }

    public function testMissingParts(): void
    {
        $this->installCatalog();
        $this->file('sets/lego/6080/set.txt', "name: Castle\nquantity: 2\n");
        $inv = PartsInventory::fromCatalog(new Catalog($this->dir), '6080-1');
        PartsInventory::write("{$this->dir}/sets/lego/6080/parts.tsv", $inv['meta'], $inv['rows']);
        [, $html] = $this->render('lego/6080');
        $this->assertStringContainsString('<p id="set-incomplete" class="set-incomplete" hidden>', $html);
        $this->assertStringContainsString('aria-pressed="false" data-part="3001" data-color="4" data-spare="0" data-kind="part">Missing</button>', $html);
        $this->assertStringNotContainsString('part-row--missing', $html);
        $this->assertStringContainsString('<script src="js/missing.js?v=5"></script>', $html);

        $this->file('sets/lego/6080/missing.tsv', "part\tcolor\tquantity\tspare\tkind\n3001\t4\t3\t0\tpart\n3024\t15\t1\t1\tpart\nfig-000001\t-\t1\t0\tminifig\n4073\t14\t1\t1\tpart\n");
        file_put_contents("{$this->dir}/sets/lego/6080/set.txt", "name: Castle\n");
        [, $html] = $this->render('lego/6080', 'de');
        $this->assertStringContainsString('<a href="missing.php">Unvollständig: 6 Teile fehlen</a>', $html);
        $this->assertStringContainsString('aria-pressed="true" data-part="3001" data-color="4" data-spare="0" data-kind="part">Fehlt</button>', $html);
        $this->assertStringContainsString('max="10" step="1" value="3" data-part="3001"', $html);
        $this->assertStringContainsString('max="2" step="1" value="1" data-part="3024" data-color="15" data-spare="1"', $html);
        $this->assertStringContainsString('max="2" step="1" value="1" data-part="fig-000001"', $html);
        // one spare 4073 in the box: nothing to count
        $this->assertStringContainsString('<span class="missing-count">1 fehlen</span>', $html);
        $this->assertSame(4, substr_count($html, 'part-row part-row--missing'));
    }

    public function testSetWithoutPartsList(): void
    {
        $this->file('30640/name.txt', 'Cute Pug');
        [$status, $html] = $this->render('30640', 'de');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Noch keine Teileliste.', $html);
        $this->assertStringContainsString('value="1"', $html);
        $this->assertStringNotContainsString('set-picture', $html);
    }

    public function testScriptKeysAreTranslated(): void
    {
        foreach (['set.js', 'missing.js'] as $file) {
            $script = (string) file_get_contents(dirname(__DIR__, 2) . "/public/js/$file");
            preg_match_all("/tr\\('([a-z_.]+)'/", $script, $m);
            foreach (array_unique($m[1]) as $key) {
                $this->assertContains($key, SetPage::JS_KEYS, "$key used in $file");
            }
        }
    }

    public function testPictureScriptKeysAreTranslated(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 2) . '/public/js/pictures.js');
        preg_match_all("/(?:tr\\(|I18N\\[|, )'((?:pictures|status)\\.[a-z_.]+)'/", $script, $m);
        $this->assertNotSame([], $m[1]);
        foreach (array_unique($m[1]) as $key) {
            $this->assertContains($key, SetPage::PICTURE_KEYS, "$key used in pictures.js");
        }
    }

    public function testPicturesCreditAndShopLink(): void
    {
        // #217: the Rebrickable picture is the main one and credited, the box stays in the gallery
        $this->file('sets/lego/10031/set.txt', "name: Tree House\nimage: catalog-image.png\nimage_source: rebrickable\nadded_picture: added-1.jpg\nshop_url: https://www.lego.com/en-gb/product/tree-house-10031\ninstructions_arrived: " . gmdate('Y-m-d') . "\n");
        $this->file('sets/lego/10031/catalog-image.png', 'png');
        $this->file('sets/lego/10031/10031_Box1_v29.png', 'png');
        $this->file('sets/lego/10031/added-1.jpg', 'jpg');
        $this->file('sets/lego/10031/6000311.pdf', '%PDF');
        $this->file('sets/lego/10031/6000311.png', 'png');
        [, $html] = $this->render('lego/10031');
        $this->assertStringContainsString('<figcaption class="set-picture-credit">Picture: <a href="https://rebrickable.com/" rel="noopener noreferrer">Rebrickable</a></figcaption>', $html);
        $this->assertStringContainsString('<a id="set-shop" class="btn" href="https://www.lego.com/en-gb/product/tree-house-10031" target="_blank" rel="noopener noreferrer">LEGO shop page</a>', $html);
        $this->assertSame(3, substr_count($html, 'class="picture-item'), 'the booklet cover is no picture of the set');
        $this->assertStringContainsString('<strong class="picture-main-label">Main picture</strong>', $html);
        $this->assertSame(2, substr_count($html, 'class="btn btn-small picture-use"'));
        $this->assertStringContainsString('data-file="10031_Box1_v29.png"', $html);
        $this->assertStringContainsString('<span class="picture-note">Added by hand</span>', $html);
        $this->assertStringContainsString('id="picture-files"', $html);
        $this->assertStringContainsString('id="shop-form"', $html);
        $this->assertStringContainsString('"pictures.adding":"Adding the pictures', $html);
        // the "arrived" sentence is gone (#217); the card keeps its badge
        $this->assertStringNotContainsString('set-new-instructions', $html);

        // simple mode: the pictures and the shop link, nothing that changes the set
        [, $simple] = SetPage::render(new Library($this->dir), new Catalog($this->dir), new I18n('en'), [], '5', 'lego/10031', null, null, false, '', true, 'en-gb');
        $this->assertStringContainsString('id="set-shop"', $simple);
        $this->assertStringContainsString('class="picture-item', $simple);
        $this->assertStringNotContainsString('picture-use', $simple);
        $this->assertStringNotContainsString('id="picture-files"', $simple);
        $this->assertStringNotContainsString('id="shop-form"', $simple);
    }

    public function testDefaultShopLinkAndNoGalleryForOnePictureInSimpleMode(): void
    {
        $this->file('sets/lego/10002/set.txt', "name: Car\nimage: 10002_Prod.png\n");
        $this->file('sets/lego/10002/10002_Prod.png', 'png');
        $this->file('sets/nanoblock/NBH-1/set.txt', "name: Bird\n");
        [, $simple] = SetPage::render(new Library($this->dir), new Catalog($this->dir), new I18n('en'), [], '5', 'lego/10002', null, null, false, '', true, 'fr-fr');
        $this->assertStringContainsString('href="https://www.lego.com/fr-fr/product/10002"', $simple);
        $this->assertStringNotContainsString('id="set-gallery"', $simple);
        $this->assertStringNotContainsString('set-picture-credit', $simple);
        [, $bird] = $this->render('nanoblock/NBH-1');
        $this->assertStringNotContainsString('id="set-shop"', $bird);
        $this->assertStringContainsString('id="set-gallery"', $bird, 'advanced mode can add pictures');
        $this->assertStringNotContainsString('class="picture-list"', $bird);
    }

    public function testCorrections(): void
    {
        $this->installCatalog();
        $this->file('sets/lego/6080/set.txt', "name: Castle\nspares: no\n");
        $this->file('sets/lego/6080/parts-adjust.tsv', "part\tcolor\tquantity\tspare\tkind\tnote\tdate\n3001\t4\t-1\t1\tpart\t<lost>\t2026-12-01\n3005\t1\t2\t0\tpart\t\t\n");
        [, $html] = $this->render('lego/6080');
        $this->assertStringContainsString('<input type="checkbox" data-action="spares" data-set-id="lego/6080">', $html, 'spares off: not checked');
        $this->assertStringContainsString('<span class="correction-qty">-1</span>', $html);
        $this->assertStringContainsString('<span class="correction-qty">+2</span>', $html);
        $this->assertStringContainsString('<span class="part-line-name">Brick 2 x 4</span>', $html);
        $this->assertStringContainsString('Red · spare</span>', $html);
        $this->assertStringContainsString('&lt;lost&gt; · 2026-12-01', $html);
        $this->assertStringContainsString('data-action="adjust_remove" data-set-id="lego/6080" data-index="1"', $html);
        $this->assertStringContainsString('<form class="corrections-form" data-action="adjust_add">', $html);
        $this->assertStringContainsString('<input name="quantity" type="number" step="1" required value="1">', $html, 'signed: no minimum');
        $this->assertStringContainsString('<script src="js/corrections.js?v=5"></script>', $html);
        $this->assertStringContainsString('"corrections.saving":"Saving…"', $html);
        $this->file('sets/lego/6080/set.txt', "name: Castle\n");
        $this->assertStringContainsString('data-set-id="lego/6080" checked>', $this->render('lego/6080')[1]);
    }
}
