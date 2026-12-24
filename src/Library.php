<?php

declare(strict_types=1);

namespace Studstash;

/** The sets in the data folder (docs/adr/0001-storage.md): listing and the changes the UI makes. */
final class Library
{
    public const FORMAT = '1';

    /** set.txt key of a set marked as having no instructions online (#132). */
    public const IGNORED = 'instructions_ignored';

    /** How long a set shows "New instructions" after they arrived (#212). */
    public const NEW_DAYS = 30;

    /** $date (Y-m-d) when it is at most NEW_DAYS old, else null. */
    public static function recent(?string $date, ?int $now = null): ?string
    {
        $time = $date !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? strtotime("$date UTC") : false;
        return $time !== false && ($now ?? time()) - $time <= self::NEW_DAYS * 86400 ? $date : null;
    }
    private const LEGACY_NUMBER = '/^[0-9]{1,8}$/';

    private Brands $brands;

    public function __construct(
        public readonly string $dataDir,
        private readonly string $publicPrefix = '/downloads',
        private readonly ?Log $log = null,
    ) {
        $this->brands = new Brands($dataDir);
    }

    /** @return list<array<string, mixed>> every set, sorted by brand and number */
    public function list(): array
    {
        $sets = [];
        foreach ($this->entries($this->dataDir . '/sets') as $brand) {
            foreach ($this->entries($this->dataDir . "/sets/$brand") as $number) {
                $id = SetId::parse("$brand/$number");
                $info = $id === null ? null : $this->info($this->dataDir . '/' . $id->path(), $id);
                if ($info !== null) {
                    $sets[$info['id']] = $info;
                }
            }
        }
        foreach ($this->entries($this->dataDir) as $entry) {
            $id = preg_match(self::LEGACY_NUMBER, $entry) ? SetId::parse($entry) : null;
            if ($id === null) {
                continue;
            }
            if (isset($sets[$id->id()])) {
                $this->log?->line('library', "$entry: also in sets/lego/$entry, showing that one");
                continue;
            }
            $info = $this->info($this->dataDir . '/' . $entry, $id);
            if ($info !== null) {
                $sets[$info['id']] = $info;
            }
        }
        $sets = array_values($sets);
        // by set number, whatever the brand (#151)
        return SetOrder::sort($sets);
    }

    /** The folder of a set: sets/<brand>/<number>, else a folder of an earlier version. */
    public function dirOf(SetId $id): ?string
    {
        $dir = $this->dataDir . '/' . $id->path();
        if (is_dir($dir)) {
            return $dir;
        }
        $legacy = $this->dataDir . '/' . $id->number;
        return $id->brand === 'lego' && preg_match(self::LEGACY_NUMBER, $id->number) && is_dir($legacy) ? $legacy : null;
    }

    /** set.txt, or what a folder of an earlier version stands for. */
    public function meta(string $dir, SetId $id): ?Meta
    {
        $meta = Meta::read($dir . '/set.txt');
        if ($meta !== null) {
            return $meta;
        }
        return $id->brand === 'lego' ? Legacy::meta($dir, $id->number, Files::list($dir)) : null;
    }

    /** The URL a set folder is served under (no trailing slash). */
    public function publicUrl(string $dir): string
    {
        $relative = substr($dir, strlen($this->dataDir) + 1);
        return $this->publicPrefix . '/' . implode('/', array_map('rawurlencode', explode('/', $relative)));
    }

