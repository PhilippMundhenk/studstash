<?php

declare(strict_types=1);

namespace Studstash;

/**
 * Downloads a set from a source into its folder (docs/adr/0001-storage.md, "Writes and locking"):
 * a new set is assembled in a hidden folder and renamed into place; an existing set gets the files
 * and an updated set.txt that keeps the user's name, sold date and tags. A set that no source has
 * instructions for is kept with what is known (name, pictures) and marked "instructions_missing".
 */
final class Downloader
{
    /** The "source" of a set that only the catalog knows. */
    public const CATALOG = 'rebrickable-catalog';

    public function __construct(
        private readonly Library $library,
        private readonly Source $source,
        private readonly HttpClient $http,
        private readonly Log $log,
        private readonly ?VariantCatalog $catalog = null,
        /** the locale of the LEGO shop page link (lego.locale, #217) */
        private readonly string $locale = 'de-de',
        /** catalog.pictures_base_url: where to look for the set picture of a set the catalog does not list yet (#217); null: not at all */
        private readonly ?string $picturesBase = null,
    ) {
    }

    /** @var ?\Closure(string, int, int): void phase (lookup, files, storing), files done, files in all (#57) */
    private ?\Closure $progress = null;

    /** Reports what the download is doing to $progress; null stops it. */
    public function setProgress(?\Closure $progress): void
    {
        $this->progress = $progress;
    }

    private function report(string $phase, int $done = 0, int $total = 0): void
    {
        if ($this->progress !== null) {
            ($this->progress)($phase, $done, $total);
        }
    }

    /** @return array{ok: bool, error: ?string, downloaded: int, failed: int, no_instructions: bool, source: ?string} */
    public function download(SetId $id): array
    {
        $scope = $id->id();
        $this->report('lookup');
        $data = $this->library->dataDir;
        if (!is_dir($data)) {
            return $this->fail($scope, "data folder '$data' does not exist");
        }
        $this->log->line($scope, 'looking up on ' . $this->source->name());
        $known = $id->brand === 'lego' ? $this->catalog?->find($id) : null;
        $error = null;
        try {
            $found = $this->source->lookup($id);
            if ($found->assets === [] && $found->scans === [] && $found->name === null) {
                // an answer without anything about the set is no answer (#225: lego.com's generic page)
                $this->log->line($scope, 'found on ' . ($found->source ?? $this->source->name()) . ': nothing about the set');
                $error = 'no asset URLs found: set may be retired or the page format changed';
            }
        } catch (SourceException $e) {
            $error = $e->getMessage();
        }
        if ($error !== null) {
            if ($known === null) {
                return $this->fail($scope, $error);
            }
            // a set the catalog knows is never lost for want of instructions: keep name and picture,
            // mark it instructions_missing so that the re-check (#212) tries again later
            $this->log->line($scope, 'ERROR: ' . $error);
            $this->log->line($scope, "no source has the set, using the catalog entry '{$known->name}'");
            $found = new SourceResult($known->name, '', [], self::CATALOG);
        }
        $from = $found->source ?? $this->source->name();
        $this->log->line($scope, "found on $from: " . count($found->assets) . ' asset URLs, ' . count($found->scans) . ' page scans');

        $brandDir = "$data/sets/{$id->brand}";
        $tmp = "$brandDir/.tmp-{$id->number}-" . bin2hex(random_bytes(4));
        if (!@mkdir($tmp, 0777, true)) {
            return $this->fail($scope, "cannot create $tmp, check the permissions of the data folder");
        }
        $lock = Lock::acquire($data, $id->path());
        $used = [];
        $targets = [];
        foreach ($found->assets as $url) {
            $targets[$url] = $tmp . '/' . self::fileName($found->fileNames[$url] ?? $url, $used);
        }
        $scanTargets = [];
        foreach (array_values($found->scans) as $i => $url) {
            $scanTargets[$url] = sprintf('%s/scan-%03d.jpg', $tmp, $i + 1);
        }
        $total = count($targets) + count($scanTargets);
        $this->report('files', 0, $total);
        $assets = $this->http->downloadAll($targets, 0, fn (int $done) => $this->report('files', $done, $total));
        $offset = count(array_filter($assets, fn (?string $error): bool => $error === null));
        $results = $assets + $this->http->downloadAll($scanTargets, $found->delayMs, fn (int $done) => $this->report('files', $offset + $done, $total));
        $this->report('storing', $total, $total);
        // #217: the catalog's picture of the built set is the preferred main picture; fetched once per
        // set (Rebrickable ToS §5.2: on demand, kept locally), not again when the folder has it
        $existing = $this->library->dirOf($id);
        $this->pictureUrl = $known?->image ?? $this->guessedPicture($id);
        if ($this->pictureUrl !== null && ($existing === null || preg_grep('/^' . SetPictures::CATALOG . '\.\w+$/', Files::list($existing)) === [])) {
            $this->catalogImage($scope, $this->pictureUrl, $tmp, $known?->image === null);
        }
        $failed = 0;
        $missing = 0;
        foreach ($results as $url => $error) {
            if ($error !== null && in_array($url, $found->optional, true)) {
                // a booklet cover at its derived address (#217): not there means no cover, no failure
                $missing++;
                $this->log->line($scope, "no booklet cover at $url ($error)");
            } elseif ($error !== null) {
                $failed++;
                $this->log->line($scope, "ERROR: $url: $error");
            }
        }
        $downloaded = count($results) - $failed - $missing;
        $result = count($results) > $missing && $downloaded === 0
            ? $this->fail($scope, 'all downloads failed')
            : $this->store($id, $tmp, $found, $known, $from, $downloaded, $failed, array_map('basename', $targets));
        Files::removeTree($tmp);
        $lock?->release();
        return $result;
    }

