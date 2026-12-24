<?php

declare(strict_types=1);

namespace Studstash;

/**
 * lego.com's building instructions page. Since December 2026 the page embeds the set as JSON
 * (`"buildingInstructions":[{"pdf":{"pdfUrl":…}, "sequence":{…}, "isAdditionalInfoBooklet":…}]`,
 * #211) with the PDFs on LEGO's instruction CDN; the asset URLs of the page before that are kept as
 * a fallback. The patterns pin what the page looked like when each broke (tests/php/LegoSourceTest.php).
 * The base URL points at tools/source-sim in tests.
 */
final class LegoSource implements Source
{
    /** LEGO's instruction CDN, where the JSON of the page links the PDFs and their covers (#211). */
    public const ASSET_HOSTS = ['assets.prod.dbix.i.lego.com', 'imageresizer.prod.dbix.i.lego.com'];

    public function __construct(
        private readonly HttpClient $http,
        private readonly string $baseUrl = 'https://www.lego.com',
        private readonly string $locale = 'de-de',
    ) {
    }

    public function name(): string
    {
        return 'lego.com';
    }

    public function lookup(SetId $id): SourceResult
    {
        if ($id->brand !== 'lego') {
            throw new SourceException('lego.com only has LEGO sets');
        }
        $url = "{$this->baseUrl}/{$this->locale}/service/building-instructions/" . rawurlencode($id->baseNumber());
        $response = $this->http->get($url);
        if ($response['status'] !== 200 || $response['body'] === '') {
            $why = $response['error'] !== '' ? $response['error'] : 'HTTP ' . $response['status'];
            throw new SourceException("failed to fetch instruction index $url ($why)");
        }
        $html = $response['body'];
        $json = self::parseJson($html, $this->baseUrl, $id->baseNumber());
        $legacy = self::parseAssets($html, $this->baseUrl);
        $legacyPictures = array_values(array_filter($legacy, fn (string $u): bool => str_contains($u, '/product.img.pri/')));
        $assets = [];
        $names = [];
        foreach ($json['booklets'] as $booklet) {
            $assets[] = $booklet['pdf'];
        }
        $pictures = $json['image'] !== null ? [$json['image']] : [];
        foreach ($json['booklets'] as $booklet) {
            // the cover becomes the booklet's thumbnail (same base name as the PDF); a cover that is
            // the set's picture stays the picture
            $cover = $booklet['cover'];
            if ($cover !== null && !in_array($cover, $assets, true) && !in_array($cover, $pictures, true)) {
                $assets[] = $cover;
                $ext = strtolower(pathinfo((string) parse_url($cover, PHP_URL_PATH), PATHINFO_EXTENSION));
                $names[$cover] = pathinfo((string) parse_url($booklet['pdf'], PHP_URL_PATH), PATHINFO_FILENAME) . '.' . $ext;
            }
        }
        $assets = array_values(array_unique(array_merge($assets, $pictures, $legacy)));
        return new SourceResult(
            $json['name'] ?? self::parseName($html, $id->baseNumber()),
            $url,
            $assets,
            $this->name(),
            array_values(array_unique(array_merge($pictures, $legacyPictures))),
            fileNames: $names,
            extras: array_values(array_map(fn (array $b): string => $b['pdf'], array_filter($json['booklets'], fn (array $b): bool => $b['extra']))),
        );
    }

