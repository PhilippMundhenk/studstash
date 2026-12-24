<?php

declare(strict_types=1);

namespace Studstash;

/**
 * COBI sets (#62, #207). Two parts:
 *  - Names and box pictures from COBI's shop on cobi.com (CobiShop, the shop's product sitemap,
 *    cached a day, polite about 429). On by default with sources.cobi.
 *  - Manuals, off by default (sources.cobi_manuals): COBI moved to cobi.com in December 2026 and
 *    offers no manuals online since (#207). The code for the old place stays for when they are back:
 *    cobibricks.com/manuals-catalog listed the themes (two pages), each theme page its manuals as
 *    links to cobi.eu/instructions/<theme>/<number>-cobi/, each manual a FlippingBook whose PDF is
 *    files/assets/common/downloads/publication.pdf, its cover files/assets/cover300.jpg. COBI's
 *    copyright notice forbade copying for commercial or non-private purposes; a private copy of the
 *    manual of a set one owns is what this did (docs/SOURCES.md). The list of manuals is kept in
 *    <data>/cache/cobi-manuals.tsv (number, name, manual URL) and fetched again after LIST_DAYS days.
 */
final class CobiSource implements Source
{
    public const LIST_DAYS = 30;
    /** More catalog pages than this is not a catalog any more. */
    private const MAX_PAGES = 10;
    private const MAX_THEMES = 200;

    public function __construct(
        private readonly HttpClient $http,
        private readonly string $dataDir,
        private readonly string $catalogUrl = 'https://cobibricks.com',
        private readonly string $manualsUrl = 'https://cobi.eu',
        private readonly ?Log $log = null,
        /** the shop's names and pictures (#207); null: none */
        private readonly ?CobiShop $shop = null,
        /** sources.cobi_manuals: COBI offers no manuals online since December 2026 (#207) */
        private readonly bool $manualsOn = false,
    ) {
    }

    public function name(): string
    {
        return 'cobi.eu';
    }

    public function lookup(SetId $id): SourceResult
    {
        if ($id->brand !== 'cobi') {
            throw new SourceException('cobi.eu only has COBI sets');
        }
        $manuals = [];
        $why = 'COBI manuals are switched off';
        if ($this->manualsOn) {
            try {
                $manuals = array_values(array_filter($this->manuals(), fn (array $m): bool => strcasecmp($m['number'], $id->number) === 0));
                $why = "COBI's manuals catalog has no set {$id->number}";
            } catch (SourceException $e) {
                $why = $e->getMessage();
            }
        }
        $sold = $this->shop?->find($id->number);
        if ($manuals === [] && $sold === null) {
            throw new SourceException($this->shop === null ? $why : "$why, and cobi.com's shop has no set {$id->number}");
        }
        $assets = [];
        $covers = [];
        foreach ($manuals as $m) {
            $assets[] = $m['url'] . 'files/assets/common/downloads/publication.pdf';
            $covers[] = $m['url'] . 'files/assets/cover300.jpg';
        }
        // the shop's box picture is better than a manual's cover
        $picture = ($sold['image'] ?? '') !== '' ? $sold['image'] : ($covers[0] ?? null);
        $name = $manuals !== [] ? trim((string) preg_replace('/\s*\(v\.\s*\d+\)\s*$/i', '', $manuals[0]['name'])) : (string) ($sold['name'] ?? '');
        return new SourceResult(
            $name !== '' ? $name : null,
            $manuals[0]['url'] ?? (string) ($sold['url'] ?? ''),
            $picture === null ? $assets : [...$assets, $picture],
            $this->name(),
            $picture === null ? [] : [$picture],
        );
    }

    /** True while COBI manuals are switched on (sources.cobi_manuals, #207). */
    public function manualsOn(): bool
    {
        return $this->manualsOn;
    }

