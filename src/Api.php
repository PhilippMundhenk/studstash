<?php

declare(strict_types=1);

namespace Studstash;

/**
 * The endpoints behind public/api.php?action=…. Changes need POST with the X-Studstash header
 * (a cross-site form cannot send it) and, when the browser sends an Origin, the same host.
 */
final class Api
{
    /**
     * @param \Closure(?string, bool): ?Downloader $downloader built only when a download is asked for; takes
     *        the name of one source or null for the whole chain, gives null for a source that is off;
     *        with true the one source is used also when it is off (one set on the person's click, #225)
     * @param array<string, bool> $sources the sources and whether they are switched on
     */
    public function __construct(
        private readonly Library $library,
        private readonly Log $log,
        private readonly I18n $i18n,
        private readonly \Closure $downloader,
        private readonly array $sources = [],
        private readonly ?Variants $variants = null,
        private readonly ?ManualSets $manual = null,
        private readonly ?\Closure $isUpload = null,
        private readonly ?Backfill $backfill = null,
        private readonly ?\Closure $startBackfill = null,
        private readonly ?CatalogUpdater $catalog = null,
        private readonly bool $catalogBackfill = true,
        /** simple/advanced mode (#14); null: everything allowed (tests that build the Api by hand) */
        private readonly ?Mode $mode = null,
        /** the health check and the status page (#36); null: health always answers ok, no status */
        private readonly ?Health $health = null,
        /** the download queue (#32) and what starts its worker; null: no queue */
        private readonly ?Queue $queue = null,
        private readonly ?\Closure $wake = null,
        /** checks sets without instructions again (#212); null: the action answers that it is off */
        private readonly ?Recheck $recheck = null,
        /** the largest picture added by hand on the set page (#217), as uploads.max_mb */
        private readonly int $pictureMaxBytes = 100 * 1048576,
        /** lego.locale, for the default LEGO shop page link (#217) */
        private readonly string $locale = 'de-de',
        /** @var ?\Closure(string): ?Source one switched-off source of SourceChain::OFFERED for a look on the person's click (#225) */
        private readonly ?\Closure $offered = null,
    ) {
    }

    public static function fromConfig(Config $config, I18n $i18n): self
    {
        $log = new Log($config->logFile());
        if ($config->error !== null) {
            $log->line('config', 'ERROR: ' . $config->error);
        }
        $library = new Library($config->dataDir, $config->publicPrefix(), $log);
        $http = new HttpClient($config->httpTimeout(), delayMs: $config->httpDelayMs());
        $catalog = new RebrickableSets($config->dataDir . '/catalog/rebrickable/sets.csv');
        $downloader = function (?string $only, bool $once = false) use ($config, $http, $library, $log, $catalog): ?Downloader {
            $chain = $once && $only !== null ? SourceChain::once($config, $http, $log, $only) : SourceChain::fromConfig($config, $http, $log, $only);
            return $chain === null ? null : new Downloader($library, $chain, $http, $log, $catalog, $config->legoLocale(), $config->picturesBaseUrl());
        };
        $backfill = Backfill::fromConfig($config, $log);
        $updater = CatalogUpdater::fromConfig($config, $log);
        $queue = new Queue($config->dataDir, $log);
        $recheck = $config->get('recheck', 'enabled') === true ? Recheck::fromConfig($config, $log) : null;
        $health = new Health($library, $log, Version::current(), $backfill, $updater, $queue, (int) $config->get('sources', 'warn_days'), $recheck, Health::cobiProbe($config, $log));
        $wake = $config->get('queue', 'autostart') === true ? fn (): bool => Queue::spawnWorker($config->dataDir) : null;
        return new self($library, $log, $i18n, $downloader, SourceChain::enabled($config), new Variants($catalog, $library), new ManualSets($library, $log, $config->uploadMaxBytes()), null, $backfill, self::spawnBackfill(...), $updater, $config->get('catalog', 'backfill') === true, Mode::fromConfig($config), $health, $queue, $wake, $recheck, $config->uploadMaxBytes(), $config->legoLocale(), fn (string $name): ?Source => SourceChain::offeredSource($config, $http, $log, $name));
    }

    /** Starts bin/backfill.php in the background; nothing from the request goes into the command. */
    public static function spawnBackfill(): bool
    {
        $script = escapeshellarg(dirname(__DIR__) . '/bin/backfill.php');
        exec("php $script >/dev/null 2>&1 &", $output, $code);
        return $code === 0;
    }

