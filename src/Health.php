<?php

declare(strict_types=1);

namespace Studstash;

/**
 * What the status page and the health check show (#36): the version, the data folder and its
 * disk use, the local catalog, the backfills, the last source check that was recorded here, the
 * latest log lines and the sets with problems (an empty or broken folder, no instructions found,
 * a number with several variants). Everything is read from the data folder; nothing is changed
 * here except by repair(), which removes files that are certainly broken so a download can replace them.
 */
final class Health
{
    /** Problem kinds. A set can have more than one. `ignored` is not a problem: a set marked as having no instructions online (#132), listed apart. */
    public const KINDS = ['empty', 'broken', 'no_instructions', 'variant', 'invalid_name', 'ignored'];

    /** Kinds a new download can fix (LEGO sets only, the other brands have no online source). */
    private const REPAIRABLE = ['empty', 'broken', 'no_instructions'];

    private const LEGACY_NUMBER = '/^[0-9]{1,8}$/';

    public function __construct(
        private readonly Library $library,
        private readonly Log $log,
        private readonly string $version,
        private readonly ?Backfill $backfill = null,
        private readonly ?CatalogUpdater $catalog = null,
        private readonly ?Queue $queue = null,
        /** warn when every lookup of a source in this many days failed (#211); 0: never */
        private readonly int $warnDays = 7,
        /** the sets without instructions that are checked again (#212); null: switched off */
        private readonly ?Recheck $recheck = null,
        /** whether COBI's manuals are back (#207); null while they are switched on or COBI is off */
        private readonly ?CobiManualsProbe $cobiProbe = null,
    ) {
    }

    public static function fromConfig(Config $config, Log $log): self
    {
        return new self(
            new Library($config->dataDir, $config->publicPrefix(), $log),
            $log,
            Version::current(),
            Backfill::fromConfig($config, $log),
            CatalogUpdater::fromConfig($config, $log),
            new Queue($config->dataDir, $log),
            (int) $config->get('sources', 'warn_days'),
            $config->get('recheck', 'enabled') === true ? Recheck::fromConfig($config, $log) : null,
            self::cobiProbe($config, $log),
        );
    }

    /** The COBI manuals probe while COBI is on and its manuals are off (#207), else null. */
    public static function cobiProbe(Config $config, Log $log): ?CobiManualsProbe
    {
        return $config->get('sources', 'cobi') === true && $config->get('sources', 'cobi_manuals') !== true ? CobiManualsProbe::fromConfig($config, $log) : null;
    }

    /**
     * The quick answer for monitoring (api.php?action=health): the app runs and its data folder
     * can be written.
     *
     * @return array{ok: bool, version: string, data: string}
     */
    public function ping(): array
    {
        $dir = $this->library->dataDir;
        $data = !is_dir($dir) ? 'missing' : (is_writable($dir) ? 'ok' : 'read-only');
        return ['ok' => $data === 'ok', 'version' => $this->version, 'data' => $data];
    }

    /** Measured figures older than this are measured again in the background when the page opens. */
    public const MEASURE_AGE = 300;

