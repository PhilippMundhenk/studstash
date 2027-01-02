<?php

declare(strict_types=1);

namespace Studstash\SourceSim;

require_once __DIR__ . '/LdrawSim.php';
require_once __DIR__ . '/LabelerSim.php';
require_once __DIR__ . '/CobiSim.php';
require_once __DIR__ . '/RebrickableApiSim.php';
require_once __DIR__ . '/BrickognizeSim.php';

/**
 * Imitates the sources of the tests, all on one host under different paths:
 *  - lego.com's building instructions pages and asset CDN: the page carries the name in the embedded
 *    JSON (after badge names) and in og:title, the instruction PDFs with their thumbnails, and the
 *    pictures inside a srcset; a set with "shape": "json" gets the page of December 2026 instead
 *    (#211): the set as JSON in __NEXT_DATA__ with the booklets (sequence, extra booklets, covers)
 *    and the set's picture on the instruction CDN paths (/pdf/, /products/pdf/, /legocdn/);
 *  - archive.org's advanced search, metadata and download endpoints;
 *  - brickinstructions.com's set pages and page scans (JPEG).
 * Sets come from sets.json; per set an index status, an og:title-only page, missing files, an
 * archive item, scans and lego.com's generic page (#225) can be simulated (see the keys there).
 * Unknown sets get a 404.
 *  - Rebrickable's CSV dumps (cdn.rebrickable.com/media/downloads/<table>.csv.gz) from the small
 *    synthetic tables in rebrickable/, with a Last-Modified header, and the pictures they link to.
 *    Below /broken/ a GET of inventory_parts fails with HTTP 500 (HEAD works), below /corrupt/ the
 *    sets table is not gzip, below /wrongcols/ the sets table has a renamed column.
 *  - LDraw's OMR and parts library for the 3D models (#42), see LdrawSim.php.
 *  - a Labeler for the labels (#35), see LabelerSim.php.
 *  - COBI's manuals catalog and manuals (#62), see CobiSim.php.
 *  - Rebrickable's API for the MOCs of the Build tab (#144), see RebrickableApiSim.php.
 *  - Brickognize for the part suggestions from a photo (#142), see BrickognizeSim.php.
 */
final class Simulator
{
    /** A 1x1 PNG (the browser tests' fixtures use the same). */
    public const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    /** A 1x1 JPEG for the page scans. */
    public const JPEG = '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';

    /** Block colours of the synthetic pictures. */
    private const COLOURS = [[0xC6, 0x28, 0x28], [0x2A, 0x6F, 0xDB], [0xFF, 0xC8, 0x3D], [0x2E, 0x7D, 0x32], [0xF5, 0x7C, 0x00], [0x6A, 0x1B, 0x9A], [0x45, 0x5A, 0x64], [0xF4, 0xF4, 0xF4]];

    /** When the simulated dumps were built, sent as Last-Modified. */
    /** Parts whose full element picture is gone (#119); the thumbnail is there unless in NO_THUMB. */
    public const NO_ELEMENT_PICTURE = ['4073', '3024'];
    public const NO_THUMB = ['3024'];
    /** Parts with an LDraw render (/media/parts/ldraw/<colour>/<part>.png). */
    public const LDRAW_RENDERS = ['3024'];

    /** How long a picture below /slow/ takes (#118). */
    public const SLOW_MS = 1500;

    public const DUMP_DATE = 'Sat, 05 Dec 2026 07:12:00 GMT';

    /** @var array<string, array<string, mixed>> */
    private array $sets;

    public function __construct(string $setsFile, private readonly string $dumpDir = __DIR__ . '/rebrickable')
    {
        $this->sets = (array) json_decode((string) file_get_contents($setsFile), true);
    }

