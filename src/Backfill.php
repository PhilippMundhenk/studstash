<?php

declare(strict_types=1);

namespace Studstash;

/**
 * Brings the sets that existed before a feature up to date (#49): missing year and piece count from
 * the catalog, a missing picture or missing instructions through the source chain, and "no
 * instructions found" recorded instead of retried forever. Runs in the background after the start
 * (bin/backfill.php), one set at a time with a pause, resumable through BackfillState.
 *
 * It only ever adds: a name, a sold date, tags, quantity and part corrections of a person are never
 * touched (a name is replaced only while it is the placeholder "Set <number>").
 */
final class Backfill
{
    public function __construct(
        private readonly Library $library,
        private readonly Downloader $downloader,
        private readonly ?VariantCatalog $catalog,
        private readonly Log $log,
        private readonly int $delayMs = 0,
        private readonly int $retryDays = 30,
        /** the download queue (#32): the downloads of the backfill go through it instead of running here */
        private readonly ?Queue $queue = null,
        /** starts the queue worker after jobs were added */
        private readonly ?\Closure $wake = null,
    ) {
    }

    /** The backfill of the data folder in the configuration, with the sources and the catalog of the app. */
    public static function fromConfig(Config $config, Log $log): self
    {
        $library = new Library($config->dataDir, $config->publicPrefix(), $log);
        $http = new HttpClient($config->httpTimeout(), delayMs: $config->httpDelayMs());
        $catalog = new RebrickableSets($config->dataDir . '/catalog/rebrickable/sets.csv');
        $chain = SourceChain::fromConfig($config, $http, $log) ?? new SourceChain([], $log);
        return new self(
            $library,
            new Downloader($library, $chain, $http, $log, $catalog, $config->legoLocale(), $config->picturesBaseUrl()),
            $catalog,
            $log,
            max(0, (int) $config->get('backfill', 'delay_ms')),
            max(1, (int) $config->get('backfill', 'retry_days')),
            new Queue($config->dataDir, $log),
            $config->get('queue', 'autostart') === true ? fn (): bool => Queue::spawnWorker($config->dataDir) : null,
        );
    }

    private int $queued = 0;

    private function state(): BackfillState
    {
        return new BackfillState($this->library->dataDir . '/backfill.tsv');
    }

    /**
     * Checks every set that is due, at most $limit of them (0 = all).
     *
     * @return array{running: bool, checked: int, changed: int, skipped: int}
     */
    public function run(int $limit = 0): array
    {
        $result = ['running' => false, 'checked' => 0, 'changed' => 0, 'skipped' => 0];
        $data = $this->library->dataDir;
        $lockDir = "$data/locks";
        if (!is_dir($data) || (!is_dir($lockDir) && !@mkdir($lockDir, 0777, true) && !is_dir($lockDir))) {
            $this->log->line('backfill', "ERROR: cannot use the data folder '$data'");
            return $result;
        }
        $handle = fopen("$lockDir/backfill.lock", 'c');
        if ($handle === false || !flock($handle, LOCK_EX | LOCK_NB)) {
            $this->log->line('backfill', 'already running, nothing to do');
            return ['running' => true] + $result;
        }
        $state = $this->state();
        $rows = $state->read();
        $this->queued = 0;
        $this->log->line('backfill', 'started');
        foreach ($this->library->list() as $set) {
            $id = SetId::parse($set['id']);
            // every set, also the ones that are up to date: the pictures of sets from before #124 get small copies
            if ($id !== null) {
                $this->thumbnails($id);
            }
            if ($id === null || !$this->due($rows[$id->id()] ?? null)) {
                $result['skipped']++;
                continue;
            }
            if ($limit > 0 && $result['checked'] >= $limit) {
                break;
            }
            $result['checked']++;
            if ($result['checked'] > 1 && $this->delayMs > 0) {
                usleep($this->delayMs * 1000);
            }
            $row = $this->backfillSet($id, $rows[$id->id()] ?? null);
            $result['changed'] += $row['changed'] ? 1 : 0;
            unset($row['changed']);
            // the queue worker writes rows too: add to what is on disk now
            $rows = $state->read();
            $rows[$id->id()] = $row;
            $state->write($rows);
        }
        if ($this->queued > 0 && $this->wake !== null) {
            ($this->wake)();
        }
        $this->log->line('backfill', "finished — {$result['checked']} checked, {$result['changed']} changed, {$result['skipped']} up to date");
        flock($handle, LOCK_UN);
        fclose($handle);
        return $result;
    }

