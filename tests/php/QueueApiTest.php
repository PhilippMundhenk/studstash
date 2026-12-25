<?php

declare(strict_types=1);

namespace Studstash\Tests;

use Studstash\Api;
use Studstash\Config;
use Studstash\Downloader;
use Studstash\HttpClient;
use Studstash\I18n;
use Studstash\Library;
use Studstash\Log;
use Studstash\Mode;
use Studstash\Progress;
use Studstash\Queue;
use Studstash\Response;
use Studstash\SetId;
use Studstash\SourceChain;

/** The queue and progress endpoints (#32, #57). */
final class QueueApiTest extends TestCase
{
    private const OK = ['HTTP_X_STUDSTASH' => '1', 'HTTP_HOST' => 'studstash.local'];
    private Api $api;

    protected function setUp(): void
    {
        parent::setUp();
        $this->api = Api::fromConfig(Config::load([
            'STUDSTASH_DATA_DIR' => $this->dir,
            'STUDSTASH_LOG_FILE' => "{$this->dir}/studstash.log",
            'STUDSTASH_LEGO_BASE_URL' => SimServer::url(), 'STUDSTASH_CATALOG_PICTURES_BASE_URL' => SimServer::url() . '/fallback-sets',
            'STUDSTASH_SOURCES_ARCHIVE_ORG' => '0',
            'STUDSTASH_HTTP_TIMEOUT' => '5',
            'STUDSTASH_HTTP_DELAY_MS' => '0',
            'STUDSTASH_QUEUE_AUTOSTART' => '0',
        ]), new I18n('en'));
    }

    private function post(string $action, array $post, array $cookie = [Mode::COOKIE => 'advanced']): Response
    {
        return $this->api->handle('POST', $action, $post, self::OK, [], $cookie);
    }

    public function testSeveralNumbersGoIntoTheQueue(): void
    {
        $r = $this->post('download', ['set_id' => '10002, 10001,10002', 'queue' => '1']);
        $this->assertSame(200, $r->status);
        $data = $r->data();
        $this->assertTrue($data['queued']);
        $this->assertSame(['lego/10002', 'lego/10001'], array_keys($data['jobs']));
        $this->assertDirectoryDoesNotExist("{$this->dir}/sets/lego/10002", 'nothing is downloaded by the request');
        $again = $this->post('download', ['set_id' => '10001', 'queue' => '1'])->data();
        $this->assertSame(['lego/10001'], $again['already_queued']);
        $this->assertSame($data['jobs']['lego/10001'], $again['jobs']['lego/10001']);
        $status = $this->api->handle('GET', 'queue', [], [], [], [])->data();
        $this->assertSame(['queued' => 2, 'running' => 0, 'done' => 0, 'failed' => 0], $status['counts']);
        $this->assertSame('add', $status['jobs'][0]['origin']);
        $this->assertFalse($status['running']);
    }

    public function testQueueRefusals(): void
    {
        $this->assertSame(400, $this->post('download', ['set_id' => '10002,abc', 'queue' => '1'])->status);
        $this->assertSame(400, $this->post('download', ['set_id' => '10002', 'queue' => '1', 'source' => 'nope'])->status);
        $this->file('sets/lego/10002/set.txt', "name: Tiny Car\n");
        $owned = $this->post('download', ['set_id' => '10002', 'queue' => '1', 'only_new' => '1']);
        $this->assertSame(409, $owned->status);
        $this->assertSame([], (new Queue($this->dir))->all());
        $this->assertSame(200, $this->post('download', ['set_id' => '10001', 'queue' => '1', 'source' => 'lego.com'])->status);
        $simple = $this->post('download', ['set_id' => '10003', 'queue' => '1'], []);
        $this->assertSame(200, $simple->status, 'adding is allowed in simple mode');
    }

    public function testQueueFailsWhenTheFolderCannotBeMade(): void
    {
        $this->file('queue', 'a file in the way');
        $r = $this->post('download', ['set_id' => '10002', 'queue' => '1']);
        $this->assertSame(500, $r->status);
        $this->assertStringContainsString('Cannot create the queue folder', $r->data()['error']);
    }

    public function testRetryAndRemoveNeedAdvancedMode(): void
    {
        $queue = new Queue($this->dir);
        $id = (string) $queue->enqueue('10001', 'add')['id'];
        $queue->finish($id, false, '', 'boom', false);
        foreach (['queue_retry', 'queue_remove'] as $action) {
            $r = $this->post($action, ['job' => $id], []);
            $this->assertSame([403, 'simple_mode'], [$r->status, $r->data()['kind']], $action);
            $this->assertSame(400, $this->post($action, ['job' => '../x'])->status);
        }
        $this->assertSame(400, $this->post('queue_retry', ['job' => 'finished'])->status);
        $this->assertSame(['ok' => true, 'changed' => 1], $this->post('queue_retry', ['job' => $id])->data());
        $this->assertSame('queued', $queue->get($id)['state']);
        $queue->finish($id, false, '', 'boom', false);
        $this->assertSame(['ok' => true, 'changed' => 1], $this->post('queue_remove', ['job' => 'finished'])->data());
        $this->assertSame([], $queue->all());
        $this->assertSame(['ok' => true, 'changed' => 0], $this->post('queue_retry', ['job' => 'all'])->data());
    }