    /**
     * @param array<string, mixed> $post the form fields (the query for GET)
     * @param array<string, mixed> $server
     * @param array<string, mixed> $files $_FILES
     */
    /** Changes that simple mode refuses on the server (#14): nothing in simple mode deletes or changes data. */
    public const ADVANCED_ONLY = ['delete', 'rename', 'sold', 'brand', 'backfill', 'catalog_refresh', 'quantity', 'repair', 'queue_retry', 'queue_remove', 'ignore', 'unignore', 'recheck', 'main_picture', 'add_pictures', 'shop_url', 'source_look',
        'tag_group_add', 'tag_group_mandatory', 'tag_group_remove', 'tag_value_add', 'tag_value_rename', 'tag_value_remove'];

    /** The tag actions (#20); tags_set is allowed in simple mode but only ever adds a tag there. */
    public const TAG_ACTIONS = ['tag_group_add', 'tag_group_mandatory', 'tag_group_remove', 'tag_value_add', 'tag_value_rename', 'tag_value_remove', 'tags_set'];

    /** @param array<string, mixed> $cookie */
    public function handle(string $method, string $action, array $post, array $server, array $files = [], array $cookie = []): Response
    {
        if ($action === 'health') {
            $ping = $this->health?->ping() ?? ['ok' => true];
            return Response::json($ping['ok'] ? 200 : 503, $ping);
        }
        if ($action === 'stats') {
            return Response::json(200, ['ok' => true] + (new Stats($this->library, new Catalog($this->library->dataDir)))->compute());
        }
        if ($action === 'queue' && $this->queue !== null) {
            return Response::json(200, ['ok' => true] + $this->queueView($this->queue->status()));
        }
        if ($action === 'progress') {
            return $this->progress(trim((string) ($post['set_id'] ?? '')));
        }
        if ($action === 'status' && $this->health !== null) {
            // the log lines, paths and sizes are for the person who runs the server (#36)
            if (!$this->advanced($cookie)) {
                return Response::json(403, ['ok' => false, 'error' => 'Not allowed in simple mode. Switch to advanced mode in the menu.', 'kind' => 'simple_mode']);
            }
            if (($post['measured'] ?? '') === '1') {
                // the status page asks whether its background measurement is done (#123)
                return Response::json(200, ['ok' => true, 'measured' => $this->health->measured()['measured'] ?? null, 'run' => $this->health->measured()['run'] ?? null, 'measuring' => $this->health->measuring()]);
            }
            return Response::json(200, ['ok' => true] + $this->health->report());
        }
        if ($action === 'log') {
            $text = $this->log->tail();
            return new Response(200, $text ?? $this->i18n->t('log.title') . "\nLog file not found: {$this->log->file}\n", 'text/plain; charset=utf-8');
        }
        if ($action === 'variants') {
            return $this->variantsAction(trim((string) ($post['set_id'] ?? '')));
        }
        if ($action === 'brands') {
            $brands = new Brands($this->library->dataDir);
            $list = [];
            foreach ($brands->all() as $slug => $name) {
                $list[] = ['id' => $slug, 'name' => $name, 'built_in' => isset(Brands::BUILT_IN[$slug])];
            }
            return Response::json(200, ['ok' => true, 'brands' => $list]);
        }
        if ($action === 'backfill' && $method === 'GET') {
            return Response::json(200, ['ok' => true] + ($this->backfill?->status() ?? []));
        }
        if ($action === 'sources') {
            return Response::json(200, ['ok' => true, 'sources' => $this->sources]);
        }
        if ($action === 'catalog' && $this->catalog !== null) {
            return Response::json(200, ['ok' => true] + $this->catalog->status());
        }
        if ($action === 'search_sets') {
            return $this->searchSets(trim((string) ($post['q'] ?? '')));
        }
        if ($action === 'tags') {
            return Response::json(200, ['ok' => true, 'groups' => (new Tags($this->library))->groups()]);
        }
        if ($action === 'mode' && $method === 'GET') {
            return Response::json(200, ['ok' => true, 'advanced' => $this->advanced($cookie), 'pin' => $this->mode?->hasPin() ?? false]);
        }
        if (!in_array($action, ['download', 'delete', 'rename', 'sold', 'add', 'brand', 'backfill', 'catalog_refresh', 'quantity', 'add_copy', 'mode', 'repair', 'queue_retry', 'queue_remove', 'ignore', 'unignore', 'recheck', 'main_picture', 'add_pictures', 'shop_url', 'source_look', ...self::TAG_ACTIONS], true)) {
            return Response::json(404, ['ok' => false, 'error' => 'Unknown action']);
        }
        if ($method !== 'POST') {
            return Response::json(405, ['ok' => false, 'error' => 'POST required']);
        }
        if (!self::sameOrigin($server)) {
            return Response::json(403, ['ok' => false, 'error' => 'Cross-site request refused']);
        }
        if ($action === 'mode') {
            return $this->switchMode(trim((string) ($post['mode'] ?? '')), (string) ($post['pin'] ?? ''));
        }
        $advanced = $this->advanced($cookie);
        if (!$advanced && (in_array($action, self::ADVANCED_ONLY, true) || ($action === 'download' && trim((string) ($post['source'] ?? '')) !== ''))) {
            return Response::json(403, ['ok' => false, 'error' => 'Not allowed in simple mode. Switch to advanced mode in the menu.', 'kind' => 'simple_mode']);
        }
        if (in_array($action, self::TAG_ACTIONS, true)) {
            return $this->tagsAction($action, $post, $advanced);
        }
        if (($action === 'queue_retry' || $action === 'queue_remove') && $this->queue !== null) {
            return $this->queueChange($action, trim((string) ($post['job'] ?? '')));
        }
        if ($action === 'catalog_refresh') {
            return $this->catalogRefresh(($post['force'] ?? '') === '1');
        }
        if ($action === 'add') {
            return $this->add($post, $files);
        }
        if ($action === 'backfill') {
            // checks and fills in missing details of existing sets in the background; only ever adds
            if ($this->backfill?->status()['running'] ?? false) {
                return Response::json(200, ['ok' => true, 'started' => false]);
            }
            $started = $this->startBackfill !== null && ($this->startBackfill)();
            $this->log->line('api', $started ? 'backfill started' : 'backfill could not be started');
            return $started ? Response::json(200, ['ok' => true, 'started' => true]) : Response::json(500, ['ok' => false, 'error' => 'Could not start the backfill']);
        }
        if ($action === 'brand') {
            $r = (new Brands($this->library->dataDir))->add(trim((string) ($post['brand'] ?? '')), (string) ($post['name'] ?? ''));
            $this->log->line('api', $r['ok'] ? "added brand {$r['slug']}" : "brand not added: {$r['error']}");
            return $r['ok'] ? Response::json(200, ['ok' => true, 'id' => $r['slug']]) : Response::json(400, ['ok' => false, 'error' => $r['error']]);
        }
        $id = trim((string) ($post['set_id'] ?? ''));
        if ($id === '') {
            return Response::json(400, ['ok' => false, 'error' => 'No set ID given']);
        }
        return match ($action) {
            // simple mode never downloads an owned set again (that would change it)
            'download' => $this->download($id, trim((string) ($post['source'] ?? '')), !$advanced || ($post['only_new'] ?? '') === '1', ($post['queue'] ?? '') === '1', ($post['once'] ?? '') === '1'),
            'source_look' => $this->sourceLook($id, trim((string) ($post['source'] ?? ''))),
            'repair' => $this->repair($id),
            'recheck' => $this->recheckNow($id),
            'ignore', 'unignore' => $this->ignore($id, $action === 'ignore'),
            'delete' => $this->delete($id),
            'rename' => $this->rename($id, (string) ($post['name'] ?? '')),
            'quantity' => $this->quantity($id, (string) ($post['quantity'] ?? '')),
            'add_copy' => $this->addCopy($id),
            'main_picture' => $this->mainPicture($id, (string) ($post['file'] ?? '')),
            'add_pictures' => $this->addPictures($id, $files),
            'shop_url' => $this->shopUrl($id, (string) ($post['url'] ?? '')),
            default => $this->sold($id, trim((string) ($post['sold'] ?? ''))),
        };
    }

