<?php

declare(strict_types=1);

namespace Studstash;

/**
 * The configuration in <data>/config.json (docs/adr/0001-storage.md, "Configuration"). The first
 * start writes every key with its default; STUDSTASH_<SECTION>_<KEY> overrides a single key
 * without being written; the variable names of earlier versions are fallbacks.
 */
final class Config
{
    /** Where the project lives; the one place that names the repository. */
    public const PROJECT_URL = 'https://github.com/PhilippMundhenk/studstash';

    /** Sections, keys and their defaults. The type of a default is the type of the key. */
    public const DEFAULTS = [
        'lego' => ['locale' => 'de-de', 'base_url' => 'https://www.lego.com'],
        'http' => ['timeout' => 30, 'delay_ms' => 1000],
        'sources' => [
            'archive_org' => true,
            'archive_org_base_url' => 'https://archive.org',
            'brickinstructions' => false,
            'brickinstructions_base_url' => 'https://lego.brickinstructions.com',
            // COBI sets (#62, #207): names and pictures from the shop on cobi.com; the manuals (the old catalog on
            // cobibricks.com, the manuals on cobi.eu) are off: COBI offers none online since December 2026
            'cobi' => true,
            'cobi_shop_url' => 'https://cobi.com',
            'cobi_manuals' => false,
            'cobi_base_url' => 'https://cobibricks.com',
            'cobi_manuals_base_url' => 'https://cobi.eu',
            // the status page warns when every lookup of a source in this many days failed (#211); 0 = off
            'warn_days' => 7,
        ],
        'uploads' => ['max_mb' => 100],
        'backfill' => ['enabled' => true, 'delay_ms' => 2000, 'retry_days' => 30],
        // sets without instructions are asked for again (#212): daily for daily_for_days after the first failed
        // lookup, weekly until weekly_for_days, then monthly; at most once a day per set, through the queue
        'recheck' => ['enabled' => true, 'daily_for_days' => 14, 'weekly_for_days' => 90],
        // download queue (#32): autostart off means no worker is started by the app (bin/queue.php runs it)
        'queue' => ['autostart' => true],
        // optional admin PIN for advanced mode (#14); empty: no PIN
        'admin' => ['pin' => ''],
        'log' => ['file' => '/var/log/studstash.log'],
        'web' => ['public_prefix' => '/downloads'],
        // local catalog (#18): refresh_days 0 = download only when asked for in the UI
        'catalog' => [
            'base_url' => 'https://cdn.rebrickable.com/media/downloads',
            'refresh_days' => 0,
            'backfill' => true,
            // #217: the set picture of a set the catalog does not list yet (brand-new sets until the daily
            // download has them) is looked for at <pictures_base_url>/<number>-<variant>.jpg
            'pictures_base_url' => 'https://cdn.rebrickable.com/media/sets',
        ],
        // 3D models (#42): the LDraw parts library (downloaded only when asked for)
        'ldraw' => ['library_url' => 'https://library.ldraw.org/library/updates/complete.zip'],
        // models of official sets from the LDraw OMR (#203, docs/adr/0009): off by default; when on, the set
        // page links to the set's OMR page and explains the import by hand. Studstash never fetches from the OMR
        'omr' => ['enabled' => false],
        // labels for bins and set boxes (#35), off by default: printed through a Labeler
        // (github.com/PhilippMundhenk/labeler) at url, else only as a PDF sheet
        'labeler' => ['enabled' => false, 'url' => '', 'token' => '', 'printer' => ''],
        // BrickLink part numbers (#162): the user's own free Rebrickable API key; empty = off. Never MOC data (#194).
        // A secret: never shown again, logged or exported (Secrets)
        'rebrickable' => ['api_key' => '', 'base_url' => 'https://rebrickable.com'],
        // part suggestions from a minifigure photo (#142, docs/adr/0007): off by default; when on, only
        // the crops the user sends go to Brickognize, one request per delay_ms at most
        'photo_parts' => ['enabled' => false, 'base_url' => 'https://api.brickognize.com', 'timeout' => 20, 'delay_ms' => 1000],
        // Studbench by URL (#197, docs/adr/0008): origins (http://host:port, exact) that may read the parts export and
        // send a MOC parts list; empty = off. studbench_url (#219) is the address the links open (empty = the first origin). The token is a secret that the import needs (env: comma-separated list)
        'integrations' => ['studbench_origins' => [], 'studbench_url' => '', 'studbench_token' => ''],
    ];

    /** Environment names of earlier versions, used when STUDSTASH_<SECTION>_<KEY> is not set. */
    public const LEGACY_ENV = [
        'lego.locale' => 'LEGO_LOCALE',
        'log.file' => 'LEGO_LOG_FILE',
    ];

    /**
     * @param array<string, mixed> $file the content of config.json, unknown keys included
     * @param array<string, array<string, mixed>> $overrides values from the environment
     */
    private function __construct(
        public readonly string $dataDir,
        private array $file,
        private readonly array $overrides,
        public readonly ?string $error,
    ) {
    }

    /** The data folder: STUDSTASH_DATA_DIR, then DOWNLOADS_DIR, then /downloads. */
    public static function dataDir(array $env): string
    {
        foreach (['STUDSTASH_DATA_DIR', 'DOWNLOADS_DIR'] as $name) {
            $value = trim((string) ($env[$name] ?? ''));
            if ($value !== '') {
                return rtrim($value, '/');
            }
        }
        return '/downloads';
    }

