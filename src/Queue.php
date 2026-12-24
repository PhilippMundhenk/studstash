<?php

declare(strict_types=1);

namespace Studstash;

/**
 * The persistent download queue (#32): one text file per job in <data>/queue/<id>.txt, so a
 * restart of the container loses nothing and every job can be read with grep:
 *
 *     set: lego/10001
 *     origin: add            (add, backfill, import, wishlist, repair, recheck)
 *     source:                (one source of the chain, empty: all of them)
 *     quantity: 1            (copies to record when the set arrives, from an import)
 *     state: queued          (queued, running, done, failed)
 *     attempts: 0
 *     next_at: 1796500000    (not before; backoff after a failed attempt)
 *     phase / done / total   (progress of the running attempt, per file)
 *     result:                (ok, no_instructions)
 *     error: ...
 *     created / updated: 2026-12-06T10:00:00Z
 *
 * One worker (QueueWorker, bin/queue.php) runs the jobs one at a time. A set has at most one
 * waiting or running job: asking again returns that job.
 */
final class Queue
{
    /** Seconds to wait after the 1st, 2nd, … failed attempt; a job fails for good after the last one. */
    public const BACKOFF = [30, 120, 600, 3600];

    /** How long finished and failed jobs stay listed. */
    public const KEEP_DONE = 3600;
    public const KEEP_FAILED = 7 * 86400;

    public const ORIGINS = ['add', 'backfill', 'import', 'wishlist', 'repair', 'recheck'];
    private const STATES = ['queued', 'running', 'done', 'failed'];

    public function __construct(public readonly string $dataDir, private readonly ?Log $log = null)
    {
    }

    public function dir(): string
    {
        return $this->dataDir . '/queue';
    }

    /** True when an error message says the source could not be reached or failed itself (worth another try). */
    public static function transient(string $error): bool
    {
        return preg_match('/HTTP (5[0-9]{2}|429)|Could not resolve|Connection|timed out|Timeout|refused|SSL|Failed to connect/i', $error) === 1;
    }

    /** Starts bin/queue.php in the background; nothing from a request goes into the command. */
    public static function spawnWorker(string $dataDir): bool
    {
        $script = escapeshellarg(dirname(__DIR__) . '/bin/queue.php');
        exec('php ' . $script . ' ' . escapeshellarg($dataDir) . ' >/dev/null 2>&1 &', $output, $code);
        return $code === 0;
    }

    /**
     * Adds a job unless the set already has a waiting or running one.
     *
     * @return array{ok: bool, id: ?string, duplicate: bool, error: ?string}
     */
    public function enqueue(string $rawSet, string $origin, string $source = '', ?int $now = null, int $quantity = 1): array
    {
        $set = SetId::parse($rawSet);
        if ($set === null || !in_array($origin, self::ORIGINS, true) || ($source !== '' && !preg_match('/^[a-z0-9._-]{1,40}$/', $source))) {
            return ['ok' => false, 'id' => null, 'duplicate' => false, 'error' => 'Invalid set id: ' . trim($rawSet)];
        }
        if (!is_dir($this->dir()) && !@mkdir($this->dir(), 0777, true) && !is_dir($this->dir())) {
            return ['ok' => false, 'id' => null, 'duplicate' => false, 'error' => 'Cannot create the queue folder, check the permissions of the data folder'];
        }
        $lock = Lock::acquire($this->dataDir, 'queue-files');
        try {
            foreach ($this->all() as $job) {
                if ($job['set'] === $set->id() && in_array($job['state'], ['queued', 'running'], true)) {
                    return ['ok' => true, 'id' => $job['id'], 'duplicate' => true, 'error' => null];
                }
            }
            $now ??= time();
            $id = gmdate('YmdHis', $now) . '-' . bin2hex(random_bytes(3));
            $meta = Meta::parse('');
            foreach (['set' => $set->id(), 'origin' => $origin, 'source' => $source, 'state' => 'queued', 'quantity' => (string) max(1, min(Library::MAX_QUANTITY, $quantity)), 'attempts' => '0', 'next_at' => (string) $now, 'created' => gmdate('Y-m-d\TH:i:s\Z', $now), 'updated' => gmdate('Y-m-d\TH:i:s\Z', $now)] as $k => $v) {
                $meta->set($k, $v);
            }
            if (!AtomicFile::write($this->file($id), $meta->toString())) {
                return ['ok' => false, 'id' => null, 'duplicate' => false, 'error' => 'Cannot write the job file'];
            }
            $this->log?->line($set->id(), "queued ($origin)");
            return ['ok' => true, 'id' => $id, 'duplicate' => false, 'error' => null];
        } finally {
            $lock?->release();
        }
    }

