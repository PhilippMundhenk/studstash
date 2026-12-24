<?php

declare(strict_types=1);

namespace Studstash\Tests;

use Studstash\CobiManualsProbe;
use Studstash\Config;
use Studstash\HttpClient;
use Studstash\Log;

/** The monthly look whether COBI's manuals are back; it never switches anything on (#207). */
final class CobiManualsProbeTest extends TestCase
{
    private const NOW = 1798000000;

    private function probe(string $shop, string $catalog): CobiManualsProbe
    {
        return new CobiManualsProbe(new HttpClient(5, 0), $this->dir, SimServer::url() . $shop, SimServer::url() . $catalog, new Log("{$this->dir}/test.log"));
    }

    private function logText(): string
    {
        return (string) @file_get_contents("{$this->dir}/test.log");
    }

    public function testStillGoneAndThenOnlyOnceAMonth(): void
    {
        $probe = $this->probe('', '/pagesback');
        $this->assertSame(['checked' => null, 'next' => null, 'found' => false, 'where' => '', 'error' => ''], $probe->state());
        $r = $probe->run(false, self::NOW);
        $this->assertSame([true, false, ''], [$r['ran'], $r['found'], $r['error']]);
        $this->assertSame(gmdate('Y-m-d\TH:i:s\Z', self::NOW + 30 * 86400), $r['next']);
        $this->assertStringContainsString('[cobi] manuals probe: still no COBI manuals online', $this->logText());
        $this->assertFalse($probe->run(false, self::NOW + 29 * 86400)['ran'], 'a month has not passed');
        $this->assertTrue($probe->run(true, self::NOW + 86400)['ran'], 'forced');
        $this->assertTrue($probe->run(false, self::NOW + 31 * 86400)['ran']);
    }

    public function testFoundOnTheServicePage(): void
    {
        $r = $this->probe('/back', '/pagesback')->run(false, self::NOW);
        $this->assertSame([true, SimServer::url() . '/back/service'], [$r['found'], $r['where']]);
        $this->assertStringContainsString('COBI manuals may be back: ' . SimServer::url() . '/back/service (switch on sources.cobi_manuals to use them)', $this->logText());
        $this->assertStringContainsString('for the first time since the probe started', $this->logText());
        $this->assertStringContainsString("found: yes\n", (string) file_get_contents("{$this->dir}/cobi-manuals-probe.txt"));
        $this->probe('/back', '/pagesback')->run(true, self::NOW + 60);
        $this->assertSame(1, substr_count($this->logText(), 'for the first time'));
    }

    public function testFoundInTheOldCatalogOrThePageSitemap(): void
    {
        $this->assertSame(SimServer::url() . '/manuals-catalog', $this->probe('/pagesback', '')->run(false, self::NOW)['where'], 'the old catalog answers with themes again');
        $this->assertSame(SimServer::url() . '/pagesback/pages/building-instructions', $this->probe('/pagesback', '/pagesback')->run(true, self::NOW)['where']);
    }

    public function testARateLimitEndsTheLookUntilTomorrow(): void
    {
        $r = $this->probe('/limited', '/pagesback')->run(false, self::NOW);
        $this->assertSame([false, SimServer::url() . '/limited/service answered HTTP 429'], [$r['found'], $r['error']]);
        $this->assertSame(gmdate('Y-m-d\TH:i:s\Z', self::NOW + 86400), $r['next']);
        $this->assertStringContainsString('manuals probe: ' . SimServer::url() . '/limited/service answered HTTP 429, trying again tomorrow', $this->logText());
        // the catalog failing, or the page sitemap failing, ends it too
        $this->assertStringContainsString('/broken/manuals-catalog answered HTTP 500', $this->probe('', '/broken')->run(true, self::NOW)['error']);
        $this->assertSame(SimServer::url() . '/halfpages/sitemap_pages_1.xml?from=1&to=9 answered HTTP 429', $this->probe('/halfpages', '/pagesback')->run(true, self::NOW)['error'], 'the page sitemap answers 429');
    }

    public function testFromConfig(): void
    {
        // addresses in config.json have no path: the simulator's root, where the old catalog answers again
        $config = Config::load(['STUDSTASH_DATA_DIR' => $this->dir, 'STUDSTASH_SOURCES_COBI_SHOP_URL' => SimServer::url(), 'STUDSTASH_SOURCES_COBI_BASE_URL' => SimServer::url(), 'STUDSTASH_HTTP_DELAY_MS' => '0']);
        $this->assertSame(SimServer::url() . '/manuals-catalog', CobiManualsProbe::fromConfig($config, new Log("{$this->dir}/test.log"))->run()['where']);
    }
}