    /**
     * @param array<string, string> $headers request headers, for the fake Labeler (#35)
     * @return array{0: int, 1: string, 2: string, 3?: array<string, string>} status, content type, body, headers
     */
    public function handle(string $method, string $uri, string $base, string $body = '', array $headers = []): array
    {
        $path = (string) parse_url($uri, PHP_URL_PATH);
        // the fake Labeler takes POST requests (#35)
        $labeler = (new LabelerSim())->handle($method, $uri, $body, $headers);
        if ($labeler !== null) {
            return $labeler;
        }
        // Brickognize takes POST requests too (#142)
        $brickognize = (new BrickognizeSim())->handle($method, $uri, $body);
        if ($brickognize !== null) {
            return $brickognize;
        }
        if ($method !== 'GET' && $method !== 'HEAD') {
            return [405, 'text/plain', 'method not allowed'];
        }
        // Rebrickable's API: MOCs and their parts (#144)
        $api = (new RebrickableApiSim())->handle($uri, $base, $headers);
        if ($api !== null) {
            return $api;
        }
        // LDraw: the OMR and the parts library (#42)
        $ldraw = (new LdrawSim())->handle($path, $uri, $base);
        if ($ldraw !== null) {
            return $ldraw;
        }
        // COBI's manuals catalog and manuals (#62)
        $cobi = (new CobiSim())->handle($path, $base);
        if ($cobi !== null) {
            return $cobi;
        }
        if (preg_match('#^/[a-z]{2}-[a-z]{2}/service/building-instructions/([0-9]+)$#', $path, $m)) {
            return $this->page($m[1], $base);
        }
        if ($path === '/advancedsearch.php') {
            return $this->archiveSearch($uri);
        }
        if (preg_match('#^/metadata/([\w.-]+)$#', $path, $m)) {
            return $this->archiveMetadata($m[1]);
        }
        if (preg_match('#^/download/([\w.-]+)/(.+)$#', $path, $m)) {
            return $this->archiveDownload($m[1], rawurldecode($m[2]));
        }
        if (preg_match('#^/lego_instructions/set/([0-9]+)$#', $path, $m)) {
            return $this->scanPage($m[1], $base);
        }
        if (preg_match('#^/instructions/\d{5}/([0-9]+)/(\d{3})\.jpg$#', $path, $m)) {
            return $this->scan($m[1], (int) $m[2]);
        }
        if (preg_match('#^/cdn/product-assets/product\.(bi\.core\.\w{3}|img\.pri)/([\w.-]+)$#', $path, $m)) {
            return $this->asset($m[2], $m[1] !== 'img.pri');
        }
        // lego.com's instruction CDN since December 2026 (#211): PDFs, booklet covers, set pictures
        if (preg_match('#^/(?:pdf|products/pdf)/[0-9]+/([0-9]+\.(?:pdf|png))$#', $path, $m)) {
            return $this->asset($m[1], str_ends_with($m[1], '.png'));
        }
        if (preg_match('#^/legocdn/live/cdn/cs/catalog/assets/\w+/\d+/([\w.-]+)$#', $path, $m)) {
            return $this->asset($m[1], false);
        }
        if (preg_match('#^/(?:(broken|corrupt|wrongcols|slow)/)?media/downloads/([a-z_]+)\.csv\.gz$#', $path, $m)) {
            return $this->dump($m[2], $m[1], $base . ($m[1] !== '' ? "/{$m[1]}" : ''), $method);
        }
        // the catalog's pictures, always PNGs behind .jpg names: parts, minifigures, sets; below /slow/
        // each takes SLOW_MS, like a CDN under load (#118)
        if (str_starts_with($path, '/slow/media/') && !str_starts_with($path, '/slow/media/downloads/')) {
            usleep(self::SLOW_MS * 1000);
        }
        if (preg_match('#^/(?:(?:broken|corrupt|wrongcols|slow)/)?media/(thumbs/)?parts/elements/([\w.-]+?)-(-?\d+)\.jpg(/250x250p\.jpg)?$#', $path, $m)) {
            // as on the real CDN, some full element pictures are gone while the thumbnail exists (#119)
            $thumb = ($m[1] ?? '') !== '' && ($m[4] ?? '') !== '';
            if (($m[1] ?? '') !== '' && !$thumb || in_array($m[2], $thumb ? self::NO_THUMB : self::NO_ELEMENT_PICTURE, true)) {
                return [404, 'text/plain', 'not found'];
            }
            return [200, 'image/jpeg', $this->partPicture($m[2])];
        }
        if (preg_match('#^/media/parts/ldraw/(-?\d+)/([\w.-]+)\.png$#', $path, $m)) {
            return in_array($m[2], self::LDRAW_RENDERS, true) ? [200, 'image/png', $this->partPicture($m[2])] : [404, 'text/plain', 'not found'];
        }
        if (preg_match('#^/(?:(?:broken|corrupt|wrongcols|slow)/)?media/sets/(fig-[\w.-]+)\.jpg$#', $path)) {
            return [200, 'image/jpeg', self::minifigPicture()];
        }
        if (preg_match('#^/(?:(?:broken|corrupt|wrongcols|slow)/)?media/sets/([\w.-]+\.jpg)$#', $path, $m)) {
            return [200, 'image/jpeg', self::picture($m[1], false)];
        }
        return [404, 'text/plain', 'not found'];
    }