    /**
     * A file name for a URL: its last path segment, decoded and reduced to safe characters, made
     * unique among the files of one download.
     *
     * @param array<string, true> $used
     */
    public static function fileName(string $url, array &$used): string
    {
        $base = rawurldecode(basename((string) parse_url($url, PHP_URL_PATH)));
        $base = ltrim((string) preg_replace('/[^A-Za-z0-9._-]+/', '_', $base), '.');
        $base = $base === '' ? 'file' : $base;
        $name = $base;
        for ($n = 2; isset($used[$name]); $n++) {
            $name = "$n-$base";
        }
        $used[$name] = true;
        return $name;
    }

    /**
     * @param array<string, string> $names URL => file name of every asset, in the order the source gave them
     * @return array{ok: bool, error: ?string, downloaded: int, failed: int, no_instructions: bool, source: ?string}
     */
    private function store(SetId $id, string $tmp, SourceResult $found, ?SetCandidate $known, string $from, int $downloaded, int $failed, array $names): array
    {
        $scope = $id->id();
        $files = $this->bookletFromScans($scope, $tmp, Files::list($tmp));
        $existing = $this->library->dirOf($id);
        $meta = ($existing === null ? null : $this->library->meta($existing, $id)) ?? Meta::parse('');
        $today = gmdate('Y-m-d');
        $meta->set('id', $id->id());
        $meta->set('brand', $id->brand);
        $meta->set('number', $id->number);
        if (($meta->get('name') ?? '') === '' || $meta->get('name') === "Set {$id->number}") {
            $meta->set('name', $found->name ?? $known?->name ?? "Set {$id->number}");
        }
        foreach (['year' => $known?->year, 'pieces' => $known?->pieces] as $key => $value) {
            if ($value !== null && !$meta->has($key)) {
                $meta->set($key, (string) $value);
            }
        }
        $picture = $this->mainPicture($meta, $files, $existing === null ? [] : Files::list($existing), $found, $known, $from, $names, $id);
        if ($picture !== null) {
            $meta->set('image', $picture['file']);
        }
        // a folder without instruction lines shows every PDF in it; keep those when new ones come in
        $current = $meta->all('instruction');
        if ($current === [] && $existing !== null) {
            $current = Files::pdfs(Files::list($existing));
        }
        $instructions = array_values(array_unique(array_merge($current, self::inOrder(Files::pdfs($files), array_values($names)))));
        $meta->setAll('instruction', $instructions);
        // extra booklets (additional information, #211) are named so the set page can say so
        $extras = array_intersect_key($names, array_flip($found->extras));
        $meta->setAll('extra_booklet', array_values(array_intersect(array_unique(array_merge($meta->all('extra_booklet'), $extras)), $instructions)));
        $hadPdfs = $existing !== null && Files::pdfs(Files::list($existing)) !== [];
        $has = $found->hasInstructions() && Files::pdfs($files) !== [];
        if ($has || !$hadPdfs) {
            $meta->set('source', $from);
            $meta->set('source_url', $found->pageUrl !== '' ? $found->pageUrl : null);
        }
        $scans = count(preg_grep('/^scan-\d+\.jpg$/', $files) ?: []);
        if ($scans > 0) {
            $meta->set('scan_pages', (string) $scans);
        }
        if ($has && $meta->has('instructions_missing')) {
            // #212: instructions came for a set that had none; the set shows "New instructions" for a while
            $meta->set('instructions_arrived', $today);
            $this->log->line($scope, "new instructions arrived from $from");
        }
        $meta->set('instructions_missing', $has || $hadPdfs ? null : $today);
        if ($picture !== null) {
            $meta->set('image_source', $picture['source']);
            $meta->set('image_url', $picture['url']);
        }
        if ($id->brand === 'lego' && !$meta->has('shop_url')) {
            // #217: the shop page is only linked for the person's browser, never fetched
            $meta->set('shop_url', LegoSource::shopUrl($id, $this->locale));
        }
        $meta->set('added', $meta->get('added') ?? $today);
        $meta->set('updated', $today);

        if ($existing === null) {
            $target = $this->library->dataDir . '/' . $id->path();
            if (!$this->library->save($tmp, $meta) || !@rename($tmp, $target)) {
                return $this->fail($scope, "cannot move the download to $target");
            }
        } else {
            foreach ($files as $file) {
                if (!@rename("$tmp/$file", "$existing/$file")) {
                    return $this->fail($scope, "cannot write $existing/$file");
                }
            }
            if (!$this->library->save($existing, $meta)) {
                return $this->fail($scope, "cannot write $existing/set.txt");
            }
        }
        $noInstructions = !$has && !$hadPdfs;
        $this->log->line($scope, ($noInstructions ? 'no instructions found, kept the set with what is known' : 'completed')
            . " — $downloaded ok, $failed failed — '" . $meta->get('name') . "'");
        return [
            'ok' => $failed === 0,
            'error' => $failed === 0 ? null : "$failed of " . ($downloaded + $failed) . ' files failed',
            'downloaded' => $downloaded,
            'failed' => $failed,
            'no_instructions' => $noInstructions,
            'source' => $from,
        ];
    }

