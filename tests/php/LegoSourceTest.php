<?php

declare(strict_types=1);

namespace Studstash\Tests;

use Studstash\HttpClient;
use Studstash\LegoSource;
use Studstash\SetId;
use Studstash\SourceException;

/** The page patterns (ported from tests/test_fetch_regex.sh), the JSON page of December 2026 (#211) and lookups against the simulator. */
final class LegoSourceTest extends TestCase
{
    private const BASE = 'https://www.lego.com';

    public function testInstructionUrlsIgnoreUnrelatedLinks(): void
    {
        $html = '<a href="https://www.lego.com/cdn/product-assets/product.bi.core.pdf/6308552.pdf">1</a>'
            . '<a href="https://www.lego.com/cdn/product-assets/product.bi.core.pdf/6308553.pdf">2</a>'
            . '<a href="https://www.lego.com/cdn/product-assets/product.bi.core.pdf/6308553.pdf">dup</a>'
            . '<img src="https://www.lego.com/cdn/product-assets/product.bi.core.png/6308552.png">'
            . '<a href="https://example.com/not-a-lego-asset.pdf">x</a>';
        $this->assertSame([
            'https://www.lego.com/cdn/product-assets/product.bi.core.pdf/6308552.pdf',
            'https://www.lego.com/cdn/product-assets/product.bi.core.pdf/6308553.pdf',
            'https://www.lego.com/cdn/product-assets/product.bi.core.png/6308552.png',
        ], LegoSource::parseAssets($html, self::BASE));
    }

    public function testPictureUrlsAreSplitOutOfSrcset(): void
    {
        // a lazy pattern once captured the whole srcset, and curl could not name the file
        $p = 'https://www.lego.com/cdn/product-assets/product.img.pri/';
        $html = "<img srcset=\"{$p}31099_Prod.jpg?q=80 1x, {$p}31099_Prod_2x.jpg?q=80 2x, {$p}31099_Prod_3x.jpg?q=80 3x\" />"
            . "<img src=\"{$p}31099_Box.jpg?q=90&w=400\">";
        $urls = LegoSource::parseAssets($html, self::BASE);
        $this->assertSame(["{$p}31099_Box.jpg", "{$p}31099_Prod.jpg", "{$p}31099_Prod_2x.jpg", "{$p}31099_Prod_3x.jpg"], $urls);
    }

    public function testNameIsAnchoredOnTheSetNumberNotTheFirstName(): void
    {
        $html = '{"name":"Neu","__typename":"Badge"},{"name":"SMART Play"},'
            . '{"name":"Propellerflugzeug é \"x\"","setNumber":"31099","price":1},'
            . '<meta property="og:title" content="LEGO Creator 31099">';
        $this->assertSame('Propellerflugzeug é "x"', LegoSource::parseName($html, '31099'));
    }

    public function testOgTitleFallback(): void
    {
        $this->assertSame('Cute & Pug', LegoSource::parseName('<meta property="og:title" content="Cute &amp; Pug">', '30640'));
        $this->assertSame('og', LegoSource::parseName('{"name":" ","setNumber":"1"}<meta property="og:title" content="og">', '1'));
        $this->assertNull(LegoSource::parseName('<meta property="og:title" content=" ">', '1'));
        $this->assertNull(LegoSource::parseName('<html>retired, no assets</html>', '10848'));
    }

    /** A page in the shape of December 2026 (#211), synthetic: made-up numbers and names. */
    private static function jsonPage(array $sets, string $extra = ''): string
    {
        $state = ['customerService' => []];
        foreach ($sets as $number => $set) {
            $state['customerService']['getBuildingInstructionsForSet({"setNumber":"' . $number . '"})'] = ['status' => 'ok', 'data' => ['setNumber' => (string) $number] + $set];
        }
        return '<html><head><script id="__INITIAL_PROPS__" type="application/json" nonce="x">{"a":1}</script>'
            . '<script type="application/json">not json</script>' . $extra
            . '<script id="__NEXT_DATA__" type="application/json">' . json_encode(['props' => ['pageProps' => $state]], JSON_UNESCAPED_SLASHES) . '</script></head></html>';
    }