    /** @param array<string, mixed> $cookie */
    private function advanced(array $cookie): bool
    {
        return $this->mode === null || $this->mode->advanced($cookie);
    }

    private function switchMode(string $mode, string $pin): Response
    {
        if ($mode !== 'simple' && $mode !== 'advanced') {
            return Response::json(400, ['ok' => false, 'error' => 'mode must be simple or advanced']);
        }
        if ($this->mode === null) {
            return Response::json(200, ['ok' => true, 'advanced' => true]);
        }
        if ($mode === 'advanced' && !$this->mode->pinMatches($pin)) {
            $this->log->line('api', 'wrong admin PIN for advanced mode');
            // slows down guessing a short PIN
            usleep(500000);
            return Response::json(403, ['ok' => false, 'error' => 'Wrong PIN', 'kind' => 'wrong_pin']);
        }
        $this->log->line('api', "switched to $mode mode");
        return Response::json(200, ['ok' => true, 'advanced' => $mode === 'advanced'], ['Set-Cookie: ' . $this->mode->setCookie($mode === 'advanced')]);
    }

    /** Sets of the local catalog by name or number, for the add dialog (#24); read only, both modes. */
    private function searchSets(string $query): Response
    {
        $catalog = new Catalog($this->library->dataDir);
        if (!$catalog->available()) {
            return Response::json(200, ['ok' => true, 'available' => false, 'sets' => []]);
        }
        $sets = array_map(fn (array $s): array => [
            'set_num' => $s['set_num'],
            'name' => $s['name'],
            'year' => $s['year'] === '' ? null : (int) $s['year'],
            'pieces' => $s['num_parts'] === '' ? null : (int) $s['num_parts'],
            // the picture comes through Studstash (part-image.php caches it), never from the browser
            'image' => $s['img_url'] === '' ? null : 'part-image.php?set=' . rawurlencode($s['set_num']),
        ], mb_strlen($query) < 2 ? [] : $catalog->searchSets($query));
        return Response::json(200, ['ok' => true, 'available' => true, 'sets' => $sets]);
    }