    /**
     * The main picture after a download (#217): a picture chosen or added by hand stays; otherwise a
     * picture of the built set (the catalog's, then the source's), and a box picture only when there is
     * no other. Null leaves set.txt's picture as it is.
     *
     * @param list<string> $files the files of this download
     * @param list<string> $kept the files already in the set's folder
     * @param array<string, string> $names URL => file name of every asset
     * @return ?array{file: string, source: string, url: ?string}
     */
    private function mainPicture(Meta $meta, array $files, array $kept, SourceResult $found, ?SetCandidate $known, string $from, array $names, SetId $id): ?array
    {
        $current = $meta->get('image');
        $all = array_values(array_unique([...$files, ...$kept]));
        if ($current !== null && in_array($current, $all, true) && ($meta->has('image_chosen') || $meta->get('image_source') === SetPictures::BY_HAND)) {
            return null;
        }
        $urls = array_flip($names);
        $catalog = array_values(preg_grep('/^' . SetPictures::CATALOG . '\.\w+$/', $all) ?: [])[0] ?? null;
        if ($catalog !== null) {
            return ['file' => $catalog, 'source' => SetPictures::REBRICKABLE, 'url' => in_array($catalog, $files, true) ? $this->pictureUrl : ($meta->get('image_url') ?? $this->pictureUrl)];
        }
        $candidates = [];
        $main = Files::mainImage($files, $id->baseNumber());
        if ($main !== null) {
            $candidates[] = $main;
        }
        // the source's own picture of the set, whatever its name (lego.com's since #211: "2007_10179_front.png")
        $first = $names[$found->pictures[0] ?? ''] ?? '';
        if ($first !== '' && in_array($first, $files, true)) {
            $candidates[] = $first;
        }
        // a picture of the built set before a box picture
        usort($candidates, fn (string $a, string $b): int => SetPictures::isBoxName($a) <=> SetPictures::isBoxName($b));
        if ($candidates !== []) {
            $file = $candidates[0];
            $box = SetPictures::isBoxName($file);
            if ($box && $current !== null && in_array($current, $all, true) && !SetPictures::isBoxName($current)) {
                // the set has a better picture already
                return null;
            }
            return ['file' => $file, 'source' => $box && $from === 'lego.com' ? SetPictures::BOX : $from, 'url' => $urls[$file] ?? null];
        }
        if ($meta->has('image')) {
            return null;
        }
        // the first page of a scanned booklet is the last resort
        return in_array('scans.jpg', $files, true) ? ['file' => 'scans.jpg', 'source' => $from, 'url' => null] : null;
    }

