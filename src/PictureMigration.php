<?php

declare(strict_types=1);

namespace Studstash;

/**
 * The migration of #217 for sets that existed before it, on the first run after the update
 * (bin/backfill.php, in the background) and safe to run again:
 *
 *  1. every LEGO set gets its `shop_url` (the LEGO shop page, only ever opened in the browser);
 *  2. booklets without a cover get theirs from lego.com's `/products/pdf/<set>/<id>.png` address;
 *  3. a set whose main picture is (or may be) a box picture gets the Rebrickable catalog's set picture
 *     (fetched once, Rebrickable ToS §5.2), the box stays as a second picture.
 *
 * A main picture chosen or added by hand is never changed. What was decided is logged per set; the
 * sets that are done are remembered in <data>/picture-migration.tsv (id, status, date, attempts,
 * note), so a second run asks nobody. A network error is tried again on the next run, up to
 * BackfillState::MAX_ATTEMPTS times.
 */
final class PictureMigration
{
    public function __construct(
        private readonly Library $library,
        private readonly HttpClient $http,
        private readonly ?VariantCatalog $catalog,
        private readonly Log $log,
        private readonly string $legoBaseUrl = 'https://www.lego.com',
        private readonly string $locale = 'de-de',
        private readonly int $delayMs = 0,
        /** catalog.pictures_base_url, for a set the installed catalog does not list yet; null: not asked */
        private readonly ?string $picturesBase = null,
    ) {
    }

    public static function fromConfig(Config $config, Log $log): self
    {
        return new self(
            new Library($config->dataDir, $config->publicPrefix(), $log),
            new HttpClient($config->httpTimeout(), delayMs: $config->httpDelayMs()),
            new RebrickableSets($config->dataDir . '/catalog/rebrickable/sets.csv'),
            $log,
            $config->legoBaseUrl(),
            $config->legoLocale(),
            max(0, (int) $config->get('backfill', 'delay_ms')),
            $config->picturesBaseUrl(),
        );
    }

    private function stateFile(): string
    {
        return $this->library->dataDir . '/picture-migration.tsv';
    }

    /** @return array{running: bool, checked: int, changed: int, skipped: int} */
    public function run(): array
    {
        $result = ['running' => false, 'checked' => 0, 'changed' => 0, 'skipped' => 0];
        $data = $this->library->dataDir;
        $lockDir = "$data/locks";
        if (!is_dir($data) || (!is_dir($lockDir) && !@mkdir($lockDir, 0777, true) && !is_dir($lockDir))) {
            $this->log->line('migrate', "ERROR: pictures (#217): cannot use the data folder '$data'");
            return $result;
        }
        $handle = fopen("$lockDir/picture-migration.lock", 'c');
        if ($handle === false || !flock($handle, LOCK_EX | LOCK_NB)) {
            return ['running' => true] + $result;
        }
        $rows = $this->read();
        $asked = false;
        foreach ($this->library->list() as $set) {
            $id = SetId::parse($set['id']);
            if ($id === null || $id->brand !== 'lego' || ($rows[$id->id()]['status'] ?? '') === 'done') {
                $result['skipped']++;
                continue;
            }
            $result['checked']++;
            if ($asked && $this->delayMs > 0) {
                usleep($this->delayMs * 1000);
            }
            $outcome = $this->migrate($id);
            $asked = $outcome['asked'];
            $result['changed'] += $outcome['changed'] ? 1 : 0;
            $attempts = ($rows[$id->id()]['attempts'] ?? 0) + ($outcome['error'] ? 1 : 0);
            $retry = $outcome['error'] && $attempts < BackfillState::MAX_ATTEMPTS;
            $rows[$id->id()] = ['status' => $retry ? 'error' : 'done', 'date' => gmdate('Y-m-d'), 'attempts' => $attempts, 'note' => $outcome['note']];
            $this->write($rows);
        }
        if ($result['checked'] > 0) {
            $this->log->line('migrate', "pictures (#217): {$result['checked']} checked, {$result['changed']} changed, {$result['skipped']} done earlier");
        }
        flock($handle, LOCK_UN);
        fclose($handle);
        return $result;
    }