    /** @param array<string, mixed> $post */
    private function tagsAction(string $action, array $post, bool $advanced): Response
    {
        $tags = new Tags($this->library);
        $p = static fn (string $key): string => trim((string) ($post[$key] ?? ''));
        if ($action === 'tags_set') {
            $assign = is_array($post['tags'] ?? null) ? array_map('strval', $post['tags']) : [];
            $result = [];
            foreach (array_filter(array_map('trim', explode(',', $p('set_ids')))) as $id) {
                $r = $tags->setTags($id, $assign, !$advanced);
                if (!$r['ok']) {
                    return Response::json(400, ['ok' => false, 'error' => "$id: {$r['error']}"]);
                }
                $result[$id] = $r['tags'];
            }
            if ($result === []) {
                return Response::json(400, ['ok' => false, 'error' => 'No set ID given']);
            }
            $this->log->line('api', 'tags of ' . implode(', ', array_keys($result)) . ' set');
            return Response::json(200, ['ok' => true, 'tags' => $result]);
        }
        $r = match ($action) {
            'tag_group_add' => $tags->addGroup($p('name'), $p('mandatory') === '1'),
            'tag_group_mandatory' => $tags->setMandatory($p('group'), $p('mandatory') === '1'),
            'tag_group_remove' => $tags->removeGroup($p('group')),
            'tag_value_add' => $tags->addValue($p('group'), $p('value')),
            'tag_value_rename' => $tags->renameValue($p('group'), $p('value'), $p('new')),
            default => $tags->removeValue($p('group'), $p('value')),
        };
        $this->log->line('api', $r['ok'] ? "$action {$p('group')}{$p('name')} {$p('value')}" : "$action refused: {$r['error']}");
        return $r['ok']
            ? Response::json(200, ['ok' => true, 'groups' => $tags->groups()] + (isset($r['slug']) ? ['slug' => $r['slug']] : []))
            : Response::json(400, ['ok' => false, 'error' => $r['error']]);
    }

    /** @param array<string, mixed> $server */
    public static function sameOrigin(array $server): bool
    {
        if (($server['HTTP_X_STUDSTASH'] ?? '') !== '1') {
            return false;
        }
        $origin = (string) ($server['HTTP_ORIGIN'] ?? '');
        if ($origin === '') {
            return true;
        }
        $host = parse_url($origin, PHP_URL_HOST);
        $port = parse_url($origin, PHP_URL_PORT);
        $originHost = is_string($host) ? $host . ($port !== null ? ":$port" : '') : '';
        return strcasecmp($originHost, (string) ($server['HTTP_HOST'] ?? '')) === 0;
    }