    private static function booklet(string $pdf, ?string $element, bool $extra = false, mixed $cover = null): array
    {
        return [
            'isAdditionalInfoBooklet' => $extra,
            'sequence' => $element === null ? null : ['total' => '9', 'element' => $element],
            'pdf' => ['coverImage' => ['src' => $cover], 'pdfUrl' => $pdf],
        ];
    }

    public function testJsonBookletsInTheirSequenceWithExtraBookletsLast(): void
    {
        $cdn = 'https://assets.prod.dbix.i.lego.com/pdf/90001';
        $img = 'https://imageresizer.prod.dbix.i.lego.com';
        $html = self::jsonPage([
            '90002' => ['name' => 'Another Set', 'buildingInstructions' => [self::booklet("$cdn/1111111.pdf", '1')]],
            '90001' => [
                'name' => ' Test  Tower ',
                'setImage' => ['src' => "$img/legocdn/live/cdn/cs/catalog/assets/blt1/1/90001_Box1_v29.png"],
                'buildingInstructions' => [
                    self::booklet("$cdn/7000003.pdf", '1', true, "$img/products/pdf/90001/7000003.png"),
                    self::booklet("$cdn/7000002.pdf", '2', false, "$img/products/pdf/90001/7000002.png"),
                    self::booklet("$cdn/7000001.pdf", '1', false, "$img/products/pdf/90001/7000001.png"),
                    self::booklet("$cdn/7000001.pdf", '3'),
                    self::booklet("$cdn/7000004.pdf", null, false, 'https://evil.example/x.png'),
                    self::booklet('https://evil.example/pdf/90001/6666666.pdf', '4'),
                    self::booklet('javascript:alert(1)', '5'),
                    self::booklet("$cdn/7000005.zip", '6'),
                    self::booklet("$cdn/7000006.pdf", '7', false, "$img/products/pdf/90001/7000006.svg"),
                    ['pdfUrl' => "$cdn/7000007.pdf", 'sequence' => ['element' => '8']],
                    'not a booklet',
                ],
            ],
        ]);
        $found = LegoSource::parseJson($html, self::BASE, '90001');
        $this->assertSame('Test Tower', $found['name']);
        $this->assertSame("$img/legocdn/live/cdn/cs/catalog/assets/blt1/1/90001_Box1_v29.png", $found['image']);
        $this->assertSame(
            ["$cdn/7000001.pdf", "$cdn/7000002.pdf", "$cdn/7000006.pdf", "$cdn/7000007.pdf", "$cdn/7000004.pdf", "$cdn/7000003.pdf"],
            array_column($found['booklets'], 'pdf'),
            'by sequence, a booklet without one after those with one, extra booklets last; foreign hosts, other schemes and other files dropped',
        );
        $this->assertSame([false, false, false, false, false, true], array_column($found['booklets'], 'extra'));
        $this->assertSame(["$img/products/pdf/90001/7000001.png", "$img/products/pdf/90001/7000002.png", null, null, null, "$img/products/pdf/90001/7000003.png"], array_column($found['booklets'], 'cover'));
        $this->assertSame(['1111111.pdf'], array_map('basename', array_column(LegoSource::parseJson($html, self::BASE, '90002')['booklets'], 'pdf')));
        $this->assertSame(['name' => null, 'image' => null, 'booklets' => []], LegoSource::parseJson($html, self::BASE, '12345'), 'no set with the number: never another set\'s name or booklets (#225)');
        $unnumbered = '<script type="application/json">{"data":{"name":"Plain","buildingInstructions":[]}}</script>';
        $this->assertSame('Plain', LegoSource::parseJson($unnumbered, self::BASE, '12345')['name'], 'a set without a number is taken');
    }

