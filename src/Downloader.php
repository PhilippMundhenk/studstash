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
        try {
            $found = $this->source->lookup($id);
        } catch (SourceException $e) {
            if ($known === null) {
                return $this->fail($scope, $e->getMessage());
            }
            // a set the catalog knows is never lost for want of instructions: keep name and picture
            $this->log->line($scope, 'ERROR: ' . $e->getMessage());
            $this->log->line($scope, "no source has the set, using the catalog entry '{$known->name}'");
            $found = new SourceResult($known->name, '', [], self::CATALOG);
        }
        $from = $found->source ?? $this->source->name();
        $this->log->line($scope, "found on $from: " . count($found->assets) . ' asset URLs, ' . count($found->scans) . ' page scans');
        if ($found->assets === [] && $found->scans === [] && $found->name === null) {
            return $this->fail($scope, 'no asset URLs found: set may be retired or the page format changed');
        }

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
        if ($known?->image !== null && $found->pictures === []) {
            $this->catalogImage($scope, $known->image, $tmp);
        }
        $failed = 0;
        foreach ($results as $url => $error) {
            if ($error !== null) {
                $failed++;
                $this->log->line($scope, "ERROR: $url: $error");
            }
        }
        $downloaded = count($results) - $failed;
        $result = $results !== [] && $downloaded === 0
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
        $image = Files::mainImage($files, $id->baseNumber());
        if ($image === null && $found->pictures !== []) {
            // the source's own picture of the set, whatever its name (lego.com's since #211: "2007_10179_front.png")
            $first = $names[$found->pictures[0]] ?? '';
            $image = in_array($first, $files, true) ? $first : null;
        }
        if ($image === null && !$meta->has('image')) {
            // the catalog's box picture is a better cover than the first page of a scanned booklet
            $image = array_values(preg_grep('/^catalog-image\.\w+$/', $files) ?: [])[0] ?? (in_array('scans.jpg', $files, true) ? 'scans.jpg' : null);
        }
        if ($image !== null) {
            $meta->set('image', $image);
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

    /** Fetches the catalog's picture of the set; a failure is logged and does not fail the download. */
    private function catalogImage(string $scope, string $url, string $tmp): void
    {
        $ext = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
        $file = 'catalog-image.' . (in_array($ext, ['jpg', 'jpeg', 'png'], true) ? $ext : 'jpg');
        $error = $this->http->downloadAll([$url => "$tmp/$file"])[$url];
        if ($error !== null) {
            $this->log->line($scope, "ERROR: catalog picture $url: $error");
        }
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
