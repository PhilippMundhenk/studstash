<?php

declare(strict_types=1);

namespace Studstash;

/**
 * Asks the sources again for sets that have no instructions yet (#212): new sets often get their
 * PDFs weeks after release, and a source that was broken for a while (#211) leaves sets without
 * instructions. Per set, with back-off from the first failed lookup ("since"): daily for
 * recheck.daily_for_days, then weekly until recheck.weekly_for_days, then monthly; never more than
 * once a day. The checks go through the download queue, one set at a time, so the sources' pauses
 * apply. When a source works again (a lookup that found instructions after several sets found
 * none, or a green source check), every set without instructions that the source can serve is
 * checked at once. Sets marked by hand as having no instructions online (#132) are skipped.
 *
 * State, plain text in the data folder:
 *   recheck.tsv  one row per set without instructions: id, since, last check, next check, checks
 *   recheck.txt  key: value, the one-time migration and the last recovery handled per source
 */
final class Recheck
{
    /** Brands with an online source, and the sources that serve them. */
    public const SOURCES = [
        'lego' => ['lego.com', 'archive.org', 'brickinstructions.com'],
        'cobi' => ['cobi.eu'],
    ];

    /** lego.com changed its page around this day; sets marked missing since are checked once (#211, #212). */
    public const PAGE_CHANGE = '2026-12-01';

    /** The key in recheck.txt that says the migration of #212 ran. */
    public const MIGRATED = 'migrated_lego_page_change';

    /** The most scheduled checks one run queues; the rest follow in the next runs. */
    public const MAX_PER_RUN = 50;

    private const HEADER = "id\tsince\tlast\tnext\tchecks";

    public function __construct(
        private readonly Library $library,
        private readonly Log $log,
        private readonly ?Queue $queue = null,
        /** starts the queue worker after jobs were added */
        private readonly ?\Closure $wake = null,
        private readonly bool $enabled = true,
        private readonly int $dailyForDays = 14,
        private readonly int $weeklyForDays = 90,
    ) {
    }

    public static function fromConfig(Config $config, Log $log): self
    {
        return new self(
            new Library($config->dataDir, $config->publicPrefix(), $log),
            $log,
            new Queue($config->dataDir, $log),
            $config->get('queue', 'autostart') === true ? fn (): bool => Queue::spawnWorker($config->dataDir) : null,
            (bool) $config->get('recheck', 'enabled'),
            max(1, (int) $config->get('recheck', 'daily_for_days')),
            max(1, (int) $config->get('recheck', 'weekly_for_days')),
        );
    }

    /** Days between two checks of a set that has been without instructions for $age days. */
    public function interval(int $age): int
    {
        return match (true) {
            $age < $this->dailyForDays => 1,
            $age < max($this->dailyForDays, $this->weeklyForDays) => 7,
            default => 30,
        };
    }

    /** The day of the next check after one on $last of a set without instructions since $since (Y-m-d). */
    public function next(string $since, string $last): string
    {
        $age = intdiv(self::day($last) - self::day($since), 86400);
        return gmdate('Y-m-d', self::day($last) + $this->interval(max(0, $age)) * 86400);
    }