    /**
     * The set in the page's embedded JSON (#211): its name, its picture and the booklets in their
     * order (sequence.element), additional-info booklets after the others. Only http(s) URLs on
     * LEGO's instruction CDN or on the host of $baseUrl are taken.
     *
     * @return array{name: ?string, image: ?string, booklets: list<array{pdf: string, cover: ?string, element: int, extra: bool}>}
     */
    public static function parseJson(string $html, string $baseUrl, string $number): array
    {
        $none = ['name' => null, 'image' => null, 'booklets' => []];
        preg_match_all('#<script\b[^>]*type="application/json"[^>]*>(.*?)</script>#s', $html, $scripts);
        $sets = [];
        foreach ($scripts[1] as $script) {
            $decoded = json_decode($script, true);
            if (is_array($decoded)) {
                self::collect($decoded, $sets);
            }
        }
        if ($sets === []) {
            return $none;
        }
        $set = $sets[0];
        foreach ($sets as $candidate) {
            if ((string) ($candidate['setNumber'] ?? '') === $number) {
                $set = $candidate;
                break;
            }
        }
        $host = strtolower((string) parse_url($baseUrl, PHP_URL_HOST));
        $booklets = [];
        foreach ((array) $set['buildingInstructions'] as $i => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $pdf = is_array($entry['pdf'] ?? null) ? $entry['pdf'] : $entry;
            $url = self::url($pdf['pdfUrl'] ?? null, $host);
            if ($url === null || !preg_match('/\.pdf$/i', (string) parse_url($url, PHP_URL_PATH))) {
                continue;
            }
            $cover = self::url($pdf['coverImage']['src'] ?? null, $host);
            $sequence = is_array($entry['sequence'] ?? null) ? $entry['sequence'] : [];
            $element = ctype_digit((string) ($sequence['element'] ?? '')) ? (int) $sequence['element'] : 1000 + (int) $i;
            $booklets[] = [
                'pdf' => $url,
                'cover' => $cover !== null && preg_match('/\.(png|jpe?g|webp)$/i', (string) parse_url($cover, PHP_URL_PATH)) ? $cover : null,
                'element' => $element,
                'extra' => ($entry['isAdditionalInfoBooklet'] ?? false) === true,
            ];
        }
        usort($booklets, fn (array $a, array $b): int => [$a['extra'], $a['element']] <=> [$b['extra'], $b['element']]);
        $unique = [];
        foreach ($booklets as $booklet) {
            $unique[$booklet['pdf']] ??= $booklet;
        }
        $name = is_string($set['name'] ?? null) ? Meta::clean($set['name']) : '';
        $image = self::url($set['setImage']['src'] ?? null, $host);
        return [
            'name' => $name !== '' ? $name : null,
            'image' => $image !== null && preg_match('/\.(png|jpe?g|webp)$/i', (string) parse_url($image, PHP_URL_PATH)) ? $image : null,
            'booklets' => array_values($unique),
        ];
    }

    /**
     * Every object in $node with a list "buildingInstructions", depth first.
     *
     * @param array<mixed> $node
     * @param list<array<string, mixed>> $found
     */
    private static function collect(array $node, array &$found): void
    {
        if (is_array($node['buildingInstructions'] ?? null)) {
            $found[] = $node;
        }
        foreach ($node as $child) {
            if (is_array($child)) {
                self::collect($child, $found);
            }
        }
    }

    /** $value when it is an http(s) URL on LEGO's instruction CDN or on $host, else null. */
    private static function url(mixed $value, string $host): ?string
    {
        if (!is_string($value) || !preg_match('#^https?://#i', $value)) {
            return null;
        }
        $h = strtolower((string) parse_url($value, PHP_URL_HOST));
        return in_array($h, self::ASSET_HOSTS, true) || ($h !== '' && $h === $host) ? $value : null;
    }

    /**
     * The asset URLs of the page before December 2026, the fallback since #211.
     *
     * @return list<string> building instructions with thumbnails, then product pictures
     */
    public static function parseAssets(string $html, string $baseUrl): array
    {
        $base = preg_quote(rtrim($baseUrl, '/'), '#');
        // building instructions: a strict, long-stable pattern
        preg_match_all('#' . $base . '/cdn/product-assets/product\.bi\.core\.\w{3}/\d{7}\.\w{3}#', $html, $bi);
        // pictures sit in srcset="url1?q=… 1x, url2?q=… 2x", so stop at ? & space , or quote
        preg_match_all('#' . $base . '/cdn/product-assets/product\.img\.pri/[^"?\s,&]+#', $html, $img);
        $bi = array_values(array_unique($bi[0]));
        $img = array_values(array_unique($img[0]));
        sort($bi);
        sort($img);
        return array_merge($bi, $img);
    }

    /**
     * The set's name sits next to "setNumber":"<number>" in the embedded JSON; anchoring on it
     * skips badge and category names such as "Neu" or "SMART Play". og:title is the fallback.
     */
    public static function parseName(string $html, string $number): ?string
    {
        if (preg_match('/"name":"((?:[^"\\\\]|\\\\.)+)","setNumber":"' . preg_quote($number, '/') . '"/', $html, $m)) {
            $decoded = json_decode('"' . $m[1] . '"');
            $name = Meta::clean(is_string($decoded) ? $decoded : $m[1]);
            if ($name !== '') {
                return $name;
            }
        }
        if (preg_match('/<meta property="og:title" content="([^"]+)"/', $html, $m)) {
            $name = Meta::clean(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            return $name !== '' ? $name : null;
        }
        return null;
    }
}