    /** @return array<string, mixed>|null what the page shows of one set */
    public function info(string $dir, SetId $id): ?array
    {
        $meta = $this->meta($dir, $id);
        if ($meta === null) {
            return null;
        }
        $files = Files::list($dir);
        $image = $meta->get('image');
        if ($image === null || !in_array($image, $files, true)) {
            $image = Files::mainImage($files, $id->baseNumber());
        }
        $listed = array_values(array_filter($meta->all('instruction'), fn (string $f): bool => in_array($f, $files, true)));
        $relative = substr($dir, strlen($this->dataDir) + 1);
        $base = $this->publicUrl($dir);
        $thumb = $image === null ? null : Thumbnails::urls($dir, $base, $image, Thumbnails::PICTURE);
        $sold = $meta->get('sold');
        return [
            'id' => $id->id(),
            'brand' => $id->brand,
            'brand_name' => $this->brands->name($id->brand) ?? $id->brand,
            'number' => $id->number,
            'title' => ($meta->get('name') ?? '') !== '' ? (string) $meta->get('name') : "Set {$id->number}",
            'image' => $image === null ? null : $base . '/' . rawurlencode($image),
            // the small copy for the card (src, srcset), or null: then the card uses the original (#124)
            'image_thumb' => $thumb,
            'instructions' => array_map(function (string $pdf) use ($files, $base, $dir, $meta): array {
                $thumb = Files::thumb($files, $pdf);
                return [
                    'pdf' => $base . '/' . rawurlencode($pdf),
                    // an extra booklet of additional information (#211)
                    'extra' => in_array($pdf, $meta->all('extra_booklet'), true),
                    'thumb' => $thumb === null ? null : $base . '/' . rawurlencode($thumb),
                    'thumb_small' => $thumb === null ? null : Thumbnails::urls($dir, $base, $thumb, Thumbnails::COVER),
                ];
            }, $listed ?: Files::pdfs($files)),
            // for the sort choice (#151); null when unknown
            'year' => ctype_digit((string) $meta->get('year')) ? (int) $meta->get('year') : null,
            'pieces' => ctype_digit((string) $meta->get('pieces')) ? (int) $meta->get('pieces') : null,
            'theme' => ($meta->get('theme') ?? '') !== '' ? (string) $meta->get('theme') : null,
            'added' => ($meta->get('added') ?? '') !== '' ? (string) $meta->get('added') : null,
            'quantity' => max(1, (int) ($meta->get('quantity') ?? '1')),
            'sold' => $sold !== null,
            'sold_on' => $sold !== null && preg_match('/\d{4}-\d{2}-\d{2}/', $sold, $m) ? $m[0] : null,
            'legacy' => !str_starts_with($relative, 'sets/'),
            'links' => Links::for($id),
            'source' => $meta->get('source'),
            'no_instructions' => $meta->has('instructions_missing'),
            // #212: the day instructions arrived for a set that had none, while it is recent (NEW_DAYS)
            'new_instructions' => self::recent($meta->get('instructions_arrived')),
            // #132: marked by hand as having no instructions online; not retried, not listed as a problem
            'ignored' => $meta->has(self::IGNORED),
            'tags' => Tags::ofMeta($meta),
            // pieces marked missing or lost (#26), for the "incomplete" badge on the card (#105)
            'missing' => MissingParts::count($dir),
            'where_to_look' => $meta->has('instructions_missing') ? Links::whereToLook($id) : [],
        ];
    }

    /** @return array{ok: bool, error: ?string, name: ?string} */
    public function rename(string $rawId, string $name): array
    {
        $clean = Meta::clean($name);
        if ($clean === '') {
            return ['ok' => false, 'error' => 'Name cannot be empty', 'name' => null];
        }
        $clean = mb_substr($clean, 0, 200);
        $error = $this->change($rawId, fn (Meta $meta) => $meta->set('name', $clean));
        return ['ok' => $error === null, 'error' => $error, 'name' => $error === null ? $clean : null];
    }

    /** The most copies of one set that can be recorded. */
    public const MAX_QUANTITY = 999;

    /**
     * How many copies of a set are owned (#29); 1 removes the key, as 1 is what a missing key means.
     *
     * @return array{ok: bool, error: ?string, quantity: ?int}
     */
    public function setQuantity(string $rawId, string $quantity): array
    {
        $quantity = trim($quantity);
        if (!preg_match('/^[0-9]{1,3}$/', $quantity) || (int) $quantity < 1) {
            return ['ok' => false, 'error' => 'Quantity must be a whole number from 1 to ' . self::MAX_QUANTITY, 'quantity' => null];
        }
        $n = (int) $quantity;
        $error = $this->change($rawId, fn (Meta $meta) => $meta->set('quantity', $n === 1 ? null : (string) $n));
        return ['ok' => $error === null, 'error' => $error, 'quantity' => $error === null ? $n : null];
    }