    /** @param array<string, string>|null $env defaults to the process environment */
    public static function load(?array $env = null): self
    {
        $env ??= getenv();
        $dataDir = self::dataDir($env);
        $path = "$dataDir/config.json";
        $error = null;
        $file = [];
        if (is_file($path)) {
            $decoded = json_decode((string) @file_get_contents($path), true);
            if (is_array($decoded)) {
                $file = $decoded;
            } else {
                $error = "$path does not parse, using the defaults";
            }
        }
        $overrides = [];
        foreach (self::DEFAULTS as $section => $keys) {
            foreach ($keys as $key => $default) {
                $name = 'STUDSTASH_' . strtoupper("{$section}_$key");
                $value = trim((string) ($env[$name] ?? $env[self::LEGACY_ENV["$section.$key"] ?? ''] ?? ''));
                if ($value !== '') {
                    $overrides[$section][$key] = self::cast($value, $default);
                }
            }
        }
        $config = new self($dataDir, $file, $overrides, $error);
        if ($error === null && is_dir($dataDir) && $config->complete()) {
            $config->save();
        }
        return $config;
    }

    /** The effective value: environment, else config.json (when of the right type), else the default. */
    public function get(string $section, string $key): mixed
    {
        if (!isset(self::DEFAULTS[$section]) || !array_key_exists($key, self::DEFAULTS[$section])) {
            throw new \InvalidArgumentException("unknown setting $section.$key");
        }
        if (isset($this->overrides[$section][$key])) {
            return $this->overrides[$section][$key];
        }
        $default = self::DEFAULTS[$section][$key];
        $value = $this->file[$section][$key] ?? null;
        // a number where text is expected (a PIN written as "pin": 1234) is meant as text
        if (is_string($default) && (is_int($value) || is_float($value))) {
            return (string) $value;
        }
        return $value !== null && get_debug_type($value) === get_debug_type($default) ? $value : $default;
    }

    /** True when the environment sets the key; the UI shows it read-only. */
    public function overridden(string $section, string $key): bool
    {
        return isset($this->overrides[$section][$key]);
    }

    /** Changes a key in config.json; refused for keys the environment overrides. */
    public function set(string $section, string $key, mixed $value): bool
    {
        $default = self::DEFAULTS[$section][$key] ?? null;
        if ($default === null || $this->overridden($section, $key) || get_debug_type($value) !== get_debug_type($default)) {
            return false;
        }
        $this->file[$section][$key] = $value;
        return $this->save();
    }

    /** Writes config.json atomically. */
    public function save(): bool
    {
        $json = json_encode($this->file, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return AtomicFile::write("{$this->dataDir}/config.json", $json . "\n");
    }

    public function legoLocale(): string
    {
        $locale = strtolower((string) $this->get('lego', 'locale'));
        return preg_match('/^[a-z]{2}-[a-z]{2}$/', $locale) ? $locale : self::DEFAULTS['lego']['locale'];
    }

    public function legoBaseUrl(): string
    {
        return $this->baseUrl('lego', 'base_url');
    }

    /** A base URL setting (http or https, no path); the default when the value is not one. */
    public function baseUrl(string $section, string $key): string
    {
        $url = rtrim((string) $this->get($section, $key), '/');
        return preg_match('#^https?://[^/\s]+$#', $url) ? $url : (string) self::DEFAULTS[$section][$key];
    }

    /** Where the catalog's set pictures are (#217): an http(s) address, a path allowed, no trailing slash. */
    public function picturesBaseUrl(): string
    {
        $url = rtrim((string) $this->get('catalog', 'pictures_base_url'), '/');
        return preg_match('#^https?://[^/\s]+(/\S*)?$#', $url) ? $url : (string) self::DEFAULTS['catalog']['pictures_base_url'];
    }

    /** The minimum pause between two requests to one host, in milliseconds. */
    public function httpDelayMs(): int
    {
        return max(0, (int) $this->get('http', 'delay_ms'));
    }

    public function httpTimeout(): int
    {
        $timeout = (int) $this->get('http', 'timeout');
        return $timeout > 0 ? $timeout : self::DEFAULTS['http']['timeout'];
    }

    /** The largest file a person can upload to a set, in bytes. */
    public function uploadMaxBytes(): int
    {
        return max(1, (int) $this->get('uploads', 'max_mb')) * 1048576;
    }

    public function logFile(): string
    {
        return (string) $this->get('log', 'file');
    }

    public function publicPrefix(): string
    {
        return rtrim((string) $this->get('web', 'public_prefix'), '/');
    }

    /** Adds missing keys with their defaults; true when something was added. */
    private function complete(): bool
    {
        $added = false;
        foreach (self::DEFAULTS as $section => $keys) {
            if (!is_array($this->file[$section] ?? null)) {
                $this->file[$section] = [];
            }
            foreach ($keys as $key => $default) {
                if (!array_key_exists($key, $this->file[$section])) {
                    $this->file[$section][$key] = $default;
                    $added = true;
                }
            }
        }
        return $added;
    }

    /** An environment string as the type of the default. */
    private static function cast(string $value, mixed $default): mixed
    {
        return match (true) {
            is_int($default) => (int) $value,
            is_bool($default) => in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true),
            is_array($default) => array_values(array_filter(preg_split('/[\s,]+/', $value) ?: [], fn (string $s): bool => $s !== '')),
            default => $value,
        };
    }
}
