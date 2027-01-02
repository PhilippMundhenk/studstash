<?php

declare(strict_types=1);

namespace Studstash;

/**
 * lego.brickinstructions.com: a user-contributed archive of page scans (one JPEG per page, no PDF)
 * of old LEGO booklets. Off by default because the site has no terms that allow or forbid
 * automated use and the scans are LEGO's copyright (docs/SOURCES.md). The page lists the scans; the
 * downloads are slow on purpose (the HTTP client's delay) and the scans become one PDF.
 */
final class BrickInstructionsSource implements Source
{
    public function __construct(
        private readonly HttpClient $http,
        private readonly string $baseUrl = 'https://lego.brickinstructions.com',
        private readonly int $delayMs = 1000,
    ) {
    }

    public function name(): string
    {
        return 'brickinstructions.com';
    }

    public function lookup(SetId $id): SourceResult
    {
        if ($id->brand !== 'lego') {
            throw new SourceException('brickinstructions.com only has LEGO sets');
        }
        $number = $id->baseNumber();
        $url = "{$this->baseUrl}/lego_instructions/set/" . rawurlencode($number);
        $response = $this->http->get($url);
        if ($response['status'] !== 200 || $response['body'] === '') {
            $why = $response['error'] !== '' ? $response['error'] : 'HTTP ' . $response['status'];
            // a 404 is the site's answer that it has no page for the set (#225)
            throw new SourceException("failed to fetch $url ($why)", $response['status'] === 404 ? SourceException::UNKNOWN : 0);
        }
        $scans = self::parseScans($response['body'], $this->baseUrl, $number);
        if ($scans === []) {
            throw new SourceException("no page scans on $url", SourceException::UNKNOWN);
        }
        return new SourceResult(self::parseName($response['body'], $number), $url, [], $this->name(), [], $scans, $this->delayMs);
    }

    /**
     * The scans of the set, in page order. Only the page's own scan folder is read and every URL
     * is rebuilt on the configured host, so a page cannot point the download elsewhere.
     *
     * @return list<string>
     */
    public static function parseScans(string $html, string $baseUrl, string $number): array
    {
        // the set's folder is its number, zero-padded for the shortest ones (0375 for 375)
        $pattern = '#/instructions/(\d{5})/(0*' . preg_quote($number, '#') . ')/(\d{3})\.jpe?g#i';
        preg_match_all($pattern, $html, $m, PREG_SET_ORDER);
        $pages = [];
        foreach ($m as [, $bucket, $folder, $page]) {
            $pages[$page] = rtrim($baseUrl, '/') . "/instructions/$bucket/$folder/$page.jpg";
        }
        ksort($pages);
        return array_values($pages);
    }

    /** "LEGO Instructions for set 6080 King's Castle, Castle - Lion Knights" gives "King's Castle". */
    public static function parseName(string $html, string $number): ?string
    {
        if (!preg_match('#<title>(.*?)</title>#is', $html, $m)) {
            return null;
        }
        $title = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $title = preg_replace('/^.*?\bset\s+' . preg_quote($number, '/') . '\b/i', '', $title) ?? $title;
        // the page appends ", <theme>" and sometimes " - <subtheme>"
        $title = preg_replace('/,[^,]*$/', '', $title) ?? $title;
        $title = str_ireplace(['{null}', '{none}'], '', $title);
        $name = Meta::clean($title);
        return $name !== '' ? $name : null;
    }
}