    /**
     * The report of the status page. The slow part (disk use of every set, the problems, what the
     * catalog backfill did; seconds on a real collection, #123) comes from the last measurement in
     * cache/status.json unless $measure is true; null figures when nothing was measured yet.
     *
     * @return array<string, mixed>
     */
    public function report(bool $measure = true): array
    {
        $dir = $this->library->dataDir;
        $slow = $measure ? $this->measure() : $this->measured();
        $free = is_dir($dir) ? @disk_free_space($dir) : false;
        $all = is_dir($dir) ? @disk_total_space($dir) : false;
        $backfill = $this->backfill?->counts() ?? ['counts' => ['done' => 0, 'missing' => 0, 'error' => 0], 'running' => false];
        $catalog = $this->catalog?->status();
        $queue = $this->queue?->status(100000) ?? ['running' => false, 'counts' => ['queued' => 0, 'running' => 0, 'done' => 0, 'failed' => 0], 'jobs' => []];
        return [
            'version' => $this->version,
            'measured' => $slow['measured'] ?? null,
            'run' => $slow['run'] ?? null,
            'data' => [
                'dir' => $dir,
                'status' => $this->ping()['data'],
                'bytes' => $slow['bytes'] ?? null,
                'sets_bytes' => $slow['sets_bytes'] ?? null,
                'catalog_bytes' => $slow['catalog_bytes'] ?? null,
                'free' => $free === false ? null : (int) $free,
                'total' => $all === false ? null : (int) $all,
                'largest' => $slow['largest'] ?? [],
                'sets' => $slow['sets'] ?? null,
            ],
            'catalog' => [
                'available' => $catalog['available'] ?? false,
                'date' => $catalog['downloaded'] ?? null,
                'running' => $catalog['running'] ?? false,
                'last_error' => $catalog['last_error'] ?? null,
                'sets' => $slow['catalog'] ?? null,
            ],
            'backfill' => ['running' => $backfill['running'], 'counts' => $backfill['counts']],
            'queue' => ['running' => $queue['running'], 'counts' => $queue['counts'], 'sets' => array_column($queue['jobs'], 'set')],
            'source_check' => SourceCheckLog::forDataDir($dir)->read(),
            // sources whose every lookup failed lately (#211)
            'source_warnings' => SourceStats::forDataDir($dir)->failing($this->warnDays),
            // the sets without instructions with their last and next check (#212); null when switched off
            'recheck' => $this->recheck?->list(),
            // the last look whether COBI's manuals are back (#207); null when not watched
            'cobi_manuals' => $this->cobiProbe?->state(),
            'log' => $this->logLines(25),
            'problems' => $slow['problems'] ?? null,
        ];
    }

