<?php

declare(strict_types=1);

namespace Studstash\Tests;

use Studstash\Api;
use Studstash\Config;
use Studstash\Downloader;
use Studstash\I18n;
use Studstash\Mode;
use Studstash\Library;
use Studstash\Lock;
use Studstash\Log;

final class CatalogApiTest extends TestCase
{
    /** changes need advanced mode (#14) */
    private const ADVANCED = [Mode::COOKIE => 'advanced'];
    use CatalogFixture;

    private const OK = ['HTTP_X_STUDSTASH' => '1', 'HTTP_HOST' => 'studstash.local'];

    private function api(array $env = []): Api
    {
        return Api::fromConfig(Config::load($env + [
            'STUDSTASH_DATA_DIR' => $this->dir,
            'STUDSTASH_LOG_FILE' => "{$this->dir}/studstash.log",
            'STUDSTASH_LEGO_BASE_URL' => SimServer::url(), 'STUDSTASH_CATALOG_PICTURES_BASE_URL' => SimServer::url() . '/fallback-sets',
            'STUDSTASH_CATALOG_BASE_URL' => SimServer::url() . '/media/downloads',
            'STUDSTASH_HTTP_TIMEOUT' => '5',
        ]), new I18n('en'));
    }

    public function testStatusAndRefresh(): void
    {
        $this->file('sets/lego/6080/set.txt', "name: Set 6080\n");
        $api = $this->api();
        $status = $api->handle('GET', 'catalog', [], [])->data();
        $this->assertSame([true, false, null], [$status['ok'], $status['available'], $status['downloaded']]);
        $this->assertSame(405, $api->handle('GET', 'catalog_refresh', [], self::OK)->status);
        $this->assertSame(403, $api->handle('POST', 'catalog_refresh', [], ['HTTP_HOST' => 'x'])->status);

        $r = $api->handle('POST', 'catalog_refresh', [], self::OK, [], self::ADVANCED);
        $this->assertSame(200, $r->status);
        $data = $r->data();
        $this->assertSame(['updated', 1, true, 11], [$data['result'], $data['backfill']['filled'], $data['status']['available'], $data['status']['rows']['sets']]);
        $this->assertStringContainsString('name: Old Castle', (string) file_get_contents("{$this->dir}/sets/lego/6080/set.txt"));
        $this->assertSame('current', $api->handle('POST', 'catalog_refresh', [], self::OK, [], self::ADVANCED)->data()['result']);
        $this->assertSame('updated', $api->handle('POST', 'catalog_refresh', ['force' => '1'], self::OK, [], self::ADVANCED)->data()['result']);
    }

    public function testRefreshFailureAndBusy(): void
    {
        $failed = $this->api(['STUDSTASH_CATALOG_BASE_URL' => SimServer::url() . '/corrupt/media/downloads'])->handle('POST', 'catalog_refresh', [], self::OK, [], self::ADVANCED);
        $this->assertSame(502, $failed->status);
        $this->assertSame(['failed', null], [$failed->data()['result'], $failed->data()['backfill']]);
        $this->assertSame('sets.csv.gz: not a gzip file', $failed->data()['status']['last_error']);
        $lock = Lock::acquire($this->dir, 'catalog');
        $busy = $this->api()->handle('POST', 'catalog_refresh', [], self::OK, [], self::ADVANCED);
        $lock?->release();
        $this->assertSame([409, 'busy'], [$busy->status, $busy->data()['result']]);
    }

    public function testRefreshWithoutBackfill(): void
    {
        $this->file('sets/lego/6080/set.txt', "name: Set 6080\n");
        $r = $this->api(['STUDSTASH_CATALOG_BACKFILL' => '0'])->handle('POST', 'catalog_refresh', [], self::OK, [], self::ADVANCED)->data();
        $this->assertSame(['updated', null], [$r['result'], $r['backfill']]);
        $this->assertStringContainsString('name: Set 6080', (string) file_get_contents("{$this->dir}/sets/lego/6080/set.txt"));
    }

    public function testDownloadFillsTheNewSetFromTheCatalog(): void
    {
        $this->installCatalog();
        $r = $this->api()->handle('POST', 'download', ['set_id' => '10002'], self::OK);
        $this->assertSame(['lego/10002' => true], $r->data()['results']);
        $meta = (string) file_get_contents("{$this->dir}/sets/lego/10002/set.txt");
        $this->assertStringContainsString("name: Tiny Car\n", $meta);
        $this->assertStringContainsString("year: 2020\n", $meta);
        $this->assertStringContainsString("catalog: 10002-1\n", $meta);
    }

    public function testWithoutACatalogUpdater(): void
    {
        $library = new Library($this->dir);
        $log = new Log("{$this->dir}/studstash.log");
        $api = new Api($library, $log, new I18n('en'), fn (): Downloader => throw new \LogicException('not used'));
        $this->assertSame(404, $api->handle('GET', 'catalog', [], [])->status);
        $this->assertSame(404, $api->handle('POST', 'catalog_refresh', [], self::OK, [], self::ADVANCED)->status);
    }

    public function testSearchSets(): void
    {
        $api = $this->api();
        $this->assertSame(['ok' => true, 'available' => false, 'sets' => []], $api->handle('GET', 'search_sets', ['q' => 'castle'], [])->data());
        $this->installCatalog();
        $r = $api->handle('GET', 'search_sets', ['q' => 'old castle'], [])->data();
        $this->assertSame([['set_num' => '6080-1', 'name' => 'Old Castle', 'year' => 1984, 'pieces' => 679, 'image' => 'part-image.php?set=6080-1']], $r['sets']);
        $this->assertSame([], $api->handle('GET', 'search_sets', ['q' => 'c'], [])->data()['sets'], 'at least two letters');
        $this->assertNull($api->handle('GET', 'search_sets', ['q' => 'og title'], [])->data()['sets'][0]['image']);
    }
}