    /** @return array{0: int, 1: string, 2: string} */
    private function page(string $number, string $base): array
    {
        $set = $this->sets[$number] ?? null;
        if (!is_array($set) || !empty($set['no_lego'])) {
            return [404, 'text/html', '<html><body>Page not found</body></html>'];
        }
        if (isset($set['index_status'])) {
            return [(int) $set['index_status'], 'text/html', 'simulated failure'];
        }
        if (!empty($set['generic'])) {
            return $this->genericPage($number, $base);
        }
        $name = (string) $set['name'];
        if (($set['shape'] ?? '') === 'json') {
            return $this->jsonPage($number, $set, $base);
        }
        $props = [['name' => 'Neu', '__typename' => 'Badge'], ['name' => 'SMART Play', '__typename' => 'Category']];
        if (empty($set['og_only'])) {
            $props[] = ['name' => $name, 'setNumber' => $number, '__typename' => 'Product'];
        }
        $json = json_encode(['props' => $props]);
        $html = '<!doctype html><html><head><meta property="og:title" content="' . htmlspecialchars($name) . '">'
            . "<title>LEGO $number</title></head><body>\n<script type=\"application/json\">$json</script>\n";
        foreach ($set['instructions'] as $bi) {
            $html .= "<a href=\"$base/cdn/product-assets/product.bi.core.pdf/$bi.pdf\">PDF</a>\n"
                . "<img src=\"$base/cdn/product-assets/product.bi.core.png/$bi.png\">\n";
        }
        foreach ($set['images'] as $img) {
            $url = "$base/cdn/product-assets/product.img.pri/$img";
            $html .= "<img srcset=\"$url?q=80 1x, $url?q=80&amp;w=800 2x\" src=\"$url?q=90&w=400\">\n";
        }
        return [200, 'text/html; charset=utf-8', $html . '</body></html>'];
    }

    /**
     * The page of December 2026 (#211), in the shape of the real one: the set as JSON inside
     * __NEXT_DATA__, the booklets listed in reverse with their place in sequence (so the order must
     * come from there), extra booklets marked, the first cover the set's picture when "cover_is_picture".
     *
     * @param array<string, mixed> $set
     * @return array{0: int, 1: string, 2: string}
     */
    private function jsonPage(string $number, array $set, string $base): array
    {
        $image = isset($set['images'][0]) ? "$base/legocdn/live/cdn/cs/catalog/assets/blt0000sim{$number}/1/{$set['images'][0]}" : null;
        $all = [...$set['instructions'], ...($set['extras'] ?? [])];
        $booklets = [];
        foreach ($all as $i => $bi) {
            $extra = in_array($bi, $set['extras'] ?? [], true);
            $cover = $i === 0 && !empty($set['cover_is_picture']) && $image !== null ? $image : "$base/products/pdf/$number/$bi.png";
            $booklets[] = [
                '__typename' => 'BuildingInstruction',
                'isAdditionalInfoBooklet' => $extra,
                'sequence' => ['__typename' => 'Sequence', 'total' => (string) count($set['instructions']), 'element' => (string) ($extra ? 1 : $i + 1)],
                'pdf' => ['__typename' => 'PDF', 'coverImage' => ['src' => $cover, 'alt' => $set['name']], 'pdfUrl' => "$base/pdf/$number/$bi.pdf", 'fileSize' => '0'],
            ];
        }
        $data = [
            '__typename' => 'CS_BuildingInstructionData',
            'name' => $set['name'],
            'setNumber' => $number,
            'year' => '2026',
            'setImage' => $image === null ? null : ['src' => $image, 'alt' => $set['name']],
            'buildingInstructions' => array_reverse($booklets),
        ];
        $next = ['props' => ['pageProps' => ['initialApolloState' => [
            'customerService' => [
                'placeholderImage' => ['src' => "$base/cdn/cs/set/assets/blt0000/one_missing_brick.webp"],
                'getBuildingInstructionsForSet({"setNumber":"' . $number . '"})' => ['status' => 'ok', 'data' => $data],
            ],
        ]]], 'page' => '/[locale]/service/building-instructions/[setId]'];
        $html = '<!doctype html><html><head><meta property="og:title" content="' . htmlspecialchars((string) $set['name']) . '">'
            . "<title>LEGO $number</title></head><body>
"
            . '<script id="__INITIAL_PROPS__" type="application/json">{"locale":"en-us"}</script>' . "
"
            . '<script id="__NEXT_DATA__" type="application/json">' . json_encode($next, JSON_UNESCAPED_SLASHES) . "</script>
";
        return [200, 'text/html; charset=utf-8', $html . '</body></html>'];
    }

