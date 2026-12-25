<?php

declare(strict_types=1);

namespace Studstash\Tests;

use Studstash\Backfill;
use Studstash\BackfillState;
use Studstash\Config;
use Studstash\Downloader;
use Studstash\HttpClient;
use Studstash\Library;
use Studstash\Lock;
use Studstash\Log;
use Studstash\Queue;
use Studstash\QueueWorker;
use Studstash\SetId;
use Studstash\SourceChain;

/** The worker against the source simulator: success, final and temporary failures, restart, progress. */
final class QueueWorkerTest extends TestCase
{
    private Queue $queue;
    private Log $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new Log("{$this->dir}/studstash.log");
        $this->queue = new Queue($this->dir, $this->log);
    }

    private function config(): Config
    {
        return Config::load([
            'STUDSTASH_DATA_DIR' => $this->dir,
            'STUDSTASH_LOG_FILE' => "{$this->dir}/studstash.log",
            'STUDSTASH_LEGO_BASE_URL' => SimServer::url(), 'STUDSTASH_CATALOG_PICTURES_BASE_URL' => SimServer::url() . '/fallback-sets',
            'STUDSTASH_SOURCES_ARCHIVE_ORG' => '0',
            'STUDSTASH_HTTP_TIMEOUT' => '5',
            'STUDSTASH_HTTP_DELAY_MS' => '0',
        ]);
    }

    /** The worker with no pause between attempts: a wait makes every waiting job due. */
    private function worker(?Backfill $backfill = null, ?\Closure $after = null, int $lockWaitMs = 0): QueueWorker
    {
        $config = $this->config();
        $library = new Library($this->dir, '/downloads', $this->log);
        $http = new HttpClient(5, 0);
        $downloader = function (?string $only) use ($config, $http, $library): ?Downloader {
            $chain = SourceChain::fromConfig($config, $http, $this->log, $only);
            return $chain === null ? null : new Downloader($library, $chain, $http, $this->log);
        };
        $sleep = function (int $seconds): void {
            foreach ($this->queue->all() as $job) {
                if ($job['state'] === 'queued') {
                    $this->queue->update($job['id'], ['next_at' => '0']);
                }
            }
        };
        return new QueueWorker($this->queue, $downloader, $this->log, $backfill, $after, $sleep, $lockWaitMs);
    }

    private function logText(): string
    {
        return (string) @file_get_contents($this->log->file);
    }

    public function testDownloadsJobsOneAfterTheOther(): void
    {
        $a = $this->queue->enqueue('10002', 'add', '', 1000)['id'];
        $b = $this->queue->enqueue('10004', 'add', '', 1001)['id'];
        $seen = [];
        $r = $this->worker(null, function (SetId $id, array $job) use (&$seen): void {
            $seen[] = $id->id();
        })->run();
        $this->assertSame(['ran' => true, 'done' => 2, 'failed' => 0, 'retried' => 0], $r);
        $this->assertFileExists("{$this->dir}/sets/lego/10002/6000011.pdf");
        $this->assertSame(['lego/10002', 'lego/10004'], $seen);
        $this->assertSame(['done', 'ok', 1], [$this->queue->get($a)['state'], $this->queue->get($a)['result'], $this->queue->get($a)['attempts']]);
        $this->assertSame('no_instructions', $this->queue->get($b)['result'], 'a retired set is kept with what is known');
        $this->assertSame(100, $this->queue->get($a)['done'] * 100 / max(1, $this->queue->get($a)['total']), 'progress per file was recorded');
        $this->assertFileDoesNotExist("{$this->dir}/cache/progress/lego-10002.txt");
        $this->assertStringContainsString('worker finished: 2 done', $this->logText());
    }

    public function testCopiesOfAnImportAreRecordedButNeverOverwritten(): void
    {
        $this->queue->enqueue('10001', 'import', '', 1000, 3);
        $this->queue->enqueue('10002', 'import', '', 1001, 2);
        $this->queue->enqueue('10004', 'import', '', 1002);
        $this->file('sets/lego/10002/set.txt', "name: Mine\nquantity: 5\n");
        $r = QueueWorker::fromConfig($this->config(), $this->log)->run();
        $this->assertSame(3, $r['done']);
        $this->assertStringContainsString("quantity: 3\n", (string) file_get_contents("{$this->dir}/sets/lego/10001/set.txt"));
        $this->assertStringContainsString("quantity: 5\n", (string) file_get_contents("{$this->dir}/sets/lego/10002/set.txt"));
        $this->assertStringNotContainsString('quantity', (string) file_get_contents("{$this->dir}/sets/lego/10004/set.txt"));
    }

    public function testUnknownSetFailsAtOnce(): void
    {
        $id = $this->queue->enqueue('99999', 'add')['id'];
        $r = $this->worker()->run();
        $this->assertSame(1, $r['failed']);
        $job = $this->queue->get($id);
        $this->assertSame(['failed', 1], [$job['state'], $job['attempts']]);
        $this->assertStringContainsString('no source knows this set', $job['error']);
    }

    public function testServerErrorIsTriedAgainThenFails(): void
    {
        $id = $this->queue->enqueue('10005', 'add')['id'];
        $r = $this->worker()->run();
        $this->assertSame(1, $r['failed']);
        $this->assertSame(['failed', count(Queue::BACKOFF) + 1], [$this->queue->get($id)['state'], $this->queue->get($id)['attempts']]);
        $this->assertSame(count(Queue::BACKOFF), $r['retried']);
        $this->assertStringContainsString('attempt 1 failed, trying again in 30 s', $this->logText());
    }

    public function testInvalidSourceFails(): void
    {
        $id = $this->queue->enqueue('10002', 'add', 'no-such-source')['id'];
        $this->worker()->run();
        $this->assertSame(['failed', 'Unknown set or disabled source'], [$this->queue->get($id)['state'], $this->queue->get($id)['error']]);
        $this->assertDirectoryDoesNotExist("{$this->dir}/sets/lego/10002");
    }

    public function testSurvivesARestartAndOnlyOneWorkerRuns(): void
    {
        $id = $this->queue->enqueue('10002', 'add')['id'];
        $this->queue->claim();
        $this->assertSame('running', $this->queue->get($id)['state'], 'the server stopped while this job ran');
        $lock = Lock::acquire($this->dir, 'queue', false);
        $this->assertFalse($this->worker()->run()['ran'], 'another worker holds the lock');
        $this->assertTrue($this->queue->status()['running']);
        $lock?->release();
        $r = $this->worker()->run();
        $this->assertSame(1, $r['done']);
        $this->assertStringContainsString('was running when the server stopped, queued again', $this->logText());
        $this->assertFalse($this->queue->status()['running']);
    }

    public function testNothingToDoAndNoDataFolder(): void
    {
        $this->assertSame(['ran' => true, 'done' => 0, 'failed' => 0, 'retried' => 0], $this->worker()->run());
        $gone = new QueueWorker(new Queue("{$this->dir}/nowhere"), fn () => null, $this->log);
        $this->assertFalse($gone->run()['ran']);
    }

    public function testBackfillJobsRecordTheirOutcome(): void
    {
        $this->file('sets/lego/10002/set.txt', "name: Tiny Car\n");
        $this->file('sets/lego/99999/set.txt', "name: Unknown\n");
        $backfill = Backfill::fromConfig(Config::load(['STUDSTASH_QUEUE_AUTOSTART' => '0', 'STUDSTASH_DATA_DIR' => $this->dir, 'STUDSTASH_LEGO_BASE_URL' => SimServer::url(), 'STUDSTASH_CATALOG_PICTURES_BASE_URL' => SimServer::url() . '/fallback-sets', 'STUDSTASH_SOURCES_ARCHIVE_ORG' => '0', 'STUDSTASH_HTTP_DELAY_MS' => '0', 'STUDSTASH_BACKFILL_DELAY_MS' => '0']), $this->log);
        $this->assertSame(2, $backfill->run()['checked']);
        $state = new BackfillState("{$this->dir}/backfill.tsv");
        $this->assertSame(['queued', 'queued'], array_column($state->read(), 'status'));
        $this->assertCount(2, $this->queue->all());
        // a running backfill asks again: the sets are not due while their jobs wait
        $this->assertSame(0, $backfill->run()['checked']);
        $this->worker($backfill)->run();
        $rows = $state->read();
        $this->assertSame('done', $rows['lego/10002']['status']);
        $this->assertSame(['error', 1], [$rows['lego/99999']['status'], $rows['lego/99999']['attempts']]);
        $this->assertSame(['done' => 1, 'missing' => 0, 'error' => 1], $state->counts(), 'queued rows are not counted');
        $this->assertFileExists("{$this->dir}/sets/lego/10002/6000011.pdf");
    }
}
