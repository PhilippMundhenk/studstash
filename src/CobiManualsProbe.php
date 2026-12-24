<?php

declare(strict_types=1);

namespace Studstash;

/**
 * Watches for COBI's manuals to come back online (#207): about once a month (EVERY_DAYS) one light
 * look, one request at a time, at the old entry points and the shop's list of pages:
 *  - cobi.com/service (where a manuals page would most likely appear): links to PDFs or manuals,
 *  - the former manuals catalog (cobibricks.com/manuals-catalog, which redirects to the shop's home
 *    since December 2026),
 *  - the shop's page sitemap, for a page about manuals or building instructions.
 * A hit is logged, shown on the status page and kept in <data>/cobi-manuals-probe.txt (key: value);
 * nothing switches on by itself (sources.cobi_manuals stays as the person set it). A 429 or another
 * failure ends the look; it is tried again after a day.
 */
final class CobiManualsProbe
{
    public const EVERY_DAYS = 30;
    /** After a failed look (rate limit, unreachable), the next one in this many days. */
    public const RETRY_DAYS = 1;
    private const WORDS = '(?:manual|instruction|instrukcj|anleitung|notice)';

    public function __construct(
        private readonly HttpClient $http,
        private readonly string $dataDir,
        private readonly string $shopUrl = 'https://cobi.com',
        private readonly string $catalogUrl = 'https://cobibricks.com',
        private readonly ?Log $log = null,
    ) {
    }

    public static function fromConfig(Config $config, Log $log): self
    {
        return new self(
            new HttpClient($config->httpTimeout(), 0, delayMs: max(1000, $config->httpDelayMs())),
            $config->dataDir,
            $config->baseUrl('sources', 'cobi_shop_url'),
            $config->baseUrl('sources', 'cobi_base_url'),
            $log,
        );
    }

    /**
     * Looks when the last look is old enough (or when $force), else returns the last result.
     *
     * @return array{checked: ?string, next: ?string, found: bool, where: string, error: string, ran: bool}
     */
    public function run(bool $force = false, ?int $now = null): array
    {
        $now ??= time();
        $state = $this->state();
        if (!$force && $state['next'] !== null && strtotime($state['next']) > $now) {
            return $state + ['ran' => false];
        }
        $where = '';
        $error = '';
        $shop = rtrim($this->shopUrl, '/');
        $looks = [
            // a page with links to PDFs or to manuals, not just the word (the shop's pages say "instructions" in product texts)
            "$shop/service" => fn (string $body): bool => preg_match('#href="[^"]*(?:\.pdf|/instructions/|/manuals?\b)#i', $body) === 1,
            rtrim($this->catalogUrl, '/') . '/manuals-catalog' => fn (string $body): bool => CobiSource::parseThemes($body) !== [],
            "$shop/sitemap.xml" => function (string $body) use ($now, &$where, &$error): bool {
                return $this->pagesSitemapHasManuals($body, $now, $where, $error);
            },
        ];
        foreach ($looks as $url => $hit) {
            $r = $this->http->getOnce($url, $now);
            if ($r['status'] === 429 || $r['status'] === 0 || $r['status'] >= 500) {
                $error = "$url answered " . ($r['error'] !== '' ? $r['error'] : 'HTTP ' . $r['status']);
                break;
            }
            if ($r['status'] === 200 && $hit($r['body'])) {
                $where = $where !== '' ? $where : $url;
                break;
            }
            if ($error !== '') {
                break;
            }
        }
        $wasFound = $state['found'];
        $found = $where !== '';
        $next = $now + ($error !== '' && !$found ? self::RETRY_DAYS : self::EVERY_DAYS) * 86400;
        $meta = Meta::parse('');
        $meta->set('checked', gmdate('Y-m-d\TH:i:s\Z', $now));
        $meta->set('next', gmdate('Y-m-d\TH:i:s\Z', $next));
        $meta->set('found', $found ? 'yes' : 'no');
        $meta->set('where', $where !== '' ? $where : null);
        $meta->set('error', $error !== '' ? $error : null);
        AtomicFile::write($this->file(), $meta->toString());
        $this->log?->line('cobi', match (true) {
            $found => "COBI manuals may be back: $where (switch on sources.cobi_manuals to use them)",
            $error !== '' => "manuals probe: $error, trying again tomorrow",
            default => 'manuals probe: still no COBI manuals online',
        });
        if ($found && !$wasFound) {
            $this->log?->line('cobi', 'COBI manuals may be back for the first time since the probe started');
        }
        return $this->state() + ['ran' => true];
    }

    /** @return array{checked: ?string, next: ?string, found: bool, where: string, error: string} the last look */
    public function state(): array
    {
        $meta = Meta::parse((string) @file_get_contents($this->file()));
        return [
            'checked' => $meta->get('checked'),
            'next' => $meta->get('next'),
            'found' => $meta->get('found') === 'yes',
            'where' => (string) ($meta->get('where') ?? ''),
            'error' => (string) ($meta->get('error') ?? ''),
        ];
    }

    /** The shop's page sitemap (from its index) lists a page about manuals; sets $where to it. */
    private function pagesSitemapHasManuals(string $index, int $now, string &$where, string &$error): bool
    {
        $url = CobiShop::sitemaps($index, $this->shopUrl, 'pages')[0] ?? null;
        if ($url === null) {
            return false;
        }
        $r = $this->http->getOnce($url, $now);
        if ($r['status'] !== 200) {
            $error = "$url answered " . ($r['error'] !== '' ? $r['error'] : 'HTTP ' . $r['status']);
            return false;
        }
        if (preg_match('#<loc>\s*([^<\s]*/pages/[^<\s]*' . self::WORDS . '[^<\s]*)\s*</loc>#i', $r['body'], $page)) {
            $where = $page[1];
            return true;
        }
        return false;
    }

    private function file(): string
    {
        return $this->dataDir . '/cobi-manuals-probe.txt';
    }
}
