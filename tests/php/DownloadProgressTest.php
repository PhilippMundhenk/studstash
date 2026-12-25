<?php

declare(strict_types=1);

namespace Studstash\Tests;

use Studstash\Config;
use Studstash\Downloader;
use Studstash\HttpClient;
use Studstash\Library;
use Studstash\Log;
use Studstash\SetId;
use Studstash\SourceChain;

/** What a download reports while it runs (#57): the lookup, the files done of all, saving. */
final class DownloadProgressTest extends TestCase
{
    public function testReportsLookupFilesAndSaving(): void
    {
        $log = new Log("{$this->dir}/studstash.log");
        $config = Config::load(['STUDSTASH_DATA_DIR' => $this->dir, 'STUDSTASH_LEGO_BASE_URL' => SimServer::url(), 'STUDSTASH_CATALOG_PICTURES_BASE_URL' => SimServer::url() . '/fallback-sets', 'STUDSTASH_SOURCES_ARCHIVE_ORG' => '0', 'STUDSTASH_HTTP_DELAY_MS' => '0']);
        $http = new HttpClient(5, 0);
        $chain = SourceChain::fromConfig($config, $http, $log) ?? $this->fail('no chain');
        $downloader = new Downloader(new Library($this->dir, '/downloads', $log), $chain, $http, $log);
        $calls = [];
        $downloader->setProgress(function (string $phase, int $done, int $total) use (&$calls): void {
            $calls[] = [$phase, $done, $total];
        });
        $this->assertTrue($downloader->download(SetId::parse('10001') ?? $this->fail())['ok']);
        $this->assertSame(['lookup', 0, 0], $calls[0]);
        $this->assertSame(['files', 0, 8], $calls[1]);
        $this->assertSame(['storing', 8, 8], end($calls));
        $done = array_column(array_filter($calls, fn (array $c): bool => $c[0] === 'files'), 1);
        $sorted = $done;
        sort($sorted);
        $this->assertSame($sorted, $done, 'the count only goes up');
        $this->assertSame(8, max($done));
        $downloader->setProgress(null);
        $this->assertTrue($downloader->download(SetId::parse('10002') ?? $this->fail())['ok']);
    }
}