    /**
     * What a person can look at: the counts of the state file and the numbers the catalog knows
     * under several variants, which only the person can decide (#16).
     *
     * @return array{counts: array{done: int, missing: int, error: int}, ambiguous: list<string>, running: bool}
     */
    public function status(): array
    {
        $ambiguous = [];
        foreach ($this->library->list() as $set) {
            $id = SetId::parse($set['id']);
            if ($id !== null && $id->brand === 'lego' && $id->variant() === null && count($this->catalog?->variants($id->baseNumber()) ?? []) > 1) {
                $ambiguous[] = $id->id();
            }
        }
        $quick = $this->counts();
        return ['counts' => $quick['counts'], 'ambiguous' => $ambiguous, 'running' => $quick['running']];
    }

    /**
     * The quick part of status(), without the sets with several variants (which reads every set).
     *
     * @return array{counts: array<string, int>, running: bool}
     */
    public function counts(): array
    {
        $handle = @fopen($this->library->dataDir . '/locks/backfill.lock', 'c');
        $running = $handle !== false && !flock($handle, LOCK_EX | LOCK_NB);
        if ($handle !== false) {
            fclose($handle);
        }
        return ['counts' => $this->state()->counts(), 'running' => $running];
    }

    /** Small copies of the pictures of a set that has none yet (#124); never fails the backfill. */
    private function thumbnails(SetId $id): void
    {
        $dir = $this->library->dirOf($id);
        if ($dir === null) {
            return;
        }
        try {
            $made = Thumbnails::forSet($dir, $this->library->meta($dir, $id), $id->baseNumber());
            if ($made > 0) {
                $this->log->line($id->id(), "backfill: $made thumbnails made");
            }
        } catch (\Throwable $e) {
            $this->log->line($id->id(), 'backfill: thumbnails failed: ' . $e->getMessage());
        }
    }

    /** @param ?array{status: string, date: string, attempts: int, note: string} $row */
    private function due(?array $row): bool
    {
        if ($row === null || $row['status'] === 'error') {
            return true;
        }
        if ($row['status'] === 'queued') {
            // the worker writes the outcome; a day without one means the job was lost
            return $this->daysSince($row['date']) >= 1;
        }
        return $row['status'] === 'missing' && $this->daysSince($row['date']) >= $this->retryDays;
    }

    private function daysSince(string $date): int
    {
        $time = strtotime($date . ' UTC');
        return $time === false ? PHP_INT_MAX : intdiv(time() - $time, 86400);
    }

    /**
     * @param ?array{status: string, date: string, attempts: int, note: string} $prior
     * @return array{status: string, date: string, attempts: int, note: string, changed: bool}
     */
    private function backfillSet(SetId $id, ?array $prior): array
    {
        $scope = $id->id();
        $today = gmdate('Y-m-d');
        $changed = $this->fillMetadata($id);
        $row = fn (string $status, string $note, int $attempts = 0): array => ['status' => $status, 'date' => $today, 'attempts' => $attempts, 'note' => $note, 'changed' => $changed];
        if ($id->brand !== 'lego') {
            return $row('done', 'no online source for this brand');
        }
        $dir = $this->library->dirOf($id) ?? $this->library->dataDir . '/' . $id->path();
        $meta = $this->library->meta($dir, $id) ?? Meta::parse('');
        $info = $this->library->info($dir, $id) ?? ['instructions' => [], 'image' => null];
        $noPdfs = $info['instructions'] === [];
        if ($noPdfs && $meta->has(Library::IGNORED)) {
            // #132: marked by hand as having no instructions online, so no source is asked again
            return $row('done', 'marked as having no instructions online');
        }
        $missingSince = $meta->get('instructions_missing');
        if ($noPdfs && $prior === null && $missingSince !== null && $this->daysSince($missingSince) < $this->retryDays) {
            return ['status' => 'missing', 'date' => $missingSince, 'attempts' => 0, 'note' => 'no instructions found earlier', 'changed' => $changed];
        }
        if (!$noPdfs && $info['image'] !== null) {
            return $row('done', 'complete');
        }
        if ($this->queue !== null) {
            $job = $this->queue->enqueue($id->id(), 'backfill');
            if ($job['ok']) {
                $this->queued++;
                $this->log->line($scope, 'backfill: ' . ($noPdfs ? 'no instructions' : 'no picture') . ', queued for the sources');
                return ['status' => 'queued', 'date' => $today, 'attempts' => $prior['attempts'] ?? 0, 'note' => 'queued', 'changed' => $changed];
            }
        }
        $this->log->line($scope, 'backfill: ' . ($noPdfs ? 'no instructions' : 'no picture') . ', asking the sources');
        $r = $this->downloader->download($id);
        return $this->outcome($id, $prior, $r, $noPdfs, $changed, $today);
    }