    /**
     * Every job, oldest first.
     *
     * @return list<array{id: string, set: string, origin: string, source: string, state: string, quantity: int, attempts: int, next_at: int, phase: string, done: int, total: int, result: string, error: string, created: string, updated: string}>
     */
    public function all(): array
    {
        $jobs = [];
        $files = glob($this->dir() . '/*.txt') ?: [];
        sort($files);
        foreach ($files as $file) {
            $job = $this->parse(basename($file, '.txt'), Meta::read($file));
            if ($job !== null) {
                $jobs[] = $job;
            }
        }
        return $jobs;
    }

    /** @return array<string, mixed>|null */
    public function get(string $id): ?array
    {
        return self::validId($id) ? $this->parse($id, Meta::read($this->file($id))) : null;
    }

    public static function validId(string $id): bool
    {
        return preg_match('/^[0-9]{14}-[0-9a-f]{6}$/', $id) === 1;
    }

    /**
     * What the pages show: the jobs (waiting and running ones first) and how many there are per state.
     *
     * @return array{counts: array<string, int>, jobs: list<array<string, mixed>>, running: bool}
     */
    public function status(int $limit = 100): array
    {
        $counts = array_fill_keys(self::STATES, 0);
        $rank = ['running' => 0, 'queued' => 1, 'failed' => 2, 'done' => 3];
        // one entry per set (#132): the most urgent job, the newest of equals
        $best = [];
        foreach ($this->all() as $job) {
            $have = $best[$job['set']] ?? null;
            if ($have === null || $rank[$job['state']] < $rank[$have['state']] || ($rank[$job['state']] === $rank[$have['state']] && $job['id'] > $have['id'])) {
                $best[$job['set']] = $job;
            }
        }
        $jobs = array_values($best);
        foreach ($jobs as $job) {
            $counts[$job['state']]++;
        }
        usort($jobs, fn (array $a, array $b): int => $rank[$a['state']] <=> $rank[$b['state']] ?: strcmp($a['id'], $b['id']));
        $probe = Lock::acquire($this->dataDir, 'queue', false);
        $running = $probe === null;
        $probe?->release();
        return ['counts' => $counts, 'jobs' => array_slice($jobs, 0, $limit), 'running' => $running];
    }