    /**
     * @param string $only the name of the one source to use (advanced mode), '' for all of them
     * @param bool $onlyNew the add dialog: sets already in the collection are named, not downloaded again
     * @param bool $queue put the sets in the download queue (#32) and answer at once, for several numbers
     * @param bool $once $only is used also when it is switched off, for this one request (#225)
     */
    private function download(string $raw, string $only, bool $onlyNew = false, bool $queue = false, bool $once = false): Response
    {
        $ids = [];
        foreach (array_filter(array_map('trim', explode(',', $raw))) as $part) {
            $id = SetId::parse($part);
            if ($id === null) {
                return Response::json(400, ['ok' => false, 'error' => "Invalid set id: $part", 'kind' => 'invalid', 'invalid' => $part]);
            }
            $ids[$id->id()] = $id;
        }
        if ($ids === []) {
            return Response::json(400, ['ok' => false, 'error' => 'No set ID given']);
        }
        $owned = [];
        foreach ($onlyNew ? $ids : [] as $key => $id) {
            $dir = $this->library->dirOf($id);
            $info = $dir === null ? null : $this->library->info($dir, $id);
            if ($info !== null) {
                $owned[$key] = ['name' => $info['title'], 'number' => $info['number'], 'quantity' => $info['quantity']];
            }
        }
        if ($owned !== []) {
            return Response::json(409, ['ok' => false, 'error' => 'Already in the collection: ' . implode(', ', array_keys($owned)), 'owned' => $owned]);
        }
        $choices = [];
        foreach ($ids as $key => $id) {
            $options = $this->variants?->choices($id) ?? [];
            if ($options !== []) {
                $choices[$key] = $options;
            }
        }
        if ($choices !== []) {
            // nothing is downloaded until the person has said which set is meant
            return Response::json(409, [
                'ok' => false,
                'needs_choice' => true,
                'error' => 'Several sets share this number, please choose one: ' . implode(', ', array_keys($choices)),
                'choices' => $choices,
            ]);
        }
        $once = $once && $only !== '' && count($ids) === 1;
        $downloader = ($this->downloader)($only === '' ? null : $only, $once);
        if ($downloader === null) {
            return Response::json(400, ['ok' => false, 'error' => "Unknown or disabled source: $only", 'kind' => 'source']);
        }
        if ($once) {
            // nothing of a switched-off source is fetched without the person's click (#225)
            $this->log->line(array_values($ids)[0]->id(), "asked for from $only for this set only");
        }
        if ($queue && $this->queue !== null && !$once) {
            return $this->enqueueAll(array_keys($ids), $only);
        }
        $results = [];
        $errors = [];
        $noInstructions = [];
        $sources = [];
        $kinds = [];
        foreach ($ids as $key => $id) {
            // the add dialog polls action=progress while this request runs (#57)
            $downloader->setProgress(fn (string $phase, int $done, int $total) => Progress::write($this->library->dataDir, $id, $phase, $done, $total));
            $r = $downloader->download($id);
            Progress::clear($this->library->dataDir, $id);
            $results[$key] = $r['ok'];
            if ($r['source'] !== null) {
                $sources[$key] = $r['source'];
            }
            if ($r['no_instructions']) {
                $noInstructions[] = $key;
            }
            if ($r['ok'] && $this->catalogBackfill && $this->catalog?->catalog->available()) {
                (new CatalogBackfill($this->library, $this->catalog->catalog, $this->log))->one($id);
            }
            if (!$r['ok']) {
                $errors[] = "$key: {$r['error']}";
                $kinds[$key] = self::errorKind((string) $r['error']);
            }
        }
        $extra = ['results' => $results, 'sources' => $sources, 'no_instructions' => $noInstructions];
        if ($errors !== []) {
            return Response::json(500, ['ok' => false, 'error' => 'Download failed. ' . implode('; ', $errors), 'kinds' => $kinds] + $extra);
        }
        return Response::json(200, ['ok' => true] + $extra);
    }

    /**
     * One look at a switched-off source for one set, on the person's click (#225): one lookup with
     * the source's own requests, User-Agent and pauses, nothing downloaded. Says what is there
     * (pages of scans, PDFs) so that the person can decide to download it for this set.
     */
    private function sourceLook(string $raw, string $name): Response
    {
        $id = SetId::parse($raw);
        if ($id === null) {
            return Response::json(400, ['ok' => false, 'error' => "Invalid set id: $raw", 'kind' => 'invalid']);
        }
        $source = in_array($name, SourceChain::OFFERED, true) && $this->offered !== null ? ($this->offered)($name) : null;
        if ($source === null) {
            return Response::json(400, ['ok' => false, 'error' => "Unknown source: $name", 'kind' => 'source']);
        }
        $this->log->line($id->id(), "looking on $name for this set only, on request");
        try {
            $found = $source->lookup($id);
        } catch (SourceException $e) {
            $this->log->line($id->id(), ($e->unknown() ? '' : 'ERROR: ') . "$name: " . $e->getMessage());
            return Response::json(200, ['ok' => true, 'id' => $id->id(), 'source' => $name, 'found' => false, 'reason' => $e->unknown() ? 'none' : 'failed']);
        }
        $pdfs = count(array_filter($found->assets, fn (string $u): bool => (bool) preg_match('/\.pdf$/i', (string) parse_url($u, PHP_URL_PATH))));
        $pages = count($found->scans);
        $this->log->line($id->id(), "$name has $pdfs PDFs and $pages page scans");
        return Response::json(200, [
            'ok' => true,
            'id' => $id->id(),
            'source' => $name,
            'found' => $found->hasInstructions(),
            'reason' => $found->hasInstructions() ? null : 'none',
            'name' => $found->name,
            'pdfs' => $pdfs,
            'pages' => $pages,
        ]);
    }