    /**
     * lego.com's answer for a set it does not know (#225, seen for 2847 on 2027-01-02): 200 with a
     * generic page whose JSON has an empty set number, no name and no booklets, the number only in
     * the query key, and a generic og:title.
     *
     * @return array{0: int, 1: string, 2: string}
     */
    private function genericPage(string $number, string $base): array
    {
        $data = ['__typename' => 'CS_BuildingInstructionData', 'name' => '', 'setNumber' => '', 'year' => '', 'setImage' => ['src' => "$base/cdn/cs/set/assets/blt0000/one_missing_brick.webp"], 'buildingInstructions' => []];
        $next = ['props' => ['pageProps' => ['initialApolloState' => ['customerService' => [
            'getBuildingInstructionsForSet({"setNumber":"' . $number . '"})' => ['status' => 'ok', 'data' => $data],
        ]]]]];
        $html = '<!doctype html><html><head><meta property="og:title" content="Building Instructions | Official Shop">'
            . "<title>Building Instructions</title></head><body>\n"
            . '<script id="__NEXT_DATA__" type="application/json">' . json_encode($next, JSON_UNESCAPED_SLASHES) . "</script>\n";
        return [200, 'text/html; charset=utf-8', $html . '</body></html>'];
    }

    /** @return array{0: int, 1: string, 2: string} */
    private function asset(string $file, bool $thumbnail): array
    {
        foreach ($this->sets as $set) {
            if (is_array($set) && in_array($file, $set['missing'] ?? [], true)) {
                return [404, 'text/plain', 'not found'];
            }
            // a slow set (#57): every one of its files takes slow_ms, so progress can be watched
            if (is_array($set) && isset($set['slow_ms']) && in_array(pathinfo($file, PATHINFO_FILENAME), [...$set['instructions'] ?? [], ...array_map(fn (string $i): string => pathinfo($i, PATHINFO_FILENAME), $set['images'] ?? [])], true)) {
                usleep((int) $set['slow_ms'] * 1000);
            }
        }
        if (str_ends_with($file, '.pdf')) {
            return [200, 'application/pdf', self::pdf("simulated instructions $file")];
        }
        $style = '';
        foreach ($this->sets as $set) {
            if (is_array($set) && in_array($file, $set['images'] ?? [], true)) {
                $style = (string) ($set['picture'] ?? '');
            }
        }
        // always a PNG, also behind .jpg names: browsers sniff the type
        return [200, str_ends_with($file, '.png') ? 'image/png' : 'image/jpeg', self::picture($file, $thumbnail, $style)];
    }

