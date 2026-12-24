<?php

declare(strict_types=1);

namespace Studstash;

/**
 * COBI's shop on cobi.com (#207): the names and box pictures of the sets it sells, read from the
 * shop's product sitemap (sitemap.xml lists sitemap_products_<n>.xml; each <url> has the product
 * page and an <image:image> with the picture and a title such as "COBI U-Boot VIIB U-47 Submarine :
 * Set #4858"). robots.txt allows the sitemaps; product pages and the shop's JSON are not used.
 *
 * Polite on purpose (the shop answers 429 quickly): the list is kept in <data>/cache/cobi-shop.tsv
 * (number, name, picture, page) and fetched again after LIST_HOURS; requests go one at a time; a 429
 * or another failure keeps the old list and waits for Retry-After (at least WAIT_MIN, without one
 * WAIT_DEFAULT seconds), remembered in <data>/cache/cobi-shop.wait.
 */
final class CobiShop
{
    public const LIST_HOURS = 24;
    public const WAIT_DEFAULT = 3600;
    public const WAIT_MIN = 60;
    public const WAIT_MAX = 86400;
    /** More product sitemaps than this is not a COBI shop any more. */
    private const MAX_SITEMAPS = 10;

    public function __construct(
        private readonly HttpClient $http,
        private readonly string $dataDir,
        private readonly string $shopUrl = 'https://cobi.com',
        private readonly ?Log $log = null,
    ) {
    }

    /** @return ?array{number: string, name: string, image: string, url: string} the set, null when the shop does not sell it */
    public function find(string $number, ?int $now = null): ?array
    {
        foreach ($this->sets($now) as $set) {
            if (strcasecmp($set['number'], $number) === 0) {
                return $set;
            }
        }
        return null;
    }

    /**
     * The sets of the shop: the cached list while it is recent or while the shop asked to wait, else
     * fetched again; an old list is kept when the shop cannot be read.
     *
     * @return list<array{number: string, name: string, image: string, url: string}>
     */
    public function sets(?int $now = null): array
    {
        $now ??= time();
        $file = $this->file();
        clearstatcache(true, $file);
        $fresh = is_file($file) && $now - (int) filemtime($file) < self::LIST_HOURS * 3600;
        $waiting = (int) @file_get_contents($this->waitFile()) > $now;
        if (!$fresh && !$waiting) {
            $fetched = $this->fetch($now);
            if ($fetched !== null) {
                $tsv = '';
                foreach ($fetched as $s) {
                    $tsv .= "{$s['number']}\t{$s['name']}\t{$s['image']}\t{$s['url']}\n";
                }
                if ((is_dir(dirname($file)) || @mkdir(dirname($file), 0777, true)) && AtomicFile::write($file, $tsv)) {
                    $this->log?->line('cobi', 'shop: ' . count($fetched) . ' sets');
                }
                return $fetched;
            }
        }
        $out = [];
        foreach (@file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $f = explode("\t", $line);
            if (count($f) === 4) {
                $out[] = ['number' => $f[0], 'name' => $f[1], 'image' => $f[2], 'url' => $f[3]];
            }
        }
        return $out;
    }

    /** @return ?list<array{number: string, name: string, image: string, url: string}> null when the shop could not be read */
    private function fetch(int $now): ?array
    {
        $index = $this->get(rtrim($this->shopUrl, '/') . '/sitemap.xml', $now);
        if ($index === null) {
            return null;
        }
        $sets = [];
        foreach (array_slice(self::productSitemaps($index, $this->shopUrl), 0, self::MAX_SITEMAPS) as $url) {
            $body = $this->get($url, $now);
            if ($body === null) {
                return null;
            }
            array_push($sets, ...self::parseProducts($body, $this->shopUrl));
        }
        return $sets === [] ? null : $sets;
    }