    /** @return array{changed: bool, asked: bool, error: bool, note: string} */
    private function migrate(SetId $id): array
    {
        $scope = $id->id();
        $dir = $this->library->dirOf($id);
        if ($dir === null) {
            return ['changed' => false, 'asked' => false, 'error' => false, 'note' => 'gone'];
        }
        $lock = Lock::acquire($this->library->dataDir, $id->path());
        $meta = $this->library->meta($dir, $id) ?? Meta::parse('');
        $before = $meta->toString();
        $files = Files::list($dir);
        $notes = [];
        $asked = false;
        $error = false;
        $newFiles = false;

        if (!$meta->has('shop_url')) {
            $meta->set('shop_url', LegoSource::shopUrl($id, $this->locale));
            $notes[] = 'shop link added';
        }

        foreach (Files::pdfs($files) as $pdf) {
            $url = Files::thumb($files, $pdf) === null ? LegoSource::storedCoverUrl($id->baseNumber(), $pdf, $this->legoBaseUrl) : null;
            if ($url === null) {
                continue;
            }
            $asked = true;
            $cover = pathinfo($pdf, PATHINFO_FILENAME) . '.png';
            $failure = $this->http->downloadAll([$url => "$dir/$cover"])[$url];
            if ($failure === null) {
                $files[] = $cover;
                $newFiles = true;
                $notes[] = "cover of $pdf fetched";
            } elseif (str_starts_with($failure, 'HTTP 404')) {
                $notes[] = "no cover for $pdf (HTTP 404)";
            } else {
                $error = true;
                $notes[] = "ERROR: cover of $pdf: $failure";
            }
        }

        $main = SetPictures::classify($meta, $files, $id->baseNumber());
        $decision = "main picture {$main['file']} ({$main['why']})";
        if (!in_array($main['kind'], ['box', 'unknown'], true)) {
            $notes[] = $main['kind'] === 'none' ? 'no main picture' : "$decision kept";
        } else {
            $image = $this->catalog?->find($id)?->image;
            $guessed = false;
            if ($image === null && $this->picturesBase !== null && $this->catalog instanceof RebrickableSets && $this->catalog->installed() && $this->catalog->variants($id->baseNumber()) === []) {
                // a set the catalog does not list yet: the picture at its usual address, if it is there
                $image = $this->picturesBase . '/' . rawurlencode($id->baseNumber()) . '-' . rawurlencode($id->variant() ?? '1') . '.jpg';
                $guessed = true;
            }
            $catalog = array_values(preg_grep('/^' . SetPictures::CATALOG . '\.\w+$/', $files) ?: [])[0] ?? null;
            if ($catalog === null && $image !== null) {
                $asked = true;
                $target = SetPictures::catalogFile($image);
                $failure = $this->http->downloadAll([$image => "$dir/$target"])[$image];
                if ($failure === null) {
                    $catalog = SetPictures::realExtension($dir, $target);
                    $newFiles = true;
                } elseif ($guessed && str_starts_with($failure, 'HTTP 404')) {
                    $notes[] = "$decision kept: no Rebrickable set picture at $image (HTTP 404)";
                } else {
                    $error = true;
                    $notes[] = "ERROR: Rebrickable set picture $image: $failure";
                }
            }
            if ($catalog !== null) {
                $meta->set('image', $catalog);
                $meta->set('image_source', SetPictures::REBRICKABLE);
                $meta->set('image_url', $image ?? $meta->get('image_url'));
                $notes[] = "$decision -> Rebrickable set picture $catalog, {$main['file']} kept as a second picture";
            } elseif ($image === null) {
                $notes[] = "$decision kept: the catalog has no set picture";
            }
        }

        $changed = $newFiles || $meta->toString() !== $before;
        if ($changed && !$this->library->save($dir, $meta)) {
            $error = true;
            $notes[] = "ERROR: could not write $dir/set.txt";
        }
        $lock?->release();
        $note = implode('; ', $notes);
        $this->log->line($scope, "migration (#217): $note");
        return ['changed' => $changed, 'asked' => $asked, 'error' => $error, 'note' => $note];
    }

    /** @return array<string, array{status: string, date: string, attempts: int, note: string}> */
    private function read(): array
    {
        $rows = [];
        foreach (@file($this->stateFile(), FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $cols = explode("\t", $line);
            if (count($cols) >= 4 && SetId::parse($cols[0]) !== null && in_array($cols[1], ['done', 'error'], true)) {
                $rows[$cols[0]] = ['status' => $cols[1], 'date' => $cols[2], 'attempts' => (int) $cols[3], 'note' => $cols[4] ?? ''];
            }
        }
        return $rows;
    }

    /** @param array<string, array{status: string, date: string, attempts: int, note: string}> $rows */
    private function write(array $rows): void
    {
        $text = "id\tstatus\tdate\tattempts\tnote\n";
        foreach ($rows as $id => $row) {
            $note = str_replace(["\t", "\r", "\n"], ' ', mb_substr($row['note'], 0, 300));
            $text .= "$id\t{$row['status']}\t{$row['date']}\t{$row['attempts']}\t$note\n";
        }
        AtomicFile::write($this->stateFile(), $text);
    }
}
