<?php

declare(strict_types=1);

namespace Studstash\Tests;

use Studstash\HttpClient;

final class HttpClientTest extends TestCase
{
    public function testGet(): void
    {
        $http = new HttpClient(5, 1);
        $ok = $http->get(SimServer::url() . '/de-de/service/building-instructions/10001');
        $this->assertSame(200, $ok['status']);
        $this->assertStringContainsString('Sample Propeller Plane', $ok['body']);
        $this->assertSame('', $ok['error']);
        $this->assertSame(404, $http->get(SimServer::url() . '/nothing')['status']);
        // 500 is retried, then reported
        $this->assertSame(500, $http->get(SimServer::url() . '/de-de/service/building-instructions/10005')['status']);
    }

    public function testGetOnceTellsHowLongToWait(): void
    {
        $http = new HttpClient(5, 2);
        $limited = $http->getOnce(SimServer::url() . '/limited/sitemap.xml');
        $this->assertSame([429, 'local_rate_limited', 120], [$limited['status'], $limited['body'], $limited['retry_after']]);
        $ok = $http->getOnce(SimServer::url() . '/sitemap.xml');
        $this->assertSame([200, 0, ''], [$ok['status'], $ok['retry_after'], $ok['error']]);
        $this->assertSame(0, (new HttpClient(1, 0))->getOnce('http://127.0.0.1:9/')['status']);
        $now = 1798000000;
        $this->assertSame(120, HttpClient::retryAfter('120', $now));
        $this->assertSame(90, HttpClient::retryAfter(gmdate('D, d M Y H:i:s', $now + 90) . ' GMT', $now));
        $this->assertSame(0, HttpClient::retryAfter(gmdate('D, d M Y H:i:s', $now - 90) . ' GMT', $now), 'a date in the past');
        $this->assertSame(0, HttpClient::retryAfter('', $now));
        $this->assertSame(0, HttpClient::retryAfter('soon, maybe', $now));
    }

    public function testGetWithoutAServer(): void
    {
        $r = (new HttpClient(1, 0))->get('http://127.0.0.1:9/');
        $this->assertSame(0, $r['status']);
        $this->assertNotSame('', $r['error']);
    }

    public function testOnlyHttpAndHttps(): void
    {
        $r = (new HttpClient(1, 0))->get('file:///etc/passwd');
        $this->assertSame(0, $r['status']);
        $this->assertSame('', $r['body']);
    }

    public function testDownloadAllInParallelWithFailures(): void
    {
        $base = SimServer::url() . '/cdn/product-assets/';
        $targets = [];
        foreach (['6000001.pdf', '6000002.pdf', '6000003.pdf', '6000001.png', '6000002.png'] as $f) {
            $targets[$base . 'product.bi.core.' . substr($f, -3) . '/' . $f] = "{$this->dir}/$f";
        }
        $targets[$base . 'product.bi.core.pdf/6000022.pdf'] = "{$this->dir}/6000022.pdf";
        $targets[$base . 'product.bi.core.pdf/6000023.pdf'] = "{$this->dir}/missing/6000023.pdf";
        $results = (new HttpClient(5, 1, 2))->downloadAll($targets);
        $this->assertSame([null, null, null, null, null, 'HTTP 404', 'cannot write ' . "{$this->dir}/missing/6000023.pdf.part"], array_values($results));
        $this->assertStringStartsWith('%PDF', (string) file_get_contents("{$this->dir}/6000001.pdf"));
        $this->assertSame(['6000001.pdf', '6000001.png', '6000002.pdf', '6000002.png', '6000003.pdf'], array_values(array_diff(scandir($this->dir), ['.', '..'])));
    }

    public function testDownloadAllReportsProgressAfterEveryBatch(): void
    {
        $base = SimServer::url() . '/cdn/product-assets/';
        $targets = [];
        foreach (['6000001.pdf', '6000002.pdf', '6000003.pdf'] as $f) {
            $targets[$base . 'product.bi.core.pdf/' . $f] = "{$this->dir}/$f";
        }
        $calls = [];
        (new HttpClient(5, 0, 2))->downloadAll($targets, 0, function (int $done, int $total) use (&$calls): void {
            $calls[] = [$done, $total];
        });
        $this->assertSame([[2, 3], [3, 3]], $calls);
    }

    public function testDownloadErrorWithoutAResponse(): void
    {
        $results = (new HttpClient(1, 0))->downloadAll(['http://127.0.0.1:9/a.pdf' => "{$this->dir}/a.pdf"]);
        $this->assertNotNull($results['http://127.0.0.1:9/a.pdf']);
        $this->assertFileDoesNotExist("{$this->dir}/a.pdf.part");
    }

    public function testPageRequestsToOneHostAreSpacedOut(): void
    {
        $http = new HttpClient(5, 0, delayMs: 250);
        $url = SimServer::url() . '/de-de/service/building-instructions/10001';
        $start = microtime(true);
        $http->get($url);
        $first = microtime(true) - $start;
        $http->get($url);
        $http->get($url);
        $this->assertLessThan(0.2, $first, 'the first request to a host does not wait');
        $this->assertGreaterThanOrEqual(0.45, microtime(true) - $start);
        $start = microtime(true);
        (new HttpClient(5, 0))->get($url);
        (new HttpClient(5, 0))->get($url);
        $this->assertLessThan(0.45, microtime(true) - $start, 'no delay by default');
    }

    public function testDownloadsOneByOneWithAPause(): void
    {
        $base = SimServer::url() . '/cdn/product-assets/product.bi.core.pdf/';
        $targets = [$base . '6000001.pdf' => "{$this->dir}/a.pdf", $base . '6000002.pdf' => "{$this->dir}/b.pdf", $base . '6000022.pdf' => "{$this->dir}/c.pdf"];
        $start = microtime(true);
        $results = (new HttpClient(5, 0))->downloadAll($targets, 120);
        $this->assertGreaterThanOrEqual(0.33, microtime(true) - $start);
        $this->assertSame([null, null, 'HTTP 404'], array_values($results));
    }

    public function testPeekReadsTheStartOfAFile(): void
    {
        $http = new HttpClient(5, 0);
        $pdf = SimServer::url() . '/cdn/product-assets/product.bi.core.pdf/6000001.pdf';
        $this->assertSame(['status' => 200, 'body' => '%PDF', 'error' => ''], $http->peek($pdf, 4));
        $this->assertStringStartsWith('%PDF-1.4', $http->peek($pdf)['body']);
        $this->assertSame(404, $http->peek(SimServer::url() . '/nothing')['status']);
        $down = $http->peek('http://127.0.0.1:9/a.pdf');
        $this->assertSame([0, ''], [$down['status'], $down['body']]);
        $this->assertNotSame('', $down['error']);
    }

    public function testHead(): void
    {
        $http = new HttpClient(5, 0);
        $r = $http->head(SimServer::url() . '/media/downloads/themes.csv.gz');
        $this->assertSame(200, $r['status']);
        $this->assertSame('Sat, 05 Dec 2026 07:12:00 GMT', $r['headers']['last-modified']);
        $this->assertSame('', $r['error']);
        $this->assertSame(404, $http->head(SimServer::url() . '/nothing')['status']);
        $none = $http->head('http://127.0.0.1:9/');
        $this->assertSame([0, []], [$none['status'], $none['headers']]);
        $this->assertNotSame('', $none['error']);
    }
}
