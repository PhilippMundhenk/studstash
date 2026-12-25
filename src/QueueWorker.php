<?php

declare(strict_types=1);

namespace Studstash;

/**
 * Runs the jobs of the queue (#32), one at a time, until none is waiting. Only one worker runs per
 * data folder (an exclusive lock); it starts by putting jobs that were running when the server
 * stopped back in line, so a restart resumes where it was. A failed attempt is tried again after
 * the backoff of Queue::BACKOFF, except when no source knows the set.
 */
final class QueueWorker
{
    /**
     * @param \Closure(?string): ?Downloader $downloader the downloader for one source (null: the whole chain), null for a source that is off
     * @param ?\Closure(SetId, array<string, mixed>): void $after called after a set was downloaded with its job (the catalog fills in what it knows, an import sets the copies)
     * @param \Closure(int): void $sleep waits that many seconds
     * @param ?\Closure(): bool $idle work done while no set waits (the MOCs from Rebrickable, #144): a
     *   small batch per call, true when it did something and more is left
     */
    public function __construct(
        private readonly Queue $queue,
        private readonly \Closure $downloader,
        private readonly Log $log,
        private readonly ?Backfill $backfill = null,
        private readonly ?\Closure $after = null,
        private readonly ?\Closure $sleep = null,
        /** how long a new worker waits for the lock of one that is about to finish */
        private readonly int $lockWaitMs = 3000,
        /** the longest pause between two looks at a job that waits for its backoff */
        private readonly int $maxSleep = 30,
        private readonly ?\Closure $idle = null,
    ) {
    }

    public static function fromConfig(Config $config, Log $log): self
    {
        $library = new Library($config->dataDir, $config->publicPrefix(), $log);
        $http = new HttpClient($config->httpTimeout(), delayMs: $config->httpDelayMs());
        $sets = new RebrickableSets($config->dataDir . '/catalog/rebrickable/sets.csv');
        $catalog = new Catalog($config->dataDir);
        $downloader = function (?string $only) use ($config, $http, $library, $log, $sets): ?Downloader {
            $chain = SourceChain::fromConfig($config, $http, $log, $only);
            return $chain === null ? null : new Downloader($library, $chain, $http, $log, $sets, $config->legoLocale(), $config->picturesBaseUrl());
        };
        $after = function (SetId $id, array $job) use ($config, $library, $catalog, $log): void {
            if ($job['origin'] === 'wishlist') {
                // it arrived: it is owned now, not wanted on any list
                (new Wishlist($config->dataDir, $log))->removeEverywhere($id->id());
            }
            if ($job['quantity'] > 1) {
                // the copies of an import; never replaces a number somebody set
                $library->change($id->id(), function (Meta $meta) use ($job): void {
                    if (!$meta->has('quantity')) {
                        $meta->set('quantity', (string) $job['quantity']);
                    }
                });
            }
            if ($config->get('catalog', 'backfill') === true && $catalog->available()) {
                (new CatalogBackfill($library, $catalog, $log))->one($id);
            }
        };
        // BrickLink numbers a search asked for (#162) come first: somebody is waiting for them
        $numbers = PartNumbers::fromConfig($config, $log);
        $idle = static fn (): bool => $numbers->pending() && $numbers->sync(5)['fetched'] > 0;
        return new self(new Queue($config->dataDir, $log), $downloader, $log, Backfill::fromConfig($config, $log), $after, idle: $numbers->pending() ? $idle : null);
    }

    /** @return array{ran: bool, done: int, failed: int, retried: int} ran false when another worker holds the lock */
    public function run(): array
    {
        $result = ['ran' => false, 'done' => 0, 'failed' => 0, 'retried' => 0];
        $lock = is_dir($this->queue->dataDir) ? $this->lock() : null;
        if ($lock === null) {
            return $result;
        }
        $result['ran'] = true;
        $this->queue->recover();
        $this->log->line('queue', 'worker started');
        while (true) {
            $job = $this->queue->claim();
            if ($job === null) {
                // nothing to download now: other work in small batches, then look at the queue again
                if ($this->idle !== null && ($this->idle)()) {
                    continue;
                }
                $wait = $this->queue->waitSeconds();
                if ($wait === null) {
                    break;
                }
                ($this->sleep ?? sleep(...))(max(1, min($wait, $this->maxSleep)));
                continue;
            }
            $state = $this->process($job);
            $result[$state === 'done' ? 'done' : ($state === 'failed' ? 'failed' : 'retried')]++;
        }
        $this->queue->prune();
        $this->log->line('queue', "worker finished: {$result['done']} done, {$result['failed']} failed, {$result['retried']} to try again");
        $lock->release();
        return $result;
    }

    private function lock(): ?Lock
    {
        $until = microtime(true) + $this->lockWaitMs / 1000;
        do {
            $lock = Lock::acquire($this->queue->dataDir, 'queue', false);
            if ($lock !== null) {
                return $lock;
            }
            usleep(200000);
        } while (microtime(true) < $until);
        return null;
    }

    /** @param array<string, mixed> $job @return string the state of the job afterwards */
    private function process(array $job): string
    {
        $id = SetId::parse($job['set']);
        $downloader = $id === null ? null : ($this->downloader)($job['source'] === '' ? null : $job['source']);
        if ($id === null || $downloader === null) {
            return $this->queue->finish($job['id'], false, '', 'Unknown set or disabled source', false);
        }
        $data = $this->queue->dataDir;
        $downloader->setProgress(function (string $phase, int $done, int $total) use ($job, $id, $data): void {
            $this->queue->update($job['id'], ['phase' => $phase, 'done' => (string) $done, 'total' => (string) $total]);
            Progress::write($data, $id, $phase, $done, $total);
        });
        $r = $downloader->download($id);
        Progress::clear($data, $id);
        if ($r['ok'] && $this->after !== null) {
            ($this->after)($id, $job);
        }
        // "no source knows this set" is final; a server error or an unreachable source is tried again
        $error = (string) $r['error'];
        $final = !$r['ok'] && Api::errorKind($error) === 'not_found' && !Queue::transient($error);
        $state = $this->queue->finish($job['id'], $r['ok'], $r['no_instructions'] ? 'no_instructions' : 'ok', $error, !$final);
        if ($job['origin'] === 'backfill' && in_array($state, ['done', 'failed'], true)) {
            $this->backfill?->recordDownload($id, $r);
        }
        return $state;
    }
}