    /**
     * $pdfs in the order of $order (the booklet order of the source); those not in it after them.
     *
     * @param list<string> $pdfs
     * @param list<string> $order
     * @return list<string>
     */
    public static function inOrder(array $pdfs, array $order): array
    {
        $rank = array_flip($order);
        $position = array_flip($pdfs);
        usort($pdfs, fn (string $a, string $b): int => [$rank[$a] ?? PHP_INT_MAX, $position[$a]] <=> [$rank[$b] ?? PHP_INT_MAX, $position[$b]]);
        return $pdfs;
    }

    /** The address of the catalog picture fetched by the current download (#217). */
    private ?string $pictureUrl = null;

    /**
     * The catalog's picture address of a LEGO set the installed catalog does not list yet (a brand-new
     * set until the daily download has it, #217): <pictures_base_url>/<number>-<variant>.jpg.
     */
    private function guessedPicture(SetId $id): ?string
    {
        if ($this->picturesBase === null || $id->brand !== 'lego' || !($this->catalog instanceof RebrickableSets) || !$this->catalog->installed() || $this->catalog->variants($id->baseNumber()) !== []) {
            return null;
        }
        return $this->picturesBase . '/' . rawurlencode($id->baseNumber()) . '-' . rawurlencode($id->variant() ?? '1') . '.jpg';
    }

    /**
     * Fetches the catalog's picture of the set (stored under the extension of its real type: the
     * catalog's .jpg files are sometimes transparent PNGs); a failure is logged and does not fail the
     * download. A guessed address that does not exist is no error.
     */
    private function catalogImage(string $scope, string $url, string $tmp, bool $guessed = false): void
    {
        $file = SetPictures::catalogFile($url);
        $error = $this->http->downloadAll([$url => "$tmp/$file"])[$url];
        if ($error !== null) {
            $this->log->line($scope, ($guessed ? 'no Rebrickable set picture at' : 'ERROR: catalog picture') . " $url: $error");
            return;
        }
        SetPictures::realExtension($tmp, $file);
    }

    /**
     * Page scans (scan-001.jpg …) become scans.pdf with the first page as its thumbnail scans.jpg.
     * The scans stay in the folder.
     *
     * @param list<string> $files
     * @return list<string> the files of the folder afterwards
     */
    private function bookletFromScans(string $scope, string $tmp, array $files): array
    {
        $pages = array_values(preg_grep('/^scan-\d+\.jpg$/', $files) ?: []);
        if ($pages === []) {
            return $files;
        }
        usort($pages, 'strnatcmp');
        $pdf = PdfBooklet::fromJpegs(array_map(fn (string $f): string => "$tmp/$f", $pages));
        if ($pdf === null || !AtomicFile::write("$tmp/scans.pdf", $pdf) || !@copy("$tmp/{$pages[0]}", "$tmp/scans.jpg")) {
            $this->log->line($scope, 'ERROR: the page scans are not usable JPEG files, no booklet made');
            return $files;
        }
        $this->log->line($scope, 'made a booklet of ' . count($pages) . ' scanned pages');
        return Files::list($tmp);
    }

    /** @return array{ok: false, error: string, downloaded: 0, failed: 0, no_instructions: false, source: null} */
    private function fail(string $scope, string $error): array
    {
        $this->log->line($scope, "ERROR: $error");
        return ['ok' => false, 'error' => $error, 'downloaded' => 0, 'failed' => 0, 'no_instructions' => false, 'source' => null];
    }
}
