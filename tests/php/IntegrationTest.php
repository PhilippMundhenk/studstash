<?php

declare(strict_types=1);

namespace Studstash\Tests;

use Studstash\Config;
use Studstash\Integration;

/** Studbench by URL (#197): exact origins, preflight, the token. */
final class IntegrationTest extends TestCase
{
    private function integration(array $origins = ['http://192.168.1.20:8080'], string $token = 'tok'): Integration
    {
        file_put_contents("{$this->dir}/config.json", json_encode(['integrations' => ['studbench_origins' => $origins, 'studbench_token' => $token]]));
        return Integration::fromConfig(Config::load(['STUDSTASH_DATA_DIR' => $this->dir]));
    }

    public function testOffByDefault(): void
    {
        $integration = Integration::fromConfig(Config::load(['STUDSTASH_DATA_DIR' => $this->dir]));
        $this->assertFalse($integration->enabled());
        $this->assertFalse($integration->allowed('http://192.168.1.20:8080'));
        $this->assertFalse($integration->tokenMatches('anything'));
        $this->assertSame([], $integration->headers('http://192.168.1.20:8080', 'GET'));
        $this->assertSame('', $integration->studbench(), 'no "Open in Studbench" (#203)');
    }

    public function testOriginsAreExact(): void
    {
        $integration = $this->integration([' HTTP://192.168.1.20:8080/ ', 'http://bench.lan', 'ftp://x', 'http://a.lan/path', 7, 'http://bench.lan']);
        $this->assertTrue($integration->enabled());
        $this->assertSame('http://192.168.1.20:8080', $integration->studbench(), 'the first address');
        foreach (['http://192.168.1.20:8080', 'http://bench.lan'] as $ok) {
            $this->assertTrue($integration->allowed($ok), $ok);
        }
        foreach (['http://192.168.1.20', 'http://192.168.1.20:8081', 'https://192.168.1.20:8080', 'http://bench.lan:80', 'http://evil.bench.lan', 'null', '*', '', 'http://a.lan'] as $no) {
            $this->assertFalse($integration->allowed($no), $no);
        }
    }

    public function testLinkAddress(): void
    {
        file_put_contents("{$this->dir}/config.json", json_encode(['integrations' => ['studbench_origins' => ['http://a.lan:1', 'http://b.lan:2'], 'studbench_url' => 'HTTPS://Bench.Example.org/']]));
        $integration = Integration::fromConfig(Config::load(['STUDSTASH_DATA_DIR' => $this->dir]));
        $this->assertSame('https://bench.example.org', $integration->studbench(), 'links use studbench_url');
        $this->assertTrue($integration->allowed('https://bench.example.org'), 'its origin is allowed automatically');
        $this->assertTrue($integration->allowed('http://a.lan:1'));
        file_put_contents("{$this->dir}/config.json", json_encode(['integrations' => ['studbench_origins' => ['http://a.lan:1'], 'studbench_url' => 'http://a.lan:1']]));
        $same = Integration::fromConfig(Config::load(['STUDSTASH_DATA_DIR' => $this->dir]));
        $this->assertSame('http://a.lan:1', $same->studbench());
        $this->assertTrue($same->allowed('http://a.lan:1'));
        file_put_contents("{$this->dir}/config.json", json_encode(['integrations' => ['studbench_url' => 'http://only.lan:9']]));
        $only = Integration::fromConfig(Config::load(['STUDSTASH_DATA_DIR' => $this->dir]));
        $this->assertTrue($only->enabled(), 'the address alone connects');
        $this->assertSame('http://only.lan:9', $only->studbench());
        file_put_contents("{$this->dir}/config.json", json_encode(['integrations' => ['studbench_origins' => ['http://a.lan:1'], 'studbench_url' => 'nonsense']]));
        $this->assertSame('http://a.lan:1', Integration::fromConfig(Config::load(['STUDSTASH_DATA_DIR' => $this->dir]))->studbench(), 'fallback: the first origin');
    }