    public function testJsonPagesWithoutBooklets(): void
    {
        $none = ['name' => null, 'image' => null, 'booklets' => []];
        $this->assertSame($none, LegoSource::parseJson('<html>no scripts</html>', self::BASE, '1'));
        $this->assertSame($none, LegoSource::parseJson('<script type="application/json">{"props":{}}</script>', self::BASE, '1'));
        $old = self::jsonPage(['6080' => ['name' => '', 'setImage' => ['src' => 'https://www.lego.com/cdn/cs/set/one_missing_brick.svg?x=1'], 'buildingInstructions' => []]]);
        $this->assertSame($none, LegoSource::parseJson($old, self::BASE, '6080'), 'an old set: an empty list, no name, no usable picture');
        $sameHost = self::jsonPage(['1' => ['name' => 'x', 'setImage' => ['src' => 'https://www.lego.com/a/1_Box1.jpg'], 'buildingInstructions' => [self::booklet('https://www.lego.com/pdf/1/1.pdf', '1')]]]);
        $this->assertSame(['https://www.lego.com/pdf/1/1.pdf', 'https://www.lego.com/a/1_Box1.jpg'], [LegoSource::parseJson($sameHost, self::BASE, '1')['booklets'][0]['pdf'], LegoSource::parseJson($sameHost, self::BASE, '1')['image']], 'the host of the page itself is fine');
    }

    public function testLookupOfTheJsonPageAgainstTheSimulator(): void
    {
        $sim = SimServer::url();
        $source = new LegoSource(new HttpClient(5, 0), $sim, 'en-us');
        $found = $source->lookup(SetId::parse('10032'));
        $this->assertSame('Json Race Car', $found->name);
        $picture = "$sim/legocdn/live/cdn/cs/catalog/assets/blt0000sim10032/1/LEGO_10032_Box1_v29_1488.png";
        $this->assertSame([
            "$sim/pdf/10032/6000322.pdf",
            "$sim/pdf/10032/6000321.pdf",
            "$sim/pdf/10032/6000320.pdf",
            "$sim/products/pdf/10032/6000322.png",
            "$sim/products/pdf/10032/6000321.png",
            "$sim/products/pdf/10032/6000320.png",
            $picture,
        ], $found->assets);
        $this->assertSame([$picture], $found->pictures);
        $this->assertSame(["$sim/pdf/10032/6000320.pdf"], $found->extras);
        $this->assertSame('6000322.png', $found->fileNames["$sim/products/pdf/10032/6000322.png"]);
        $this->assertTrue($found->hasInstructions());

        $this->assertSame([], $found->optional, 'covers the page lists are no guesses');

        // the only cover is the set's picture (71829, #217): it stays the picture, the booklet's own
        // cover is asked for at the address derived from its PDF and may not exist
        $tree = $source->lookup(SetId::parse('10031'));
        $this->assertSame(["$sim/pdf/10031/6000311.pdf", "$sim/products/pdf/10031/6000311.png", "$sim/legocdn/live/cdn/cs/catalog/assets/blt0000sim10031/1/10031_Box1_v29.png"], $tree->assets);
        $this->assertSame(["$sim/products/pdf/10031/6000311.png" => '6000311.png'], $tree->fileNames);
        $this->assertSame(["$sim/products/pdf/10031/6000311.png"], $tree->optional);
        $this->assertSame([], $tree->extras);

        $empty = $source->lookup(SetId::parse('10033'));
        $this->assertSame('Json Without Booklets', $empty->name);
        $this->assertSame([], $empty->assets);
        $this->assertFalse($empty->hasInstructions());
    }

    public function testTheCoverAddressIsDerivedFromThePdf(): void
    {
        // the real CDN: PDFs on assets.prod…, covers on imageresizer.prod… (#217)
        $this->assertSame('https://imageresizer.prod.dbix.i.lego.com/products/pdf/71829/6556879.png', LegoSource::coverUrl('https://assets.prod.dbix.i.lego.com/pdf/71829/6556879.pdf'));
        $this->assertSame('http://127.0.0.1:8866/products/pdf/42652/6554535.png', LegoSource::coverUrl('http://127.0.0.1:8866/pdf/42652/6554535.pdf'));
        foreach (['https://www.lego.com/cdn/product-assets/product.bi.core.pdf/6000001.pdf', 'https://assets.prod.dbix.i.lego.com/pdf/x/1.pdf', 'not a url', '/pdf/1/2.pdf'] as $other) {
            $this->assertNull(LegoSource::coverUrl($other), $other);
        }
        // a booklet already stored: from its file name, for the real lego.com or the simulator
        $this->assertSame('https://imageresizer.prod.dbix.i.lego.com/products/pdf/71829/6556879.png', LegoSource::storedCoverUrl('71829', '6556879.pdf', 'https://www.lego.com'));
        $this->assertSame('http://sim:1/products/pdf/42652/6554535.png', LegoSource::storedCoverUrl('42652', '6554535.pdf', 'http://sim:1/'));
        $this->assertNull(LegoSource::storedCoverUrl('42652', 'scans.pdf', 'https://www.lego.com'));
        $this->assertNull(LegoSource::storedCoverUrl('my-build', '1.pdf', 'https://www.lego.com'));
    }

