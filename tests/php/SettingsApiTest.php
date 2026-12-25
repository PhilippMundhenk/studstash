<?php

declare(strict_types=1);

namespace Studstash\Tests;

use Studstash\Config;
use Studstash\Log;
use Studstash\Mode;
use Studstash\Response;
use Studstash\SettingsApi;

final class SettingsApiTest extends TestCase
{
    private const OK = ['HTTP_X_STUDSTASH' => '1', 'HTTP_HOST' => 'studstash.local'];
    private const ADVANCED = [Mode::COOKIE => 'advanced'];

    private function api(array $env = []): SettingsApi
    {
        $config = Config::load($env + ['STUDSTASH_DATA_DIR' => $this->dir]);
        return new SettingsApi($config, Mode::fromConfig($config), new Log("{$this->dir}/log"));
    }

    private function post(string $action, array $post, array $cookie = self::ADVANCED, array $env = []): Response
    {
        return $this->api($env)->handle('POST', $action, $post, self::OK, $cookie);
    }

    private function config(): array
    {
        return json_decode((string) file_get_contents("{$this->dir}/config.json"), true);
    }

    public function testSetEveryType(): void
    {
        $this->assertSame(['ok' => true, 'value' => true], $this->post('set', ['section' => 'sources', 'key' => 'brickinstructions', 'value' => '1'])->data());
        $this->assertSame(['ok' => true, 'value' => 2500], $this->post('set', ['section' => 'http', 'key' => 'delay_ms', 'value' => '2500'])->data());
        $this->assertSame(['ok' => true, 'value' => 'https://example.org'], $this->post('set', ['section' => 'catalog', 'key' => 'base_url', 'value' => 'https://example.org/'])->data());
        $this->assertSame(['ok' => true, 'value' => 'en-us'], $this->post('set', ['section' => 'lego', 'key' => 'locale', 'value' => 'EN-US'])->data());
        $config = $this->config();
        $this->assertSame([true, 2500, 'https://example.org', 'en-us'], [$config['sources']['brickinstructions'], $config['http']['delay_ms'], $config['catalog']['base_url'], $config['lego']['locale']]);
        $this->assertStringContainsString('[settings] http.delay_ms changed', (string) file_get_contents("{$this->dir}/log"));
    }

    public function testStudbenchAddressesAndToken(): void
    {
        $r = $this->post('set', ['section' => 'integrations', 'key' => 'studbench_origins', 'value' => "HTTP://192.168.1.20:8080/, http://bench.lan:3000 http://192.168.1.20:8080"]);
        $this->assertSame(['ok' => true, 'value' => 'http://192.168.1.20:8080, http://bench.lan:3000'], $r->data());
        $this->assertSame(['http://192.168.1.20:8080', 'http://bench.lan:3000'], $this->config()['integrations']['studbench_origins']);
        $this->assertSame(['ok' => true, 'value' => ''], $this->post('set', ['section' => 'integrations', 'key' => 'studbench_origins', 'value' => ''])->data());
        $this->assertSame([], $this->config()['integrations']['studbench_origins']);
        $bad = $this->post('set', ['section' => 'integrations', 'key' => 'studbench_origins', 'value' => 'http://x.lan/path']);
        $this->assertSame([400, 'Each address looks like http://192.168.1.20:8080 (no path)'], [$bad->status, $bad->data()['error']]);
        $this->assertSame(200, $this->post('set', ['section' => 'integrations', 'key' => 'studbench_token', 'value' => 'abc.DEF-123_x~'])->status);
        $this->assertSame(400, $this->post('set', ['section' => 'integrations', 'key' => 'studbench_token', 'value' => 'has space'])->status);
    }

    public function testStudbenchLinkAddress(): void
    {
        $r = $this->post('set', ['section' => 'integrations', 'key' => 'studbench_url', 'value' => 'HTTPS://Bench.Example.org/']);
        $this->assertSame(['ok' => true, 'value' => 'https://bench.example.org'], $r->data());
        $this->assertSame('https://bench.example.org', $this->config()['integrations']['studbench_url']);
        $this->assertSame(['ok' => true, 'value' => ''], $this->post('set', ['section' => 'integrations', 'key' => 'studbench_url', 'value' => ''])->data());
        foreach (['ftp://x.lan', 'http://x.lan/path', 'bench'] as $bad) {
            $this->assertSame(400, $this->post('set', ['section' => 'integrations', 'key' => 'studbench_url', 'value' => $bad])->status, $bad);
        }
    }