    /**
     * A set added by hand: brand, name, optional number, uploaded PDFs and photos in `instructions[]`
     * (in order) and a `cover` picture.
     *
     * @param array<string, mixed> $post @param array<string, mixed> $files
     */
    private function add(array $post, array $files): Response
    {
        $brand = trim((string) ($post['brand'] ?? '')) ?: 'custom';
        $name = (string) ($post['name'] ?? '');
        if ((new Brands($this->library->dataDir))->name($brand) === null) {
            return Response::json(400, ['ok' => false, 'error' => "Unknown brand: $brand"]);
        }
        $documents = $this->uploads($files['instructions'] ?? null);
        $cover = $this->uploads($files['cover'] ?? null);
        foreach ([$documents, $cover] as $parsed) {
            if (is_string($parsed)) {
                return Response::json(400, ['ok' => false, 'error' => $parsed]);
            }
        }
        $number = trim((string) ($post['number'] ?? ''));
        $id = SetId::parse($number === '' ? "$brand/" . ManualSets::numberFor($name) : "$brand/$number");
        if ($id === null) {
            return Response::json(400, ['ok' => false, 'error' => "Invalid set number: $number"]);
        }
        for ($n = 2; $number === '' && $this->library->dirOf($id) !== null; $n++) {
            $id = SetId::parse("$brand/" . ManualSets::numberFor($name) . "-$n") ?? $id;
        }
        $r = ($this->manual ?? throw new \LogicException('no ManualSets'))->add($id, $name, $documents, $cover[0] ?? null);
        if (!$r['ok']) {
            $this->log->line($id->id(), "ERROR: not added: {$r['error']}");
            return Response::json($r['status'], ['ok' => false, 'error' => $r['error']]);
        }
        return Response::json(200, ['ok' => true, 'id' => $r['id']]);
    }

    /**
     * The files of one $_FILES entry, single or multiple, as paths and names; a string is the
     * reason one of them was refused. Only files that PHP received as uploads are accepted.
     *
     * @return list<array{path: string, name: string}>|string
     */
    private function uploads(mixed $entry): array|string
    {
        if (!is_array($entry) || !isset($entry['tmp_name'])) {
            return [];
        }
        $out = [];
        foreach (array_keys((array) $entry['tmp_name']) as $i) {
            $get = fn (string $key): mixed => is_array($entry[$key]) ? $entry[$key][$i] : $entry[$key];
            $error = (int) $get('error');
            $name = (string) $get('name');
            if ($error === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if ($error !== UPLOAD_ERR_OK) {
                return Meta::clean($name) . ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE
                    ? ' is larger than the server accepts (upload_max_filesize, post_max_size)'
                    : " was not uploaded completely (error $error)");
            }
            $path = (string) $get('tmp_name');
            if (!($this->isUpload ?? 'is_uploaded_file')($path)) {
                return Meta::clean($name) . ' is not an uploaded file';
            }
            $out[] = ['path' => $path, 'name' => $name];
        }
        return $out;
    }

    /** What the catalog knows under a number, for the page to ask "which one?" (read-only). */
    private function variantsAction(string $raw): Response
    {
        $id = SetId::parse($raw);
        if ($id === null) {
            return Response::json(400, ['ok' => false, 'error' => "Invalid set id: $raw"]);
        }
        $candidates = $this->variants?->candidates($id) ?? [];
        return Response::json(200, ['ok' => true, 'id' => $id->id(), 'candidates' => $candidates, 'ambiguous' => ($this->variants?->choices($id) ?? []) !== []]);
    }

    /**
     * What a failed download means for the person who typed the number, for the add dialog's
     * plain-words message: not_found (no source knows the set), partial (the set was kept, some
     * files are missing) or failed (anything else: unreachable sources, the data folder).
     */
    public static function errorKind(string $error): string
    {
        return match (true) {
            str_starts_with($error, 'no source knows this set'), str_starts_with($error, 'no asset URLs found') => 'not_found',
            (bool) preg_match('/^\d+ of \d+ files failed/', $error) => 'partial',
            default => 'failed',
        };
    }

    /**
     * Puts sets in the download queue: the answer comes at once, the worker downloads them one at
     * a time with retries; action=queue shows the jobs and their progress per file.
     *
     * @param list<string> $ids
     */
    private function enqueueAll(array $ids, string $source): Response
    {
        $jobs = [];
        $already = [];
        foreach ($ids as $id) {
            $r = $this->queue?->enqueue($id, 'add', $source) ?? ['ok' => false, 'id' => null, 'duplicate' => false, 'error' => 'No queue'];
            if (!$r['ok']) {
                return Response::json(500, ['ok' => false, 'error' => (string) $r['error'], 'kind' => 'failed']);
            }
            $jobs[$id] = $r['id'];
            if ($r['duplicate']) {
                $already[] = $id;
            }
        }
        $this->wakeWorker();
        return Response::json(200, ['ok' => true, 'queued' => true, 'jobs' => $jobs, 'already_queued' => $already]);
    }

    private function wakeWorker(): void
    {
        if ($this->wake !== null && !($this->wake)()) {
            $this->log->line('api', 'the queue worker could not be started');
        }
    }