    /**
     * A real, small PDF for the viewer: $pages pages ("Step N", a growing stack of coloured blocks
     * and the label), plain content streams, so a text search over the bytes finds the label.
     */
    public static function pdf(string $label, int $pages = 4): string
    {
        $label = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $label);
        $kids = [];
        $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>'];
        for ($p = 1; $p <= $pages; $p++) {
            $page = 2 + 2 * $p;
            $kids[] = "$page 0 R";
            $stream = "0.95 0.93 0.91 rg 0 0 420 560 re f\n";
            for ($i = 0; $i < $p; $i++) {
                [$r, $g, $b] = self::COLOURS[($p + $i) % 7];
                $stream .= sprintf("%.2f %.2f %.2f rg 110 %d 200 50 re f\n", $r / 255, $g / 255, $b / 255, 60 + 52 * $i);
            }
            $stream .= "0.1 g BT /F1 30 Tf 30 505 Td (Step $p) Tj ET\nBT /F1 11 Tf 30 24 Td ($label) Tj ET\n";
            $objects[$page] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 420 560] /Resources << /Font << /F1 3 0 R >> >> /Contents ' . ($page + 1) . ' 0 R >>';
            $objects[$page + 1] = '<< /Length ' . strlen($stream) . " >>\nstream\n$stream" . 'endstream';
        }
        $objects[2] = '<< /Type /Pages /Count ' . $pages . ' /Kids [' . implode(' ', $kids) . '] >>';
        ksort($objects);
        $out = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $n => $body) {
            $offsets[$n] = strlen($out);
            $out .= "$n 0 obj\n$body\nendobj\n";
        }
        $xref = strlen($out);
        $out .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $out .= sprintf("%010d 00000 n \n", $offset);
        }
        return $out . "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }

    /**
     * A synthetic picture for the screenshots: a small model of stacked coloured blocks, its shape
     * and colours derived from the file name; a thumbnail is the same on a white instruction page.
     */
    public static function picture(string $file, bool $thumbnail, string $style = ''): string
    {
        // product pictures have a pure white background like the real ones (#127)
        // $style (#126): "portrait" (taller than wide), "transparent" (no background), "dark"
        // (a dark backdrop); several separated by spaces
        $styles = explode(' ', $style);
        $alpha = in_array('transparent', $styles, true);
        [$w, $h] = $thumbnail ? [96, 128] : [320, 240];
        $bg = [0xFF, 0xFF, 0xFF];
        if (!$thumbnail && in_array('portrait', $styles, true)) {
            [$w, $h] = [240, 320];
        }
        if (in_array('dark', $styles, true)) {
            $bg = [0x22, 0x24, 0x28];
        }
        $px = static fn (array $c, int $a = 255): string => $alpha ? pack('C4', ...$c, ...[$a]) : pack('C3', ...$c);
        $bpp = $alpha ? 4 : 3;
        $seed = crc32($file);
        $rows = array_fill(0, $h, str_repeat($px($bg, 0), $w));
        $rect = static function (int $x, int $y, int $rw, int $rh, array $c) use (&$rows, $px, $bpp): void {
            $fill = str_repeat($px($c), $rw);
            for ($yy = $y; $yy < $y + $rh; $yy++) {
                $rows[$yy] = substr_replace($rows[$yy], $fill, $x * $bpp, strlen($fill));
            }
        };
        $u = intdiv($w, 16);
        $levels = 3 + $seed % 3;
        $bh = intdiv($u * 3, 2);
        if (!$thumbnail && $w < $h) {
            // a portrait picture shows a tall model that fills most of its height (#127)
            $bh = intdiv($h * 3, 4 * $levels);
        }
        $ground = $h - intdiv($h - $levels * $bh, 2);
        if ($thumbnail) {
            $rect(0, 0, $w, 1, [0xCC, 0xCC, 0xCC]);
            $rect(0, $h - 1, $w, 1, [0xCC, 0xCC, 0xCC]);
            $rect(4, 4, 3 * $u, 2 * $u, self::COLOURS[1]); // the step number box
        }
        $rect(2 * $u, $ground, 12 * $u, max(2, intdiv($u, 2)), [0xB0, 0xA8, 0x9C]);
        for ($i = 0; $i < $levels; $i++) {
            $units = 12 - 2 * $i - ($seed >> $i) % 2;
            $x = intdiv(($w - $units * $u), 2);
            $y = $ground - ($i + 1) * $bh;
            $c = self::COLOURS[($seed >> (3 * $i)) % count(self::COLOURS)];
            $rect($x, $y, $units * $u, $bh, $c);
            $shade = array_map(static fn (int $v): int => intdiv($v * 3, 4), $c);
            $rect($x, $y + $bh - max(1, intdiv($bh, 5)), $units * $u, max(1, intdiv($bh, 5)), $shade);
            // joints between the blocks, offset per level like a wall
            for ($j = $x + (($i % 2) + 2) * $u; $j < $x + $units * $u - $u; $j += 4 * $u) {
                $rect($j, $y, 1, $bh, $shade);
            }
        }
        return self::png($w, $h, $rows, $alpha);
    }

    /** Neutral greys of the part pictures: face, top, shade, outline. */
    private const GREY = [[0xA0, 0xA5, 0xA9], [0xC9, 0xCD, 0xD0], [0x7C, 0x80, 0x84], [0x5A, 0x5D, 0x60]];

    /** @var array<string, array{0: string, 1: string}>|null part number => name, category name */
    private ?array $parts = null;

    /**
     * A synthetic picture of a part for the screenshots: a grey silhouette on a transparent
     * background whose shape follows the part's category in parts.csv (brick, plate, round, technic
     * pin, minifigure head, torso, legs, sticker sheet) and, for bricks and plates, its width in studs.
     */
    public function partPicture(string $part): string
    {
        if ($this->parts === null) {
            $this->parts = [];
            $cats = [];
            foreach ($this->csv('part_categories') as $f) {
                $cats[$f[0]] = $f[1] ?? '';
            }
            foreach ($this->csv('parts') as $f) {
                $this->parts[$f[0]] = [$f[1] ?? '', $cats[$f[2] ?? ''] ?? ''];
            }
        }
        [$name, $cat] = $this->parts[$part] ?? ['', ''];
        $shape = match (true) {
            str_contains($cat, 'Minifig Head') => 'head',
            str_contains($cat, 'Minifig Upper') => 'torso',
            str_contains($cat, 'Minifig Lower') => 'legs',
            str_contains($cat, 'Technic') => 'pin',
            str_contains($cat, 'Sticker') => 'sticker',
            str_contains($cat, 'Plate') => 'plate',
            default => 'brick',
        };
        $studs = preg_match('/(\d+) x (\d+)/', $name, $m) ? max(1, min(4, (int) $m[2])) : 2;
        return self::shape($shape, $studs, str_contains($name, 'Round'));
    }

    /** A grey minifigure silhouette for the catalog's minifigures. */
    public static function minifigPicture(): string
    {
        return self::shape('minifig', 0, false);
    }

    /** @return list<list<string>> the rows of a table in the dumps, without the header */
    private function csv(string $table): array
    {
        $fh = @fopen("{$this->dumpDir}/$table.csv", 'rb');
        $out = [];
        if ($fh !== false) {
            fgetcsv($fh, null, ',', '"', '');
            while (($f = fgetcsv($fh, null, ',', '"', '')) !== false) {
                $out[] = array_map('strval', $f);
            }
            fclose($fh);
        }
        return $out;
    }

    /** Draws one grey shape on a transparent 128 x 128 picture. */
    private static function shape(string $shape, int $studs, bool $round): string
    {
        $size = 128;
        $rows = array_fill(0, $size, str_repeat("\0\0\0\0", $size));
        $rect = static function (int $x, int $y, int $w, int $h, array $c) use (&$rows): void {
            $fill = str_repeat(pack('C4', ...[...$c, 0xFF]), $w);
            for ($yy = $y; $yy < $y + $h; $yy++) {
                $rows[$yy] = substr_replace($rows[$yy], $fill, $x * 4, strlen($fill));
            }
        };
        $oval = static function (int $cx, int $cy, int $rx, int $ry, array $c) use ($rect): void {
            for ($dy = -$ry; $dy <= $ry; $dy++) {
                $dx = (int) round($rx * sqrt(1 - ($dy / $ry) ** 2));
                $rect($cx - $dx, $cy + $dy, 2 * $dx + 1, 1, $c);
            }
        };
        // a block with an outline, a lighter top edge and a shaded bottom
        $block = static function (int $x, int $y, int $w, int $h) use ($rect): void {
            $rect($x - 2, $y - 2, $w + 4, $h + 4, self::GREY[3]);
            $rect($x, $y, $w, $h, self::GREY[0]);
            $rect($x, $y, $w, max(2, intdiv($h, 6)), self::GREY[1]);
            $rect($x, $y + $h - max(2, intdiv($h, 6)), $w, max(2, intdiv($h, 6)), self::GREY[2]);
        };
        switch ($shape) {
            case 'brick':
            case 'plate':
                $unit = $round ? 40 : intdiv(104, max(2, $studs));
                $n = $round ? 1 : $studs;
                $w = $unit * $n;
                $h = $shape === 'plate' ? intdiv($unit, 2) + 4 : $unit + 12;
                $x = intdiv($size - $w, 2);
                $y = intdiv($size - $h, 2) + 8;
                for ($i = 0; $i < $n; $i++) {
                    $block($x + $i * $unit + intdiv($unit, 5), $y - 12, $unit - 2 * intdiv($unit, 5), 12);
                }
                $block($x, $y, $w, $h);
                break;
            case 'pin':
                $block(18, 50, 40, 28);
                $block(70, 50, 40, 28);
                $block(56, 44, 16, 40);
                break;
            case 'sticker':
                $rect(20, 14, 88, 100, self::GREY[3]);
                $rect(22, 16, 84, 96, [0xF4, 0xF4, 0xF4]);
                foreach ([[30, 24, 30, 30], [68, 24, 30, 14], [68, 44, 30, 10], [30, 62, 68, 18], [30, 88, 44, 16]] as [$x, $y, $w, $h]) {
                    $rect($x, $y, $w, $h, self::GREY[0]);
                }
                break;
            case 'head':
                $block(52, 20, 24, 14);
                $oval(64, 66, 34, 32, self::GREY[3]);
                $oval(64, 66, 32, 30, self::GREY[0]);
                $rect(50, 58, 6, 8, self::GREY[3]);
                $rect(72, 58, 6, 8, self::GREY[3]);
                $rect(54, 78, 20, 3, self::GREY[3]);
                $block(50, 100, 28, 12);
                break;
            case 'torso':
                for ($i = 0; $i < 70; $i++) {
                    $half = 28 + intdiv($i * 14, 70);
                    $rect(64 - $half - 2, 26 + $i, 2 * $half + 4, 1, self::GREY[3]);
                    $rect(64 - $half, 26 + $i, 2 * $half, 1, $i < 8 ? self::GREY[1] : self::GREY[0]);
                }
                $block(14, 34, 12, 56);
                $block(102, 34, 12, 56);
                $block(54, 16, 20, 10);
                break;
            case 'legs':
                $block(26, 22, 76, 18);
                $block(28, 44, 34, 62);
                $block(66, 44, 34, 62);
                break;
            default: // minifig
                $block(56, 6, 16, 8);
                $oval(64, 28, 16, 15, self::GREY[3]);
                $oval(64, 28, 14, 13, self::GREY[0]);
                for ($i = 0; $i < 38; $i++) {
                    $half = 18 + intdiv($i * 8, 38);
                    $rect(64 - $half, 46 + $i, 2 * $half, 1, self::GREY[0]);
                }
                $block(30, 50, 8, 30);
                $block(90, 50, 8, 30);
                $block(46, 86, 36, 8);
                $block(46, 96, 16, 28);
                $block(66, 96, 16, 28);
        }
        return self::png($size, $size, $rows, true);
    }

    /** @param list<string> $rows raw RGB or RGBA rows */
    private static function png(int $w, int $h, array $rows, bool $alpha): string
    {
        $raw = '';
        foreach ($rows as $row) {
            $raw .= "\0" . $row;
        }
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNC5', $w, $h, 8, $alpha ? 6 : 2, 0, 0, 0)) . $chunk('IDAT', (string) gzcompress($raw)) . $chunk('IEND', '');
    }

    /** @return array{0: int, 1: string, 2: string} the items whose set lists the searched number */
    private function archiveSearch(string $uri): array
    {
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);
        $number = preg_match('/title:\((\d+)\)/', (string) ($query['q'] ?? ''), $m) ? $m[1] : '';
        $docs = [];
        foreach ($this->sets as $set) {
            $item = is_array($set) ? ($set['archive'] ?? null) : null;
            if (!is_array($item)) {
                continue;
            }
            if (!in_array($number, $item['matches'], true)) {
                continue;
            }
            if (isset($item['search_status'])) {
                return [(int) $item['search_status'], 'text/plain', 'simulated failure'];
            }
            $docs[] = ['identifier' => $item['identifier'], 'title' => $item['title']];
        }
        return [200, 'application/json', (string) json_encode(['response' => ['numFound' => count($docs), 'docs' => $docs]])];
    }

    /** @return array{0: int, 1: string, 2: string} */
    private function archiveMetadata(string $identifier): array
    {
        $item = $this->archiveItem($identifier);
        if ($item === null) {
            return [404, 'application/json', '{}'];
        }
        if (isset($item['metadata_status'])) {
            return [(int) $item['metadata_status'], 'text/plain', 'simulated failure'];
        }
        if (!empty($item['not_json'])) {
            return [200, 'text/html', '<html>maintenance</html>'];
        }
        return [200, 'application/json', (string) json_encode(['metadata' => ['identifier' => $identifier, 'title' => $item['title']], 'files' => $item['files']])];
    }

    /** @return array{0: int, 1: string, 2: string} */
    private function archiveDownload(string $identifier, string $file): array
    {
        $item = $this->archiveItem($identifier);
        $listed = $item !== null && in_array($file, array_column($item['files'], 'name'), true);
        if (!$listed || in_array($file, $item['missing'] ?? [], true)) {
            return [404, 'text/plain', 'not found'];
        }
        if (str_ends_with($file, '.pdf')) {
            return [200, 'application/pdf', self::pdf("simulated archive item $identifier")];
        }
        return [200, 'image/jpeg', (string) base64_decode(self::JPEG)];
    }

    /** @return ?array<string, mixed> */
    private function archiveItem(string $identifier): ?array
    {
        foreach ($this->sets as $set) {
            if (is_array($set) && is_array($set['archive'] ?? null) && $set['archive']['identifier'] === $identifier) {
                return $set['archive'];
            }
        }
        return null;
    }

    /** @return array{0: int, 1: string, 2: string} a brickinstructions.com page that lists the scans */
    private function scanPage(string $number, string $base): array
    {
        $scans = $this->sets[$number]['scans'] ?? null;
        if (!is_array($scans)) {
            return [404, 'text/html', '<html><body>not found</body></html>'];
        }
        if (isset($scans['page_status'])) {
            return [(int) $scans['page_status'], 'text/html', 'simulated failure'];
        }
        $bucket = sprintf('%05d', intdiv((int) $number, 1000) * 1000);
        $title = "LEGO Instructions for set $number {$scans['title']}, {$scans['theme']} - Sub Theme";
        $html = "<html><head><title>" . htmlspecialchars($title) . "</title></head><body>\n";
        for ($page = 1; $page <= (int) $scans['pages']; $page++) {
            $html .= sprintf("<a href=\"%s/instructions/%s/%s/%03d.jpg\"><img src=\"/instructions/%s/%s/%03d.jpg\"></a>\n", $base, $bucket, $number, $page, $bucket, $number, $page);
        }
        return [200, 'text/html; charset=utf-8', $html . '</body></html>'];
    }

    /** @return array{0: int, 1: string, 2: string} */
    private function scan(string $number, int $page): array
    {
        $scans = $this->sets[$number]['scans'] ?? null;
        if (!is_array($scans) || $page < 1 || $page > (int) $scans['pages'] || in_array($page, $scans['missing'] ?? [], true)) {
            return [404, 'text/plain', 'not found'];
        }
        if (!empty($scans['not_jpeg'])) {
            return [200, 'image/jpeg', (string) base64_decode(self::PNG)];
        }
        return [200, 'image/jpeg', (string) base64_decode(self::JPEG)];
    }

    /** @return array{0: int, 1: string, 2: string, 3: array<string, string>} */
    private function dump(string $table, string $mode, string $base, string $method): array
    {
        $headers = ['Last-Modified' => self::DUMP_DATE];
        $file = "{$this->dumpDir}/$table.csv";
        if (!is_file($file)) {
            return [404, 'text/plain', 'not found', []];
        }
        if ($mode === 'broken' && $table === 'inventory_parts' && $method === 'GET') {
            return [500, 'text/plain', 'simulated failure', []];
        }
        $csv = str_replace('{base}', $base, (string) file_get_contents($file));
        if ($table === 'sets' && $mode === 'corrupt') {
            return [200, 'application/octet-stream', $csv, $headers];
        }
        if ($table === 'sets' && $mode === 'wrongcols') {
            $csv = (string) preg_replace('/^set_num,/', 'set_number,', $csv);
        }
        return [200, 'application/octet-stream', (string) gzencode($csv), $headers];
    }
}