    /**
     * The manuals: from the cached list when it is recent, else fetched again (an old list is kept
     * when the catalog cannot be reached).
     *
     * @return list<array{number: string, name: string, url: string}>
     */
    public function manuals(?int $now = null): array
    {
        $file = $this->dataDir . '/cache/cobi-manuals.tsv';
        clearstatcache(true, $file);
        $age = ($now ?? time()) - (int) @filemtime($file);
        if (!is_file($file) || $age > self::LIST_DAYS * 86400) {
            $fetched = $this->fetchList();
            if ($fetched !== []) {
                $tsv = '';
                foreach ($fetched as $m) {
                    $tsv .= "{$m['number']}\t{$m['name']}\t{$m['url']}\n";
                }
                if ((is_dir(dirname($file)) || @mkdir(dirname($file), 0777, true)) && AtomicFile::write($file, $tsv)) {
                    $this->log?->line('cobi', 'manuals catalog: ' . count($fetched) . ' manuals');
                }
                return $fetched;
            }
        }
        $out = [];
        foreach (@file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $f = explode("\t", $line);
            if (count($f) === 3) {
                $out[] = ['number' => $f[0], 'name' => $f[1], 'url' => $f[2]];
            }
        }
        if ($out === []) {
            throw new SourceException("cannot read COBI's manuals catalog at {$this->catalogUrl}/manuals-catalog");
        }
        return $out;
    }

    /** @return list<array{number: string, name: string, url: string}> empty when the catalog cannot be read */
    private function fetchList(): array
    {
        $themes = [];
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $url = $this->catalogUrl . '/manuals-catalog' . ($page > 1 ? "/page,$page" : '');
            $r = $this->http->get($url);
            if ($r['status'] !== 200) {
                $this->log?->line('cobi', "manuals catalog: $url answered " . ($r['error'] !== '' ? $r['error'] : 'HTTP ' . $r['status']));
                return [];
            }
            $before = count($themes);
            $themes += array_fill_keys(self::parseThemes($r['body']), true);
            if (count($themes) === $before || count($themes) >= self::MAX_THEMES) {
                break;
            }
        }
        $manuals = [];
        foreach (array_keys($themes) as $theme) {
            $r = $this->http->get($this->catalogUrl . '/manuals-catalog/' . $theme);
            if ($r['status'] === 200) {
                array_push($manuals, ...self::parseManuals($r['body'], $this->manualsUrl));
            }
        }
        return $manuals;
    }

    /** Theme paths such as "ww2,2" of a catalog page. @return list<string> */
    public static function parseThemes(string $html): array
    {
        preg_match_all('#/manuals-catalog/([a-z0-9-]{1,80},[0-9]{1,6})"#', $html, $m);
        // page,2 is the next page of the catalog, not a theme
        return array_values(array_unique(array_filter($m[1], fn (string $t): bool => !str_starts_with($t, 'page,'))));
    }

    /**
     * The manuals of a theme page: links to <manuals host>/instructions/<theme>/<manual>/ whose text
     * starts with the number. Every URL is rebuilt on the configured manuals host, so a page cannot
     * point the download elsewhere.
     *
     * @return list<array{number: string, name: string, url: string}>
     */
    public static function parseManuals(string $html, string $manualsUrl = 'https://cobi.eu'): array
    {
        $out = [];
        // absolute on cobi.eu or the configured host, or relative to the catalog
        $hosts = '(?:https://cobi\.eu|' . preg_quote(rtrim($manualsUrl, '/'), '#') . ')?';
        preg_match_all('#<a\b[^>]*href="' . $hosts . '(/instructions/[a-z0-9-]{1,80}/[a-z0-9-]{1,80}/)"[^>]*>(.*?)</a>#is', $html, $m, PREG_SET_ORDER);
        foreach ($m as [, $path, $text]) {
            $url = rtrim($manualsUrl, '/') . $path;
            $text = Meta::clean(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            // "2149 BMW R75 (v.1)", "26609 - Boeing 747", "26600/s3 - Boeing 787" (another edition: 26600-s3)
            if (preg_match('#^([0-9]{3,6})(?:[/-]([A-Za-z0-9]{1,8}))?[\s\x{A0}]+(.*)$#u', $text, $t)) {
                $name = (string) preg_replace('/^[\s\x{A0}\x{2013}-]+/u', '', $t[3]);
                $out[] = ['number' => $t[1] . (($t[2] ?? '') !== '' ? '-' . strtolower($t[2]) : ''), 'name' => str_replace("\t", ' ', $name), 'url' => $url];
            }
        }
        return $out;
    }
}