    public function testTheShopPageOfASet(): void
    {
        $this->assertSame('https://www.lego.com/de-de/product/71829', LegoSource::shopUrl(SetId::parse('71829-1'), 'de-de'));
        $this->assertSame('https://www.lego.com/en-gb/product/21103', LegoSource::shopUrl(SetId::parse('21103'), 'en-gb'));
        $this->assertSame('https://www.lego.com/de-de/product/21103', LegoSource::shopUrl(SetId::parse('21103'), '../x'));
    }

    public function testLookupAgainstTheSimulator(): void
    {
        $source = new LegoSource(new HttpClient(5, 0), SimServer::url(), 'en-us');
        $this->assertSame('lego.com', $source->name());
        $found = $source->lookup(SetId::parse('6080-1'));
        $this->assertSame('Old Castle', $found->name);
        $this->assertSame(SimServer::url() . '/en-us/service/building-instructions/6080', $found->pageUrl);
        $this->assertCount(3, $found->assets);

        $retired = $source->lookup(SetId::parse('10004'));
        $this->assertSame([], $retired->assets);
    }

    public function testLookupFailures(): void
    {
        $source = new LegoSource(new HttpClient(5, 0), SimServer::url());
        foreach (['99999' => 'HTTP 404', '10005' => 'HTTP 500'] as $number => $why) {
            try {
                $source->lookup(SetId::parse((string) $number));
                $this->fail('no exception');
            } catch (SourceException $e) {
                $this->assertStringContainsString("($why)", $e->getMessage());
            }
        }
        try {
            (new LegoSource(new HttpClient(1, 0), 'http://127.0.0.1:9'))->lookup(SetId::parse('1'));
            $this->fail('no exception');
        } catch (SourceException $e) {
            $this->assertMatchesRegularExpression('/\((?!HTTP)[^)]+\)$/', $e->getMessage());
        }
        $this->expectException(SourceException::class);
        $this->expectExceptionMessage('lego.com only has LEGO sets');
        $source->lookup(SetId::parse('nanoblock/NBH-1'));
    }

    public function testLegoComsGenericPageMeansItDoesNotKnowTheSet(): void
    {
        // #225: 2847 got a page with an empty setNumber, no name and no booklets, and a generic og:title
        try {
            (new LegoSource(new HttpClient(5, 0), SimServer::url()))->lookup(SetId::parse('6093'));
            $this->fail('no exception');
        } catch (SourceException $e) {
            $this->assertTrue($e->unknown());
            $this->assertStringContainsString('does not know the set: ' . SimServer::url() . '/de-de/service/building-instructions/6093 is a generic page without set 6093', $e->getMessage());
        }
        $page = '<meta property="og:title" content="Building Instructions">' . self::jsonPage(['' => ['name' => '', 'buildingInstructions' => []]]);
        $http = new class ($page) extends HttpClient {
            public function __construct(private readonly string $page)
            {
                parent::__construct(1, 0);
            }

            public function get(string $url): array
            {
                return ['status' => 200, 'body' => $this->page, 'error' => ''];
            }
        };
        $this->expectException(SourceException::class);
        $this->expectExceptionCode(SourceException::UNKNOWN);
        (new LegoSource($http))->lookup(SetId::parse('2847'));
    }

    public function testFailuresAreNotUnknownSets(): void
    {
        try {
            (new LegoSource(new HttpClient(5, 0), SimServer::url()))->lookup(SetId::parse('10005'));
            $this->fail('no exception');
        } catch (SourceException $e) {
            $this->assertFalse($e->unknown());
        }
    }
}