    public function testRefusals(): void
    {
        foreach ([
            [['section' => 'sources', 'key' => 'brickinstructions', 'value' => 'yes'], 'Must be on or off'],
            [['section' => 'http', 'key' => 'timeout', 'value' => '-1'], 'Must be a whole number'],
            [['section' => 'catalog', 'key' => 'base_url', 'value' => 'file:///etc/passwd'], 'Must be a web address (http:// or https://)'],
            [['section' => 'lego', 'key' => 'locale', 'value' => 'german'], 'Must look like de-de or en-us'],
            [['section' => 'log', 'key' => 'file', 'value' => '/tmp/x'], 'No setting log.file'],
            [['section' => 'admin', 'key' => 'pin', 'value' => '1234'], 'No setting admin.pin'],
            [['section' => 'nope', 'key' => 'x', 'value' => '1'], 'No setting nope.x'],
        ] as [$post, $error]) {
            $r = $this->post('set', $post);
            $this->assertSame([400, $error], [$r->status, $r->data()['error']]);
        }
        $env = $this->post('set', ['section' => 'http', 'key' => 'timeout', 'value' => '9'], self::ADVANCED, ['STUDSTASH_HTTP_TIMEOUT' => '5']);
        $this->assertSame([409, 'environment'], [$env->status, $env->data()['kind']]);
        $this->assertSame(403, $this->post('set', ['section' => 'http', 'key' => 'timeout', 'value' => '9'], [])->status, 'simple mode');
        $this->assertSame(403, $this->api()->handle('POST', 'set', [], ['HTTP_HOST' => 'x'], self::ADVANCED)->status, 'no X-Studstash');
        $this->assertSame(405, $this->api()->handle('GET', 'set', [], self::OK, self::ADVANCED)->status);
        $this->assertSame(404, $this->api()->handle('POST', 'nope', [], self::OK, self::ADVANCED)->status);
        $this->assertSame(['ok' => true, 'value' => 5], $this->post('set', ['section' => 'uploads', 'key' => 'max_mb', 'value' => '5'])->data());
    }

    public function testPin(): void
    {
        $r = $this->post('pin', ['current' => '', 'new' => '2468']);
        $this->assertSame(['ok' => true, 'pin' => true], $r->data());
        $this->assertSame(['Set-Cookie: ' . (new Mode('2468'))->setCookie(true)], $r->headers, 'this browser stays in advanced mode');
        $this->assertSame('2468', $this->config()['admin']['pin']);
        $withPin = [Mode::COOKIE => (new Mode('2468'))->cookieValue()];
        $this->assertSame(403, $this->post('pin', ['current' => '2468', 'new' => '1357'])->status, 'the plain cookie no longer counts');
        $this->assertSame('wrong_pin', $this->post('pin', ['current' => '1111', 'new' => '1357'], $withPin)->data()['kind']);
        $this->assertSame('pin_format', $this->post('pin', ['current' => '2468', 'new' => '12'], $withPin)->data()['kind']);
        $this->assertSame('pin_format', $this->post('pin', ['current' => '2468', 'new' => 'abcd'], $withPin)->data()['kind']);
        $this->assertSame(['ok' => true, 'pin' => false], $this->post('pin', ['current' => '2468', 'new' => ''], $withPin)->data());
        $this->assertSame('', $this->config()['admin']['pin']);
        $env = $this->post('pin', ['current' => '9999', 'new' => '1357'], [Mode::COOKIE => (new Mode('9999'))->cookieValue()], ['STUDSTASH_ADMIN_PIN' => '9999']);
        $this->assertSame(409, $env->status);
        $this->assertStringContainsString('wrong admin PIN', (string) file_get_contents("{$this->dir}/log"));
    }

    public function testWriteFailures(): void
    {
        if (self::isRoot()) {
            $this->markTestSkipped('root can write anywhere');
        }
        $this->api();
        chmod($this->dir, 0555);
        $this->assertSame(500, $this->post('set', ['section' => 'http', 'key' => 'timeout', 'value' => '9'])->status);
        $this->assertSame(500, $this->post('pin', ['current' => '', 'new' => '2468'])->status);
        chmod($this->dir, 0755);
    }
}