    public function testTheQueueSaysWhatHappenedInPlainWords(): void
    {
        $this->file('sets/lego/10848/set.txt', "name: Tiny Car\n");
        $queue = new Queue($this->dir);
        $id = (string) $queue->enqueue('10848', 'add')['id'];
        $queue->finish($id, false, '', 'no asset URLs found: set may be retired or the page format changed', false);
        $queue->finish((string) $queue->enqueue('99999', 'add')['id'], false, '', 'no source knows this set', false);
        $jobs = $this->api->handle('GET', 'queue', [], [], [], [])->data()['jobs'];
        $byNumber = array_column($jobs, null, 'number');
        $this->assertSame(['Tiny Car', true, false, 'no_instructions'], [$byNumber['10848']['name'], $byNumber['10848']['exists'], $byNumber['10848']['ignored'], $byNumber['10848']['reason']]);
        $this->assertSame('https://www.lego.com/en-us/product/10848', $byNumber['10848']['lego_url']);
        $this->assertStringStartsWith('https://rebrickable.com/sets/10848-1', $byNumber['10848']['rebrickable_url']);
        $this->assertSame(['', false, 'unknown'], [$byNumber['99999']['name'], $byNumber['99999']['exists'], $byNumber['99999']['reason']]);
    }

    public function testIgnoringASetStopsItsJobsAndCanBeUndone(): void
    {
        $this->file('sets/lego/10848/set.txt', "name: Tiny Car\nquantity: 2\n");
        $queue = new Queue($this->dir);
        $queue->finish((string) $queue->enqueue('10848', 'add')['id'], false, '', 'no asset URLs found: x', false);
        $queue->enqueue('10848', 'add');
        $this->assertSame(['ok' => true, 'ignored' => true], $this->post('ignore', ['set_id' => '10848'])->data());
        $this->assertSame([], $queue->all(), 'waiting and failed jobs are gone');
        $text = (string) file_get_contents("{$this->dir}/sets/lego/10848/set.txt");
        $this->assertStringContainsString('instructions_ignored: ' . gmdate('Y-m-d'), $text);
        $this->assertStringContainsString("name: Tiny Car\n", $text);
        $this->assertSame(['ok' => true, 'ignored' => false], $this->post('unignore', ['set_id' => '10848'])->data());
        $this->assertStringNotContainsString('instructions_ignored', (string) file_get_contents("{$this->dir}/sets/lego/10848/set.txt"));
        $this->assertStringContainsString('quantity: 2', (string) file_get_contents("{$this->dir}/sets/lego/10848/set.txt"));
    }

    public function testIgnoringRefusals(): void
    {
        $this->file('sets/custom/mine/set.txt', "name: Mine\n");
        $this->assertSame(404, $this->post('ignore', ['set_id' => '10848'])->status);
        $this->assertSame(404, $this->post('ignore', ['set_id' => '../x'])->status);
        $this->assertSame([400, 'no_source'], [$this->post('ignore', ['set_id' => 'custom/mine'])->status, $this->post('ignore', ['set_id' => 'custom/mine'])->data()['kind']]);
        $this->file('sets/lego/10848/set.txt', "name: Tiny Car\n");
        foreach (['ignore', 'unignore'] as $action) {
            $r = $this->post($action, ['set_id' => '10848'], []);
            $this->assertSame([403, 'simple_mode'], [$r->status, $r->data()['kind']], $action);
        }
        $this->assertStringNotContainsString('instructions_ignored', (string) file_get_contents("{$this->dir}/sets/lego/10848/set.txt"));
        $this->assertSame(405, $this->api->handle('GET', 'ignore', ['set_id' => '10848'], self::OK, [], [Mode::COOKIE => 'advanced'])->status);
    }

    public function testProgressEndpoint(): void
    {
        $this->assertSame(400, $this->api->handle('GET', 'progress', ['set_id' => '../x'], [])->status);
        $this->assertSame(['ok' => true, 'id' => 'lego/10001', 'active' => false, 'phase' => '', 'done' => 0, 'total' => 0], $this->api->handle('GET', 'progress', ['set_id' => '10001'], [])->data());
        Progress::write($this->dir, SetId::parse('10001') ?? $this->fail(), 'files', 2, 3);
        $this->assertSame(['ok' => true, 'id' => 'lego/10001', 'active' => true, 'phase' => 'files', 'done' => 2, 'total' => 3], $this->api->handle('GET', 'progress', ['set_id' => 'lego/10001'], [])->data());
    }

    public function testADownloadLeavesNoProgressBehind(): void
    {
        $this->assertSame(200, $this->post('download', ['set_id' => '10002'])->status);
        $this->assertFileDoesNotExist("{$this->dir}/cache/progress/lego-10002.txt");
        $this->assertFileExists("{$this->dir}/sets/lego/10002/6000011.pdf");
    }

    public function testAWorkerThatCannotBeStartedIsLogged(): void
    {
        $log = new Log("{$this->dir}/studstash.log");
        $library = new Library($this->dir, '/downloads', $log);
        $http = new HttpClient(1, 0);
        $downloader = fn (): Downloader => new Downloader($library, new SourceChain([], $log), $http, $log);
        $api = new Api($library, $log, new I18n('en'), $downloader, [], null, null, null, null, null, null, true, null, null, new Queue($this->dir, $log), fn (): bool => false);
        $this->assertSame(200, $api->handle('POST', 'download', ['set_id' => '10002', 'queue' => '1'], self::OK)->status);
        $this->assertStringContainsString('the queue worker could not be started', (string) file_get_contents("{$this->dir}/studstash.log"));
    }
}