    /**
     * Removes the jobs of one set that are not running (#132: ignoring a set stops its retries).
     * A running job finishes first.
     *
     * @return int how many
     */
    public function dropSet(string $set): int
    {
        $n = 0;
        foreach ($this->all() as $job) {
            if ($job['set'] === $set && in_array($job['state'], ['queued', 'failed', 'done'], true) && @unlink($this->file($job['id']))) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * What a job means for the person, in one word for the pages to put into plain words (#132):
     * waiting, running, retry, done, no_instructions (LEGO offers none online), unknown (no source
     * knows the number), unreachable, partial or failed.
     *
     * @param array<string, mixed> $job
     */
    public static function reason(array $job): string
    {
        $error = (string) $job['error'];
        $kind = Api::errorKind($error);
        return match (true) {
            $job['state'] === 'running' => 'running',
            $job['state'] === 'done' => $job['result'] === 'no_instructions' ? 'no_instructions' : 'done',
            $job['state'] === 'queued' => $job['attempts'] > 0 ? 'retry' : 'waiting',
            self::transient($error) => 'unreachable',
            str_starts_with($error, 'no asset URLs found') => 'no_instructions',
            $kind === 'not_found' => 'unknown',
            $kind === 'partial' => 'partial',
            default => 'failed',
        };
    }

    /** True when a job waits (or is due to retry): a worker should be running. */
    public function pending(): bool
    {
        foreach ($this->all() as $job) {
            if (in_array($job['state'], ['queued', 'running'], true)) {
                return true;
            }
        }
        return false;
    }

    /** The oldest waiting job that is due, now running; null when none is due. @return array<string, mixed>|null */
    public function claim(?int $now = null): ?array
    {
        $now ??= time();
        foreach ($this->all() as $job) {
            if ($job['state'] === 'queued' && $job['next_at'] <= $now) {
                $this->update($job['id'], ['state' => 'running', 'phase' => '', 'done' => '0', 'total' => '0']);
                return $this->get($job['id']);
            }
        }
        return null;
    }

    /** Seconds until the next waiting job is due (0 when one is due now), null without waiting jobs. */
    public function waitSeconds(?int $now = null): ?int
    {
        $now ??= time();
        $wait = null;
        foreach ($this->all() as $job) {
            if ($job['state'] === 'queued') {
                $wait = min($wait ?? PHP_INT_MAX, max(0, $job['next_at'] - $now));
            }
        }
        return $wait;
    }

    /** After a restart no job is running: put the ones that were back. The worker calls it holding its lock. */
    public function recover(): int
    {
        $n = 0;
        foreach ($this->all() as $job) {
            if ($job['state'] === 'running') {
                $this->update($job['id'], ['state' => 'queued', 'next_at' => (string) time()]);
                $this->log?->line($job['set'], 'queue: was running when the server stopped, queued again');
                $n++;
            }
        }
        return $n;
    }

    /** @param array<string, string> $fields */
    public function update(string $id, array $fields): bool
    {
        $meta = self::validId($id) ? Meta::read($this->file($id)) : null;
        if ($meta === null) {
            return false;
        }
        foreach ($fields + ['updated' => gmdate('Y-m-d\TH:i:s\Z')] as $k => $v) {
            $meta->set($k, $v);
        }
        return AtomicFile::write($this->file($id), $meta->toString());
    }

    /**
     * A finished attempt: done, or a retry after the backoff, or failed for good. $retry false
     * fails at once (an error another attempt cannot fix).
     *
     * @return string the state afterwards
     */
    public function finish(string $id, bool $ok, string $result, string $error, bool $retry = true, ?int $now = null): string
    {
        $job = $this->get($id);
        if ($job === null) {
            return 'gone';
        }
        $now ??= time();
        $attempts = $job['attempts'] + 1;
        if ($ok) {
            $this->update($id, ['state' => 'done', 'attempts' => (string) $attempts, 'result' => $result, 'error' => '']);
            // older failed or finished jobs of the set are history now: one entry per set (#132)
            foreach ($this->all() as $other) {
                if ($other['set'] === $job['set'] && $other['id'] !== $id && in_array($other['state'], ['failed', 'done'], true)) {
                    @unlink($this->file($other['id']));
                }
            }
            return 'done';
        }
        if ($retry && $attempts <= count(self::BACKOFF)) {
            $this->update($id, ['state' => 'queued', 'attempts' => (string) $attempts, 'error' => $error, 'next_at' => (string) ($now + self::BACKOFF[$attempts - 1])]);
            $this->log?->line($job['set'], "queue: attempt $attempts failed, trying again in " . self::BACKOFF[$attempts - 1] . " s: $error");
            return 'queued';
        }
        $this->update($id, ['state' => 'failed', 'attempts' => (string) $attempts, 'error' => $error]);
        $this->log?->line($job['set'], "queue: failed after $attempts attempts: $error");
        return 'failed';
    }

    /** Puts a failed job back (advanced mode); "all" every failed one. @return int how many */
    public function retry(string $id): int
    {
        $n = 0;
        foreach ($this->all() as $job) {
            if ($job['state'] === 'failed' && ($id === 'all' || $job['id'] === $id) && !$this->hasLive($job['set'])) {
                $this->update($job['id'], ['state' => 'queued', 'attempts' => '0', 'error' => '', 'next_at' => (string) time()]);
                $n++;
            }
        }
        return $n;
    }

    /** Removes a waiting or failed job, or "finished": every done and failed job. @return int how many */
    public function remove(string $id): int
    {
        $n = 0;
        foreach ($this->all() as $job) {
            $match = $id === 'finished' ? in_array($job['state'], ['done', 'failed'], true) : $job['id'] === $id && in_array($job['state'], ['queued', 'failed', 'done'], true);
            if ($match && @unlink($this->file($job['id']))) {
                $n++;
            }
        }
        return $n;
    }

    /** Deletes done jobs after an hour and failed ones after a week. */
    public function prune(?int $now = null): int
    {
        $now ??= time();
        $n = 0;
        foreach ($this->all() as $job) {
            $age = $now - (int) strtotime($job['updated']);
            if (($job['state'] === 'done' && $age > self::KEEP_DONE) || ($job['state'] === 'failed' && $age > self::KEEP_FAILED)) {
                $n += @unlink($this->file($job['id'])) ? 1 : 0;
            }
        }
        return $n;
    }

    private function hasLive(string $set): bool
    {
        foreach ($this->all() as $job) {
            if ($job['set'] === $set && in_array($job['state'], ['queued', 'running'], true)) {
                return true;
            }
        }
        return false;
    }

    private function file(string $id): string
    {
        return $this->dir() . "/$id.txt";
    }

    /** @return array<string, mixed>|null */
    private function parse(string $id, ?Meta $meta): ?array
    {
        if ($meta === null || !self::validId($id) || SetId::parse((string) $meta->get('set')) === null || !in_array($meta->get('state'), self::STATES, true)) {
            return null;
        }
        return [
            'id' => $id,
            'set' => (string) $meta->get('set'),
            'origin' => (string) $meta->get('origin'),
            'source' => (string) $meta->get('source'),
            'state' => (string) $meta->get('state'),
            'quantity' => max(1, (int) $meta->get('quantity')),
            'attempts' => (int) $meta->get('attempts'),
            'next_at' => (int) $meta->get('next_at'),
            'phase' => (string) $meta->get('phase'),
            'done' => (int) $meta->get('done'),
            'total' => (int) $meta->get('total'),
            'result' => (string) $meta->get('result'),
            'error' => (string) $meta->get('error'),
            'created' => (string) $meta->get('created'),
            'updated' => (string) $meta->get('updated'),
        ];
    }
}