    /**
     * Queues the sets that are due, the one-time migration and the sets of a source that works
     * again; keeps recheck.tsv to the sets that still have no instructions.
     *
     * @return array{enabled: bool, sets: int, queued: int, migrated: int, recovered: list<string>}
     */
    public function run(?int $now = null): array
    {
        $now ??= time();
        $result = ['enabled' => $this->enabled, 'sets' => 0, 'queued' => 0, 'migrated' => 0, 'recovered' => []];
        if (!$this->enabled || !is_dir($this->library->dataDir)) {
            return $result;
        }
        $today = gmdate('Y-m-d', $now);
        $rows = $this->read();
        $missing = $this->missing();
        $result['sets'] = count($missing);
        $state = $this->stateMeta();
        $why = [];
        if (!$state->has(self::MIGRATED)) {
            foreach ($missing as $id => $set) {
                if ($set['brand'] === 'lego' && $set['missing_since'] >= self::PAGE_CHANGE) {
                    $why[$id] = 'the lego.com page changed in December 2026';
                    $result['migrated']++;
                }
            }
            $state->set(self::MIGRATED, $today);
            $this->log->line('recheck', "migration: {$result['migrated']} LEGO sets without instructions since " . self::PAGE_CHANGE . ' are checked again');
        }
        foreach ($this->recovered($state, $now) as $source) {
            $result['recovered'][] = $source;
            $count = 0;
            foreach ($missing as $id => $set) {
                if (in_array($source, self::SOURCES[$set['brand']], true)) {
                    $why[$id] ??= "$source works again";
                    $count++;
                }
            }
            $this->log->line('recheck', "$source works again: $count sets without instructions are checked again");
        }
        $scheduled = 0;
        foreach ($missing as $id => $set) {
            $rows[$id] ??= ['since' => $set['missing_since'], 'last' => $set['missing_since'], 'next' => $this->next($set['missing_since'], $set['missing_since']), 'checks' => 0];
            if (!isset($why[$id]) && $rows[$id]['next'] <= $today && $rows[$id]['last'] < $today && $scheduled < self::MAX_PER_RUN) {
                $why[$id] = 'scheduled';
                $scheduled++;
            }
        }
        foreach ($why as $id => $reason) {
            if ($this->enqueue((string) $id, $reason)) {
                $rows[$id] = ['since' => $rows[$id]['since'], 'last' => $today, 'next' => $this->next($rows[$id]['since'], $today), 'checks' => $rows[$id]['checks'] + 1];
                $result['queued']++;
            }
        }
        // sets that got their instructions or were marked by hand leave the list
        $this->write(array_intersect_key($rows, $missing));
        AtomicFile::write($this->stateFile(), $state->toString());
        if ($result['queued'] > 0 && $this->wake !== null) {
            ($this->wake)();
        }
        return $result;
    }

    /**
     * Checks one set now (the button "Check again now"): queued for the sources, also when its next
     * check is later.
     *
     * @return array{ok: bool, error: ?string}
     */
    public function checkNow(string $raw, ?int $now = null): array
    {
        $id = SetId::parse($raw);
        $dir = $id === null ? null : $this->library->dirOf($id);
        if ($id === null || $dir === null) {
            return ['ok' => false, 'error' => 'Set not found: ' . trim($raw)];
        }
        if (!isset(self::SOURCES[$id->brand])) {
            return ['ok' => false, 'error' => 'This brand has no online source'];
        }
        if (!$this->enqueue($id->id(), 'asked for')) {
            return ['ok' => false, 'error' => 'Could not add the set to the download queue'];
        }
        $today = gmdate('Y-m-d', $now ?? time());
        $rows = $this->read();
        $since = $rows[$id->id()]['since'] ?? $today;
        $rows[$id->id()] = ['since' => $since, 'last' => $today, 'next' => $this->next($since, $today), 'checks' => ($rows[$id->id()]['checks'] ?? 0) + 1];
        $this->write($rows);
        if ($this->wake !== null) {
            ($this->wake)();
        }
        return ['ok' => true, 'error' => null];
    }

    /**
     * The sets without instructions as the last run saw them, for the status page: id, name, the
     * first failed lookup, the last and the next check. Reads recheck.tsv and the set.txt of
     * these sets only.
     *
     * @return list<array{id: string, name: string, since: string, last: string, next: string, checks: int}>
     */
    public function list(): array
    {
        $out = [];
        foreach ($this->read() as $id => $row) {
            $set = SetId::parse($id);
            $dir = $set === null ? null : $this->library->dirOf($set);
            $meta = $dir === null || $set === null ? null : $this->library->meta($dir, $set);
            if ($meta === null || $meta->has(Library::IGNORED) || !$meta->has('instructions_missing')) {
                continue;
            }
            $out[] = ['id' => $id, 'name' => (string) ($meta->get('name') ?? '')] + $row;
        }
        usort($out, fn (array $a, array $b): int => [$a['next'], $a['id']] <=> [$b['next'], $b['id']]);
        return $out;
    }