    /**
     * What the queue worker found out for a set of the backfill: writes the row the backfill itself
     * would have written after downloading.
     *
     * @param array{ok: bool, error: ?string, downloaded: int, failed: int, no_instructions: bool, source: ?string} $r
     */
    public function recordDownload(SetId $id, array $r): void
    {
        $state = $this->state();
        $rows = $state->read();
        $dir = $this->library->dirOf($id);
        $noPdfs = $dir === null || Files::pdfs(Files::list($dir)) === [];
        $row = $this->outcome($id, $rows[$id->id()] ?? null, $r, $noPdfs, false, gmdate('Y-m-d'));
        unset($row['changed']);
        $rows[$id->id()] = $row;
        $state->write($rows);
    }

    /**
     * @param ?array{status: string, date: string, attempts: int, note: string} $prior
     * @param array{ok: bool, error: ?string, downloaded: int, failed: int, no_instructions: bool, source: ?string} $r
     * @return array{status: string, date: string, attempts: int, note: string, changed: bool}
     */
    private function outcome(SetId $id, ?array $prior, array $r, bool $noPdfs, bool $changed, string $today): array
    {
        $scope = $id->id();
        $row = fn (string $status, string $note, int $attempts = 0): array => ['status' => $status, 'date' => $today, 'attempts' => $attempts, 'note' => $note, 'changed' => $changed];
        if ($r['ok']) {
            $this->log->line($scope, 'backfill: ' . ($r['no_instructions'] ? 'still no instructions found' : "completed from {$r['source']}"));
            return ['status' => $r['no_instructions'] ? 'missing' : 'done', 'date' => $today, 'attempts' => 0, 'note' => (string) $r['source'], 'changed' => true];
        }
        $attempts = ($prior['attempts'] ?? 0) + 1;
        $this->log->line($scope, "backfill: attempt $attempts failed: {$r['error']}");
        if ($attempts < BackfillState::MAX_ATTEMPTS) {
            return $row('error', (string) $r['error'], $attempts);
        }
        // give up for now: remember it on the set, like a download that found nothing
        $changed = ($noPdfs && $this->markMissing($id, $today)) || $changed;
        return ['status' => $noPdfs ? 'missing' : 'done', 'date' => $today, 'attempts' => $attempts, 'note' => 'gave up: ' . $r['error'], 'changed' => $changed];
    }

    /** Fills in what the catalog knows and the set lacks; true when set.txt changed. */
    private function fillMetadata(SetId $id): bool
    {
        $dir = $this->library->dirOf($id);
        $meta = $dir === null ? null : $this->library->meta($dir, $id);
        if ($dir === null || $meta === null) {
            return false;
        }
        $before = $meta->toString();
        foreach (['id' => $id->id(), 'brand' => $id->brand, 'number' => $id->number] as $key => $value) {
            if (!$meta->has($key)) {
                $meta->set($key, $value);
            }
        }
        $known = $id->brand === 'lego' ? $this->catalog?->find($id) : null;
        if ($known !== null) {
            if (in_array($meta->get('name'), [null, '', "Set {$id->number}"], true)) {
                $meta->set('name', $known->name);
            }
            foreach (['year' => $known->year, 'pieces' => $known->pieces] as $key => $value) {
                if ($value !== null && !$meta->has($key)) {
                    $meta->set($key, (string) $value);
                }
            }
        }
        if ($meta->toString() === $before) {
            return false;
        }
        $lock = Lock::acquire($this->library->dataDir, $id->path());
        $ok = $this->library->save($dir, $meta);
        $lock?->release();
        $this->log->line($id->id(), $ok ? 'backfill: filled in the missing details' : 'backfill: ERROR could not write set.txt');
        return $ok;
    }

    private function markMissing(SetId $id, string $today): bool
    {
        $dir = $this->library->dirOf($id);
        $meta = $dir === null ? null : $this->library->meta($dir, $id);
        if ($dir === null || $meta === null) {
            return false;
        }
        $meta->set('instructions_missing', $today);
        $lock = Lock::acquire($this->library->dataDir, $id->path());
        $ok = $this->library->save($dir, $meta);
        $lock?->release();
        return $ok;
    }
}