    /**
     * Marks a set as sold on today's date, or not sold. Marking again keeps the first date.
     *
     * @return array{ok: bool, error: ?string, sold: bool, sold_on: ?string}
     */
    public function setSold(string $rawId, bool $sold): array
    {
        $date = null;
        $error = $this->change($rawId, function (Meta $meta) use ($sold, &$date): void {
            $current = $meta->get('sold');
            if (!$sold) {
                $meta->set('sold', null);
            } elseif ($current !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $current)) {
                $date = $current;
            } else {
                $date = date('Y-m-d');
                $meta->set('sold', $date);
            }
        });
        return ['ok' => $error === null, 'error' => $error, 'sold' => $error === null && $sold, 'sold_on' => $error === null ? $date : null];
    }

    /** Deletes a set's folder. A set that does not exist is gone already. @return array{ok: bool, error: ?string} */
    public function remove(string $rawId): array
    {
        $id = SetId::parse($rawId);
        if ($id === null) {
            return ['ok' => false, 'error' => 'Invalid set id: ' . trim($rawId)];
        }
        if (!is_dir($this->dataDir)) {
            return ['ok' => false, 'error' => 'Data folder does not exist'];
        }
        $dir = $this->dirOf($id);
        if ($dir === null) {
            return ['ok' => true, 'error' => null];
        }
        $lock = Lock::acquire($this->dataDir, $id->path());
        $ok = Files::removeTree($dir);
        $lock?->release();
        return $ok ? ['ok' => true, 'error' => null] : ['ok' => false, 'error' => 'Could not delete all files of the set'];
    }

    /** Writes set.txt atomically. */
    public function save(string $dir, Meta $meta): bool
    {
        $ok = AtomicFile::write($dir . '/set.txt', $meta->toString());
        // small copies of the pictures for the cards (#124); a failure here never fails the save
        if ($ok) {
            try {
                Thumbnails::forSet($dir, $meta, SetId::parse((string) $meta->get('id'))?->baseNumber() ?? (string) $meta->get('number'));
            } catch (\Throwable $e) {
                $this->log?->line('library', "thumbnails of $dir: " . $e->getMessage());
            }
        }
        return $ok;
    }

    /** Writes studstash.txt with the storage format version when it is missing. */
    public function ensureFormat(): bool
    {
        $file = $this->dataDir . '/studstash.txt';
        return is_file($file) || AtomicFile::write($file, "# Studstash data folder, see docs/adr/0001-storage.md\nformat: " . self::FORMAT . "\n");
    }

    /**
     * Why the list is empty: kind ok, missing, unreadable, empty or no-sets.
     *
     * @return array{kind: string, detail: string}
     */
    public function diagnose(): array
    {
        $dir = $this->dataDir;
        if (!is_dir($dir)) {
            return ['kind' => 'missing', 'detail' => "$dir does not exist inside the container"];
        }
        $entries = @scandir($dir);
        if (!is_readable($dir) || $entries === false) {
            $perms = substr(sprintf('%o', fileperms($dir)), -4);
            return ['kind' => 'unreadable', 'detail' => "$dir exists but is not readable (mode $perms). "
                . 'If this is an SMB/CIFS mount, set uid=<UID>,gid=<GID> in the mount options on the host.'];
        }
        $entries = array_diff($entries, ['.', '..', '@eaDir', 'studstash.txt', 'config.json', 'locks', 'sets', 'catalog', 'cache']);
        if ($entries === []) {
            return ['kind' => 'empty', 'detail' => "$dir is empty"];
        }
        return ['kind' => 'no-sets', 'detail' => count($entries) . " entries in $dir, none look like set folders"];
    }

    /**
     * Marks a set as having no instructions online (#132), or takes the mark away: set.txt gets
     * `instructions_ignored: <date>`. Nothing else in the set changes.
     *
     * @return ?string an error, null when done
     */
    public function ignore(string $rawId, bool $on): ?string
    {
        return $this->change($rawId, function (Meta $meta) use ($on): void {
            $meta->set(self::IGNORED, $on ? gmdate('Y-m-d') : null);
        });
    }

    /** Applies $change to a set's metadata under its lock and writes set.txt; returns an error or null. */
    public function change(string $rawId, callable $change): ?string
    {
        $id = SetId::parse($rawId);
        if ($id === null) {
            return 'Invalid set id: ' . trim($rawId);
        }
        if (!is_dir($this->dataDir)) {
            return 'Data folder does not exist';
        }
        $dir = $this->dirOf($id);
        if ($dir === null) {
            return 'Set not found';
        }
        $lock = Lock::acquire($this->dataDir, $id->path());
        $meta = $this->meta($dir, $id) ?? Meta::parse("id: {$id->id()}\nbrand: {$id->brand}\nnumber: {$id->number}\n");
        $change($meta);
        $ok = $this->save($dir, $meta);
        $lock?->release();
        return $ok ? null : 'Could not write set.txt';
    }

    /** @return list<string> visible sub-folders of $dir */
    private function entries(string $dir): array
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