    public function testLinkAddressFromEnvironment(): void
    {
        $config = Config::load(['STUDSTASH_DATA_DIR' => $this->dir, 'STUDSTASH_INTEGRATIONS_STUDBENCH_URL' => 'http://env.lan:5']);
        $this->assertTrue($config->overridden('integrations', 'studbench_url'), 'shown read-only on the settings page');
        $this->assertSame('http://env.lan:5', Integration::fromConfig($config)->studbench());
    }

    public function testEnvironmentListsOrigins(): void
    {
        $config = Config::load(['STUDSTASH_DATA_DIR' => $this->dir, 'STUDSTASH_INTEGRATIONS_STUDBENCH_ORIGINS' => 'http://a.lan:1, http://b.lan:2 ,']);
        $this->assertSame(['http://a.lan:1', 'http://b.lan:2'], $config->get('integrations', 'studbench_origins'));
        $this->assertTrue(Integration::fromConfig($config)->allowed('http://b.lan:2'));
    }

    public function testToken(): void
    {
        $integration = $this->integration();
        $this->assertTrue($integration->tokenMatches('tok'));
        $this->assertFalse($integration->tokenMatches('tok2'));
        $this->assertFalse($integration->tokenMatches(''));
        $this->assertFalse($this->integration([], '')->tokenMatches(''));
    }

    public function testCrossOrigin(): void
    {
        $this->assertSame('', Integration::crossOrigin(['HTTP_HOST' => 'studstash.lan']));
        $this->assertSame('', Integration::crossOrigin(['HTTP_HOST' => 'Studstash.lan:8080', 'HTTP_ORIGIN' => 'http://studstash.lan:8080']));
        $this->assertSame('http://studstash.lan:9', Integration::crossOrigin(['HTTP_HOST' => 'studstash.lan:8080', 'HTTP_ORIGIN' => 'http://studstash.lan:9']));
        $this->assertSame('null', Integration::crossOrigin(['HTTP_HOST' => 'studstash.lan', 'HTTP_ORIGIN' => 'null']));
    }

    public function testHeadersAndPreflight(): void
    {
        $integration = $this->integration();
        $headers = $integration->headers('http://192.168.1.20:8080', 'POST');
        $this->assertContains('Access-Control-Allow-Origin: http://192.168.1.20:8080', $headers);
        $this->assertContains('Access-Control-Allow-Methods: POST, OPTIONS', $headers);
        $this->assertContains('Vary: Origin', $headers);
        $this->assertSame([], array_filter($headers, fn (string $h): bool => stripos($h, 'credentials') !== false));
        $ok = $integration->preflight('http://192.168.1.20:8080', 'GET');
        $this->assertSame([204, ''], [$ok->status, $ok->body]);
        $this->assertSame($headers[0], $ok->headers[0]);
        $no = $integration->preflight('http://evil.lan', 'GET');
        $this->assertSame([403, 'origin_denied', []], [$no->status, $no->data()['kind'], $no->headers]);
        $this->assertSame(403, $integration->preflight('', 'GET')->status);
    }

    public function testExportGate(): void
    {
        $integration = $this->integration();
        $host = ['HTTP_HOST' => 'studstash.lan'];
        $this->assertNull($integration->gateExport('GET', $host));
        $this->assertNull($integration->gateExport('GET', $host + ['HTTP_ORIGIN' => 'http://192.168.1.20:8080']));
        $this->assertSame(403, $integration->gateExport('GET', $host + ['HTTP_ORIGIN' => 'http://evil.lan'])->status);
        $this->assertSame(204, $integration->gateExport('OPTIONS', $host + ['HTTP_ORIGIN' => 'http://192.168.1.20:8080'])->status);
        $this->assertSame(403, $integration->gateExport('OPTIONS', $host + ['HTTP_ORIGIN' => 'http://evil.lan'])->status);
        $this->assertNull($this->integration([])->gateExport('GET', $host));
    }
}