    /** @return array<string, array{since: string, last: string, next: string, checks: int}> */
    public function read(): array
    {
        $rows = [];
        foreach (@file($this->file(), FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $cols = explode("\t", $line);
            if (count($cols) === 5 && SetId::parse($cols[0]) !== null && self::isDay($cols[1]) && self::isDay($cols[2]) && self::isDay($cols[3]) && ctype_digit($cols[4])) {
                $rows[$cols[0]] = ['since' => $cols[1], 'last' => $cols[2], 'next' => $cols[3], 'checks' => (int) $cols[4]];
            }
        }
        return $rows;
    }

    /** @param array<string, array{since: string, last: string, next: string, checks: int}> $rows */
    private function write(array $rows): bool
    {
        ksort($rows);
        $text = self::HEADER . "\n";
        foreach ($rows as $id => $row) {
            $text .= "$id\t{$row['since']}\t{$row['last']}\t{$row['next']}\t{$row['checks']}\n";
        }
        return AtomicFile::write($this->file(), $text);
    }

    private function enqueue(string $id, string $reason): bool
    {
        $job = $this->queue?->enqueue($id, 'recheck');
        if ($job === null || !$job['ok']) {
            $this->log->line($id, 'recheck: could not be queued: ' . ($job['error'] ?? 'no queue'));
            return false;
        }
        $this->log->line($id, "recheck: asking the sources again ($reason)");
        return true;
    }

    /**
     * The sets without instructions that a source could still bring: an online source for the
     * brand, no PDF, not marked by hand.
     *
     * @return array<string, array{brand: string, missing_since: string}>
     */
    private function missing(): array
    {
        $out = [];
        foreach ($this->library->list() as $set) {
            $id = SetId::parse($set['id']);
            if ($id === null || !isset(self::SOURCES[$id->brand]) || !$set['no_instructions'] || $set['ignored'] || $set['instructions'] !== []) {
                continue;
            }
            $dir = $this->library->dirOf($id);
            $date = $dir === null ? null : $this->library->meta($dir, $id)?->get('instructions_missing');
            $since = preg_match('/\d{4}-\d{2}-\d{2}/', (string) $date, $m) ? $m[0] : (string) ($set['added'] ?? gmdate('Y-m-d'));
            $out[$id->id()] = ['brand' => $id->brand, 'missing_since' => self::isDay($since) ? $since : gmdate('Y-m-d')];
        }
        return $out;
    }

    /**
     * The sources that work again since the last run: their newest success (a lookup that found
     * instructions, or every reference green in the recorded source check) came after at least
     * SourceStats::MIN_SETS different sets found nothing since the success before. Marks them as
     * handled in $state.
     *
     * @return list<string>
     */
    private function recovered(Meta $state, int $now): array
    {
        $events = [];
        foreach (SourceStats::forDataDir($this->library->dataDir)->read() as $r) {
            $events[$r['source']][] = [$r['time'], $r['result'] === 'ok', $r['set']];
        }
        $check = SourceCheckLog::forDataDir($this->library->dataDir)->read();
        $time = $check === null ? false : strtotime($check['checked']);
        if ($check !== null && $time !== false) {
            $green = [];
            foreach ($check['results'] as $r) {
                $green[$r['source']] = ($green[$r['source']] ?? true) && $r['ok'];
            }
            foreach ($green as $source => $ok) {
                if ($ok) {
                    $events[$source][] = [$time, true, ''];
                }
            }
        }
        $out = [];
        foreach ($events as $source => $list) {
            usort($list, fn (array $a, array $b): int => $a[0] <=> $b[0]);
            $key = 'handled_' . preg_replace('/[^a-z]+/', '_', strtolower((string) $source));
            $handled = (int) strtotime((string) ($state->get($key) ?? '1970-01-01T00:00:00Z'));
            $failed = [];
            $recoveredAt = null;
            foreach ($list as [$at, $ok, $set]) {
                if (!$ok) {
                    $failed[$set] = true;
                    continue;
                }
                if (count($failed) >= SourceStats::MIN_SETS && $at > $handled && $at <= $now) {
                    $recoveredAt = $at;
                }
                $failed = [];
            }
            if ($recoveredAt !== null) {
                $state->set($key, gmdate('Y-m-d\TH:i:s\Z', $recoveredAt));
                $out[] = (string) $source;
            }
        }
        sort($out);
        return $out;
    }

    private function stateMeta(): Meta
    {
        return Meta::parse((string) @file_get_contents($this->stateFile()));
    }

    private function file(): string
    {
        return $this->library->dataDir . '/recheck.tsv';
    }

    private function stateFile(): string
    {
        return $this->library->dataDir . '/recheck.txt';
    }

    private static function isDay(string $s): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) === 1 && strtotime("$s UTC") !== false;
    }

    private static function day(string $s): int
    {
        return (int) strtotime("$s UTC");
    }
}