    /**
     * Measures the slow part now and keeps it in cache/status.json (a measurement that is already
     * running is not started twice: then the last one is returned).
     *
     * @return array{measured: string, bytes: int, sets_bytes: int, catalog_bytes: int, largest: list<array{id: string, bytes: int}>, sets: int, catalog: array<string, int>, problems: list<array<string, mixed>>}
     */
    public function measure(): array
    {
        $dir = $this->library->dataDir;
        $lock = Lock::acquire($dir, 'status-measure', false);
        if ($lock === null && ($last = $this->measured()) !== null) {
            return $last;
        }
        try {
            $scan = $this->scan();
            $largest = $scan['sizes'];
            arsort($largest);
            $problems = $scan['problems'];
            foreach ($this->backfill?->status()['ambiguous'] ?? [] as $id) {
                if (!self::has($problems, $id, 'variant')) {
                    $problems[] = ['id' => $id, 'kind' => 'variant', 'detail' => '', 'repairable' => false];
                }
            }
            usort($problems, fn (array $a, array $b): int => array_search($a['kind'], self::KINDS, true) <=> array_search($b['kind'], self::KINDS, true) ?: strnatcmp($a['id'], $b['id']));
            $out = [
                'measured' => gmdate('Y-m-d\TH:i:s\Z'),
                'fingerprint' => $this->fingerprint(),
                // tells two measurements of the same second apart, for the page's script
                'run' => bin2hex(random_bytes(6)),
                'bytes' => is_dir($dir) ? self::treeSize($dir) : 0,
                'sets_bytes' => array_sum($scan['sizes']),
                'catalog_bytes' => self::treeSize("$dir/catalog"),
                'largest' => array_map(fn (string $id, int $bytes): array => ['id' => $id, 'bytes' => $bytes], array_slice(array_keys($largest), 0, 5), array_slice(array_values($largest), 0, 5)),
                'sets' => count($scan['sizes']),
                'catalog' => $scan['catalog'],
                'problems' => $problems,
            ];
            if (is_dir("$dir/cache") || @mkdir("$dir/cache", 0777, true)) {
                AtomicFile::write("$dir/cache/status.json", (string) json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            }
            return $out;
        } finally {
            $lock?->release();
        }
    }

    /** @return ?array<string, mixed> the last measurement, null when there is none */
    public function measured(): ?array
    {
        $data = json_decode((string) @file_get_contents($this->library->dataDir . '/cache/status.json'), true);
        return is_array($data) && is_string($data['measured'] ?? null) && is_array($data['problems'] ?? null) ? $data : null;
    }

    /**
     * Whether the page should have the slow part measured again: none yet, older than MEASURE_AGE,
     * or a set folder changed since (a download, a repair, a deleted set).
     */
    public function stale(?int $now = null): bool
    {
        $measured = $this->measured();
        $at = $measured === null ? false : strtotime((string) $measured['measured']);
        return $at === false || ($now ?? time()) - $at > self::MEASURE_AGE || ($measured['fingerprint'] ?? '') !== $this->fingerprint();
    }

    /** The files of the set folders (every change the app makes writes a new file in one). */
    public function fingerprint(): string
    {
        $data = $this->library->dataDir;
        clearstatcache();
        // the list of folders and their times: a new, changed or removed set shows
        $out = '';
        foreach ([...(glob("$data/sets/*", GLOB_ONLYDIR) ?: []), ...(glob("$data/sets/*/*", GLOB_ONLYDIR) ?: []), ...(glob("$data/[0-9]*", GLOB_ONLYDIR) ?: [])] as $dir) {
            // name, size, inode and time of every file: a change within the same second shows too
            $out .= "$dir\n";
            foreach (@scandir($dir) ?: [] as $file) {
                $st = $file[0] === '.' ? false : @stat("$dir/$file");
                if ($st !== false) {
                    $out .= "$file\t{$st['size']}\t{$st['ino']}\t{$st['mtime']}\n";
                }
            }
        }
        return md5($out);
    }

    /** Whether a measurement is running now. */
    public function measuring(): bool
    {
        $probe = Lock::acquire($this->library->dataDir, 'status-measure', false);
        $probe?->release();
        return $probe === null;
    }

    /** Starts bin/status-measure.php in the background; nothing from a request goes into the command. */
    public static function spawnMeasure(string $dataDir): bool
    {
        $script = escapeshellarg(dirname(__DIR__) . '/bin/status-measure.php');
        exec('php ' . $script . ' ' . escapeshellarg($dataDir) . ' >/dev/null 2>&1 &', $output, $code);
        return $code === 0;
    }

    /** @return list<string> the newest $n log lines, oldest first */
    public function logLines(int $n): array
    {
        $text = trim((string) $this->log->tail(65536));
        return $text === '' ? [] : array_slice(explode("\n", $text), -$n);
    }

    /**
     * Files of a set folder that are certainly broken: empty PDFs and pictures, and PDFs that do not start
     * like a PDF. A download replaces them; nothing else is ever removed.
     *
     * @param list<string> $files names in $dir
     * @return list<string>
     */
    public static function brokenFiles(string $dir, array $files): array
    {
        $broken = [];
        foreach ($files as $file) {
            $path = "$dir/$file";
            if (is_link($path) || $file === 'set.txt') {
                continue;
            }
            if (!preg_match('/\.(pdf|png|jpe?g)$/i', $file)) {
                continue;
            }
            if (@filesize($path) === 0 || (preg_match('/\.pdf$/i', $file) && @file_get_contents($path, false, null, 0, 4) !== '%PDF')) {
                $broken[] = $file;
            }
        }
        return $broken;
    }

    /**
     * Removes the broken files of a set so that a new download replaces them.
     *
     * @return int how many files were removed
     */
    public function removeBroken(SetId $id): int
    {
        $dir = $this->library->dirOf($id);
        if ($dir === null) {
            return 0;
        }
        $lock = Lock::acquire($this->library->dataDir, $id->path());
        $removed = 0;
        foreach (self::brokenFiles($dir, Files::list($dir)) as $file) {
            if (@unlink("$dir/$file")) {
                $removed++;
                $this->log->line($id->id(), "repair: removed the broken file $file");
            }
        }
        $lock?->release();
        return $removed;
    }

    /**
     * One pass over the set folders: sizes, problems and what the catalog backfill did.
     *
     * @return array{sizes: array<string, int>, problems: list<array{id: string, kind: string, detail: string, repairable: bool}>, catalog: array{matched: int, ambiguous: int, unknown: int, pending: int}}
     */
    private function scan(): array
    {
        $out = ['sizes' => [], 'problems' => [], 'catalog' => ['matched' => 0, 'ambiguous' => 0, 'unknown' => 0, 'pending' => 0]];
        $data = $this->library->dataDir;
        $dirs = [];
        foreach (self::entries("$data/sets") as $brand) {
            foreach (self::entries("$data/sets/$brand") as $number) {
                $dirs["$brand/$number"] = "$data/sets/$brand/$number";
            }
        }
        foreach (self::entries($data) as $entry) {
            if (preg_match(self::LEGACY_NUMBER, $entry) && !isset($dirs["lego/$entry"])) {
                $dirs["lego/$entry"] = "$data/$entry";
            }
        }
        foreach ($dirs as $name => $dir) {
            $out['sizes'][$name] = self::treeSize($dir);
            $id = SetId::parse($name);
            if ($id === null) {
                $out['problems'][] = ['id' => $name, 'kind' => 'invalid_name', 'detail' => '', 'repairable' => false];
                continue;
            }
            $lego = $id->brand === 'lego';
            $files = Files::list($dir);
            $meta = $files === [] ? null : $this->library->meta($dir, $id);
            $name = Meta::clean((string) $meta?->get('name'));
            $add = function (string $kind, string $detail = '') use (&$out, $id, $lego, $name): void {
                $out['problems'][] = ['id' => $id->id(), 'name' => $name, 'kind' => $kind, 'detail' => $detail, 'repairable' => $lego && in_array($kind, self::REPAIRABLE, true)];
            };
            if ($files === []) {
                $add('empty');
                continue;
            }
            if ($meta === null) {
                $add('broken', 'set.txt');
                continue;
            }
            $broken = self::brokenFiles($dir, $files);
            $listed = array_values(array_diff($meta->all('instruction'), $files));
            if ($broken !== [] || $listed !== []) {
                $add('broken', implode(', ', array_slice(array_merge($broken, $listed), 0, 3)));
            }
            if ($lego && Files::pdfs($files) === []) {
                $add($meta->has(Library::IGNORED) ? 'ignored' : 'no_instructions');
            }
            if ($lego) {
                $out['catalog'][match (true) {
                    preg_match('/^\S+-[0-9]+$/', (string) $meta->get('catalog')) === 1 => 'matched',
                    str_starts_with((string) $meta->get('catalog'), 'ambiguous') => 'ambiguous',
                    $meta->get('catalog') === 'none' => 'unknown',
                    default => 'pending',
                }]++;
            }
        }
        return $out;
    }

    /** @param list<array{id: string, kind: string, detail: string, repairable: bool}> $problems */
    private static function has(array $problems, string $id, string $kind): bool
    {
        foreach ($problems as $p) {
            if ($p['id'] === $id && $p['kind'] === $kind) {
                return true;
            }
        }
        return false;
    }

    /** The bytes of a folder and everything in it, links not followed. */
    private static function treeSize(string $dir): int
    {
        $total = 0;
        foreach (@scandir($dir) ?: [] as $entry) {
            $path = "$dir/$entry";
            if ($entry === '.' || $entry === '..' || is_link($path)) {
                continue;
            }
            $total += is_dir($path) ? self::treeSize($path) : (int) @filesize($path);
        }
        return $total;
    }

    /** @return list<string> visible sub-folders of $dir */
    private static function entries(string $dir): array
    {
        $out = [];
        foreach (@scandir($dir) ?: [] as $entry) {
            if ($entry[0] !== '.' && $entry !== '@eaDir' && is_dir("$dir/$entry")) {
                $out[] = $entry;
            }
        }
        return $out;
    }
}