    /** What a download of one set is doing: phase and files done of all (#57). */
    private function progress(string $raw): Response
    {
        $id = SetId::parse($raw);
        if ($id === null) {
            return Response::json(400, ['ok' => false, 'error' => "Invalid set id: $raw"]);
        }
        $p = Progress::read($this->library->dataDir, $id);
        return Response::json(200, ['ok' => true, 'id' => $id->id(), 'active' => $p !== null] + ($p ?? ['phase' => '', 'done' => 0, 'total' => 0]));
    }

    /**
     * The jobs with what the status page needs to say them in plain words (#132): the set's name,
     * whether it is in the collection and marked as having no instructions online, the reason in
     * one word (Queue::reason) and where to look at the set.
     *
     * @param array{counts: array<string, int>, jobs: list<array<string, mixed>>, running: bool} $status
     * @return array{counts: array<string, int>, jobs: list<array<string, mixed>>, running: bool}
     */
    private function queueView(array $status): array
    {
        foreach ($status['jobs'] as $i => $job) {
            $id = SetId::parse($job['set']);
            $dir = $id === null ? null : $this->library->dirOf($id);
            $info = $id === null || $dir === null ? null : $this->library->info($dir, $id);
            $links = [];
            foreach ($id === null ? [] : Links::for($id) as $link) {
                $links[$link['label']] = $link['url'];
            }
            $status['jobs'][$i] += [
                'number' => $id?->number ?? '',
                'name' => $info === null ? '' : $info['title'],
                'exists' => $info !== null,
                'ignored' => $info['ignored'] ?? false,
                'reason' => Queue::reason($job),
                'lego_url' => $links['LEGO.com'] ?? '',
                'rebrickable_url' => $links['Rebrickable'] ?? '',
            ];
        }
        return $status;
    }

    /**
     * Marks a set as having no instructions online, or takes the mark away (#132): the set stops
     * being retried and listed; its waiting and failed jobs are removed.
     */
    private function ignore(string $raw, bool $on): Response
    {
        $id = SetId::parse($raw);
        if ($id === null || $this->library->dirOf($id) === null) {
            return Response::json(404, ['ok' => false, 'error' => 'Set not found: ' . trim($raw), 'kind' => 'not_found']);
        }
        if ($id->brand !== 'lego') {
            return Response::json(400, ['ok' => false, 'error' => 'This brand has no online source, there is nothing to ignore', 'kind' => 'no_source']);
        }
        $error = $this->library->ignore($id->id(), $on);
        if ($error !== null) {
            return Response::json(500, ['ok' => false, 'error' => $error]);
        }
        $dropped = $on ? ($this->queue?->dropSet($id->id()) ?? 0) : 0;
        $this->log->line($id->id(), $on ? "marked as having no instructions online, $dropped jobs removed" : 'no longer marked as having no instructions online');
        return Response::json(200, ['ok' => true, 'ignored' => $on]);
    }

    private function queueChange(string $action, string $job): Response
    {
        $special = $action === 'queue_retry' ? 'all' : 'finished';
        if ($job !== $special && !Queue::validId($job)) {
            return Response::json(400, ['ok' => false, 'error' => 'Invalid job: ' . $job]);
        }
        $n = $action === 'queue_retry' ? $this->queue?->retry($job) : $this->queue?->remove($job);
        if ($action === 'queue_retry' && $n > 0) {
            $this->wakeWorker();
        }
        $this->log->line('api', "$action $job: $n jobs");
        return Response::json(200, ['ok' => true, 'changed' => (int) $n]);
    }

    /**
     * Downloads a set again after removing the files that are certainly broken (#36): the repair
     * of the status page. The kept name, tags, sold date and copies are not touched.
     */
    private function repair(string $raw): Response
    {
        $id = SetId::parse($raw);
        if ($id === null || $this->library->dirOf($id) === null) {
            return Response::json(400, ['ok' => false, 'error' => 'Set not found: ' . trim($raw)]);
        }
        if ($id->brand !== 'lego') {
            return Response::json(400, ['ok' => false, 'error' => 'This brand has no online source, there is nothing to download again', 'kind' => 'no_source']);
        }
        $removed = $this->health?->removeBroken($id) ?? 0;
        $this->log->line('api', "repair {$id->id()}: $removed broken files removed, downloading again");
        return $this->download($id->id(), '', false);
    }

    /** Queues a set without instructions to be checked again now (#212). */
    private function recheckNow(string $id): Response
    {
        if ($this->recheck === null) {
            return Response::json(409, ['ok' => false, 'error' => 'Checking again is switched off (recheck.enabled in config.json)', 'kind' => 'off']);
        }
        $r = $this->recheck->checkNow($id);
        $this->log->line('api', $r['ok'] ? "recheck $id queued" : "recheck $id refused: {$r['error']}");
        return $r['ok'] ? Response::json(200, ['ok' => true]) : Response::json(400, ['ok' => false, 'error' => $r['error']]);
    }