    /** The body, or null after logging and remembering how long to wait. */
    private function get(string $url, int $now): ?string
    {
        $r = $this->http->getOnce($url, $now);
        if ($r['status'] === 200) {
            return $r['body'];
        }
        $wait = min(self::WAIT_MAX, max(self::WAIT_MIN, $r['retry_after'] > 0 ? $r['retry_after'] : self::WAIT_DEFAULT));
        $why = $r['error'] !== '' ? $r['error'] : 'HTTP ' . $r['status'];
        $this->log?->line('cobi', "shop: $url answered $why, asking again in " . intdiv($wait + 59, 60) . ' minutes');
        if (is_dir(dirname($this->waitFile())) || @mkdir(dirname($this->waitFile()), 0777, true)) {
            AtomicFile::write($this->waitFile(), (string) ($now + $wait));
        }
        return null;
    }

    /**
     * The product sitemaps of the shop's own language: right below the shop's address (not /fr-fr/…,
     * not another host).
     *
     * @return list<string>
     */
    public static function productSitemaps(string $xml, string $shopUrl): array
    {
        return self::sitemaps($xml, $shopUrl, 'products');
    }

    /** @return list<string> the sitemaps of a kind ("products", "pages") in a sitemap index */
    public static function sitemaps(string $xml, string $shopUrl, string $kind): array
    {
        $shop = preg_quote(rtrim($shopUrl, '/'), '#');
        preg_match_all('#<loc>\s*(' . $shop . '/sitemap_' . $kind . '_[0-9]{1,3}\.xml(?:\?[^<\s]*)?)\s*</loc>#', $xml, $m);
        return array_values(array_unique(array_map(fn (string $url): string => html_entity_decode($url, ENT_QUOTES | ENT_XML1, 'UTF-8'), $m[1])));
    }

    /**
     * The sets of a product sitemap: the number from the picture's title ("Set #4858") or the end
     * of the page's handle ("…-set-4858"), the name without "COBI" and the number, and the picture
     * if it is on Shopify's CDN or the shop itself.
     *
     * @return list<array{number: string, name: string, image: string, url: string}>
     */
    public static function parseProducts(string $xml, string $shopUrl): array
    {
        $shopHost = strtolower((string) parse_url($shopUrl, PHP_URL_HOST));
        preg_match_all('#<url>(.*?)</url>#s', $xml, $urls);
        $out = [];
        foreach ($urls[1] as $entry) {
            if (!preg_match('#<loc>\s*(https?://[^<\s]+/products/([a-z0-9-]{1,200}))\s*</loc>#', $entry, $loc)) {
                continue;
            }
            $image = preg_match('#<image:loc>\s*([^<\s]+)\s*</image:loc>#', $entry, $im) ? html_entity_decode($im[1], ENT_QUOTES | ENT_XML1, 'UTF-8') : '';
            $title = preg_match('#<image:title>(.*?)</image:title>#s', $entry, $ti) ? Meta::clean(html_entity_decode($ti[1], ENT_QUOTES | ENT_XML1 | ENT_HTML5, 'UTF-8')) : '';
            $number = preg_match('/#\s*([0-9]{3,6}(?:-[a-z0-9]{1,8})?)\b/i', $title, $n) ? $n[1]
                : (preg_match('/-([0-9]{3,6})$/', $loc[2], $n) ? $n[1] : '');
            if ($number === '') {
                continue;
            }
            $host = strtolower((string) parse_url($image, PHP_URL_HOST));
            $okImage = preg_match('#^https?://#i', $image) === 1 && ($host === 'cdn.shopify.com' || $host === $shopHost);
            $name = trim((string) preg_replace(['/^COBI\s+/i', '/\s*[:\x{2013}-]?\s*Set\s*#.*$/iu'], '', $title));
            $out[] = [
                'number' => strtolower($number),
                'name' => str_replace("\t", ' ', $name),
                'image' => $okImage ? str_replace("\t", '', $image) : '',
                'url' => rtrim($shopUrl, '/') . '/products/' . $loc[2],
            ];
        }
        return $out;
    }

    private function file(): string
    {
        return $this->dataDir . '/cache/cobi-shop.tsv';
    }

    private function waitFile(): string
    {
        return $this->dataDir . '/cache/cobi-shop.wait';
    }
}