    /** Downloads the catalog (unless unchanged) and fills the sets from it. */
    private function catalogRefresh(bool $force): Response
    {
        if ($this->catalog === null) {
            return Response::json(404, ['ok' => false, 'error' => 'Unknown action']);
        }
        $r = $this->catalog->refresh($force);
        $backfill = $r['ok'] && $this->catalogBackfill
            ? (new CatalogBackfill($this->library, $this->catalog->catalog, $this->log))->run()
            : null;
        $status = match ($r['result']) {
            'busy' => 409,
            'wait' => 429,
            'failed' => 502,
            default => 200,
        };
        return Response::json($status, $r + ['backfill' => $backfill, 'status' => $this->catalog->status()]);
    }

    private function delete(string $id): Response
    {
        $r = $this->library->remove($id);
        $this->log->line('api', $r['ok'] ? "deleted set $id" : "delete failed for $id: {$r['error']}");
        return $r['ok'] ? Response::json(200, ['ok' => true]) : Response::json(400, ['ok' => false, 'error' => $r['error']]);
    }

    private function rename(string $id, string $name): Response
    {
        $r = $this->library->rename($id, $name);
        if (!$r['ok']) {
            return Response::json(400, ['ok' => false, 'error' => $r['error']]);
        }
        $this->log->line('api', "renamed set $id to '{$r['name']}'");
        return Response::json(200, ['ok' => true, 'name' => $r['name']]);
    }

    /**
     * One more copy of an owned set (#29), from the add dialog. Allowed in simple mode: it only
     * ever adds, the copies are lowered on the set page in advanced mode.
     */
    private function addCopy(string $raw): Response
    {
        $id = SetId::parse($raw);
        $dir = $id === null ? null : $this->library->dirOf($id);
        $info = $dir === null ? null : $this->library->info($dir, $id);
        if ($info === null) {
            return Response::json(400, ['ok' => false, 'error' => "Set not found: $raw"]);
        }
        return $this->quantity($id->id(), (string) ($info['quantity'] + 1));
    }

    /** Makes one of the set's pictures its main picture, by hand (#217). */
    private function mainPicture(string $id, string $file): Response
    {
        $error = SetPictures::choose($this->library, $id, $file);
        if ($error !== null) {
            return Response::json(400, ['ok' => false, 'error' => $error]);
        }
        $this->log->line('api', "set $id: main picture $file, chosen by hand");
        return Response::json(200, ['ok' => true]);
    }

    /** Pictures added by hand on the set page (#217): uploaded, dropped or pasted. @param array<string, mixed> $files */
    private function addPictures(string $id, array $files): Response
    {
        $uploads = $this->uploads($files['pictures'] ?? null);
        if (is_string($uploads)) {
            return Response::json(400, ['ok' => false, 'error' => $uploads]);
        }
        $r = SetPictures::add($this->library, $id, $uploads, $this->pictureMaxBytes);
        if (!$r['ok']) {
            return Response::json(400, ['ok' => false, 'error' => $r['error']]);
        }
        $this->log->line('api', "set $id: " . count($r['added']) . ' pictures added by hand');
        return Response::json(200, ['ok' => true, 'added' => $r['added']]);
    }

    /** The address of the set's LEGO shop page, replaced by hand (#217). */
    private function shopUrl(string $id, string $url): Response
    {
        $r = SetPictures::setShopUrl($this->library, $id, $url, $this->locale);
        if (!$r['ok']) {
            return Response::json(400, ['ok' => false, 'error' => $r['error']]);
        }
        $this->log->line('api', "set $id: LEGO shop page {$r['url']}");
        return Response::json(200, ['ok' => true, 'url' => $r['url']]);
    }

    private function quantity(string $id, string $quantity): Response
    {
        $r = $this->library->setQuantity($id, $quantity);
        if (!$r['ok']) {
            return Response::json(400, ['ok' => false, 'error' => $r['error']]);
        }
        $this->log->line('api', "set $id: {$r['quantity']} copies");
        return Response::json(200, ['ok' => true, 'quantity' => $r['quantity']]);
    }

    private function sold(string $id, string $sold): Response
    {
        if ($sold !== '0' && $sold !== '1') {
            return Response::json(400, ['ok' => false, 'error' => 'sold must be 0 or 1']);
        }
        $r = $this->library->setSold($id, $sold === '1');
        if (!$r['ok']) {
            return Response::json(400, ['ok' => false, 'error' => $r['error']]);
        }
        $this->log->line('api', "set $id marked " . ($r['sold'] ? 'sold' : 'not sold'));
        return Response::json(200, ['ok' => true, 'sold' => $r['sold'], 'sold_on' => $r['sold_on']]);
    }
}
