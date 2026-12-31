# Development

## Layout

| Path | What |
| --- | --- |
| `src/` | PHP library (namespace `Studstash`, PHP 8.2, no Composer at runtime; `bootstrap.php` loads it) |
| `src/templates/` | page markup, rendered by `Page`: `layout.php` (shared chrome) and one template per page |
| `src/i18n/<lang>/<area>.json` | UI strings in en, de, es, fr, hi, zh, one file per feature area (`core`, `sets`, `add`, `parts`, …) |
| `public/` | document root: `index.php`, `api.php`, `js/chrome.js` (menu, theme, language on every page), `js/app.js` (collection), `css/main.css`, icons |
| `public/viewer.php`, `public/js/viewer.js`, `public/css/viewer.css` | the instructions viewer (#25); `public/vendor/pdfjs/` is the bundled pdf.js ([ADR 0005](adr/0003-bundled-pdfjs.md)) |
| `public/backup.php`, `backup-api.php`, `backup-download.php`, `src/Backup*.php`, `src/Zip*.php` | backup and restore (#34); `Backup::validate()` decides which paths of an archive are accepted |
| `public/status.php`, `public/js/health.js`, `src/Health*.php`, `src/SourceCheckLog.php` | the status page and the health check (#36), advanced mode; `api.php?action=health` (monitoring, 503 when the data folder cannot be written) and `action=status` (JSON of the page) |
| `public/model.php`, `ldraw.php`, `model-api.php`, `js/model.js`, `js/ldraw.js`, `src/Model*.php` (`ModelLicense`: the licence check of #203), `src/Ldraw*.php`, `src/SetModel.php`, `bin/ldraw.php` | 3D models (#42, [ADR 0006](adr/0006-3d-viewer.md); models of official sets imported by hand, several per set, #203, [ADR 0009](adr/0009-omr-by-hand.md)): the viewer, the parts library page, the endpoints; `public/vendor/three/` is the bundled three.js; `tools/source-sim/LdrawSim.php` imitates the parts library (never the OMR); `tests/fixtures/omr/` holds hand-written, synthetic models |

| `public/label-api.php`, `js/labels.js`, `src/Label*.php`, `templates/label-*.php` | labels for bins and set boxes (#35), off by default: `Labels` (settings, what a label shows), `LabelSheet` (PDF), `LabelerClient` (the Labeler's API), `LabelApi`; `tools/source-sim/LabelerSim.php` is a fake Labeler |
| `src/Queue.php`, `QueueWorker.php`, `Progress.php`, `bin/queue.php` | the persistent download queue and the progress of a download (#32, #57), see [queue.md](queue.md) |
| `public/import.php`, `import-api.php`, `public/js/import.js`, `src/Import*.php` | import of an existing collection (#28): `ImportParser` reads the four formats, `Import` plans and queues, `ImportApi` serves preview and apply (advanced mode), see [import.md](import.md) |
| `public/stats.php`, `src/Stats.php`, `StatsPage.php`, `public/css/stats.css` | the statistics page (#30): counts from the sets, charts as tables with one inline SVG bar per row (no script, no CDN; the table is the text view); `api.php?action=stats` gives the numbers as JSON |
| `public/wishlist.php`, `wishlist-share.php`, `wishlist-api.php`, `public/js/wishlist.js`, `src/Wishlist*.php` | the wishlist (#27, #133): wanted sets in several named lists, `wishlists/<slug>.tsv` plus `wishlists/lists.tsv` (the single `wishlist.tsv` of earlier versions moves into the list `default` on first use), "got it" through the download queue (origin `wishlist`), a read-only share page |
| `public/sw.js`, `public/js/pwa.js`, `public/offline.html` | the service worker and its registration ([docs/pwa.md](pwa.md), [ADR 0004](adr/0004-pwa-caching.md)) |
| `bin/migrate.php` | moves set folders of earlier versions into `sets/lego/` (run at container start) |
| `bin/catalog.php` | local catalog: `scheduled` (hourly from `start.sh`), `refresh [--force]`, `backfill [--all]` |
| `tools/catalog-bench.php` | measures the catalog on the full Rebrickable dumps (workflow *Catalog benchmark*) |
| `tools/source-sim/` | source simulator: synthetic lego.com, archive.org and brickinstructions.com pages, PDFs and pictures (`sets.json`), Rebrickable CSV dumps (`rebrickable/`) |
| `tools/collection-bench.php` | times the parts, loose parts and status pages on a synthetic collection of 300 sets (workflow *Collection benchmark*, #121) |
| `tools/dev/` | development image: PHP with pcov, php-cgi, lighttpd, Composer, Node, Chromium |
| `tools/e2e-server.sh` | the app on lighttpd + php-cgi for the browser tests |
| `tools/screenshots.mjs` | documentation screenshots, see [screenshots.md](screenshots.md) |
| `Dockerfile`, `start.sh`, `docker/` | the image (Alpine, lighttpd, php-cgi; `docker/lighttpd.conf`, `docker/studstash.ini`) and its entry point, which drops root to `UID:GID` |
| `tools/container-smoke.sh` | smoke test of the built image against the simulator |
| `tests/php/` | PHPUnit tests |
| `tests/e2e/` | Playwright tests |
| `tests/shell/` | static checks on `start.sh` and the `Dockerfile` |
| `docs/adr/` | architecture decisions; storage format in [0001](adr/0001-storage.md) |

The main classes: `Library` lists and changes sets in the data folder, `Legacy` reads folders of
earlier versions, `Migrator` moves them, `Downloader` fetches a set through a `Source`
(`SourceChain` over `LegoSource`, `ArchiveOrgSource` and `BrickInstructionsSource`, see [SOURCES.md](SOURCES.md)) with `HttpClient`, `Api` serves `api.php`, `Config`
reads `config.json` with its environment overrides. `CatalogUpdater` downloads the Rebrickable
dumps, `CatalogIndex` builds their lookup files, `Catalog` answers lookups and `CatalogBackfill` fills
sets from it ([ADR 0002](adr/0002-catalog-index.md)). `PartsInventory` reads and writes parts lists,
`PartsLibrary` sums them over the owned sets, `PartImages` and `PartsExport` serve
`public/part-image.php` and `public/parts-export.php`; `SetPage` renders one set (`public/set.php`). `Corrections`, `LooseParts`, `LooseMinifigs` and
`PartsImport` keep the manual corrections (#47), served by `PartsApi` (`public/parts-api.php`) and
`LoosePage` (`public/loose.php`). `MissingParts` keeps the missing parts of a set (#26),
`MissingPage` lists them (`public/missing.php`); `Minifigures` collects every minifigure from the
sets and the loose ones (#31) for `MinifigsPage` (`public/minifigs.php`), pictures come through
`part-image.php?fig=`; `BuildIndex` precomputes what every catalog set is made of, `Buildable` compares it and the
imported MOCs (`Mocs`) with the parts library and `BuildPage` shows it (`public/build.php`, #22,
[ADR 0005](adr/0005-buildable.md)); `tools/build-bench.php` measures it. `Bins` keeps the storage bins (#45), `SortingSuggestion` proposes a scheme and `BinsPage`
shows them (`public/bins.php`); the pages of the parts area share the tabs of
`templates/parts-tabs.php`.

## Commands

Everything runs in the development container; nothing but Docker is needed on the host.

    tools/dev.sh composer install && tools/dev.sh npm ci   # after dependency changes
    tools/dev.sh composer coverage                          # PHPUnit + 95 % line gate per file
    tools/dev.sh npm test                                   # ESLint, Playwright, 95 % JS line gate per file
    tools/dev.sh npx playwright test tests/e2e/download.spec.js   # one browser test file
    tools/dev.sh npm run screenshots                        # docs/screenshots/*.png
    bash tests/shell/test_start_sh.sh && bash tests/shell/test_dockerfile.sh
    docker build -t studstash:dev . && sh tools/container-smoke.sh studstash:dev

The simulator alone: `php -S 127.0.0.1:8865 tools/source-sim/router.php`, then point the app at it
with `STUDSTASH_LEGO_BASE_URL=http://127.0.0.1:8865`.

CI (`.github/workflows/ci.yml`) runs the same steps: lint (php -l, shellcheck, static checks),
the container build with the smoke test, and, in parallel jobs in the development image (layers from the
GitHub Actions cache, `node_modules` and `vendor` cached by lock file), PHPUnit with ESLint, the
Playwright suite in 4 shards (`--shard=i/4`, one runner and one data folder each) and the screenshots.
The job `PHPUnit and Playwright with 95 % line coverage per file` then merges the shards' V8
coverage, applies the unchanged c8 gates and merges the Playwright reports (`test-reports`
artifact); the screenshots are the `screenshots` artifact. Each shard starts from the same synthetic data.
`tools/e2e-shards.mjs` assigns whole files, longest first, to the least loaded shard. New files are
included automatically at 0.6 s per test. If the shards drift apart, sum the test durations per file
from recent CI reports and update just the outliers in the reporter. An unsharded run is unchanged.

## Releases

`.github/workflows/release.yml` publishes the image (name `ghcr.io/philippmundhenk/studstash`, set once as `IMAGE`; every tag is also published as the deprecated `ghcr.io/philippmundhenk/legoinstructionsdownloader`, set once as `IMAGE_OLD` and built with `DEPRECATED_IMAGE=1` so its container logs a notice; remove the second build and the variable when the deprecation period ends):
a push to main runs the tests and publishes `edge`; a tag `vX.Y.Z` runs the tests, publishes `X.Y.Z`,
`X.Y`, `X` and `latest` for amd64, arm64 and arm/v7 and creates the GitHub release from the
`## [X.Y.Z]` section of `CHANGELOG.md` (the run fails when the section is missing or empty). Pull
requests only build the image. Dependabot (`.github/dependabot.yml`) and the secret scan
(`secret-scan.yml`) run weekly; actions are pinned by commit SHA. Tags are only cut on the
maintainer's go.

## Updating three.js

three.js is bundled in `public/vendor/three/` (see its `README.md` for the version and
[ADR 0006](adr/0006-3d-viewer.md)). To update it, in an empty folder:

    npm pack three && tar -xzf three-*.tgz

then copy `package/build/three.module.js`, `package/build/three.core.js` and `package/LICENSE`, and
`package/examples/jsm/loaders/LDrawLoader.js`, `controls/OrbitControls.js` and
`materials/LDrawConditionalLineMaterial.js` with their import rewritten:

    sed "s#from 'three';#from './three.module.js';#" package/examples/jsm/loaders/LDrawLoader.js > public/vendor/three/LDrawLoader.js

Change the version in the `README.md` there and let CI run `tests/e2e/model.spec.js`.

## Rules for changes

- Every file in `src/`, `tools/source-sim/` and `public/js/` keeps 95 % line coverage.
- Test the working and the failing path (unknown set, network failure, invalid input, path
  traversal) against the simulator; new source behaviour goes into the simulator first.
- Never pass user input to a shell; set ids go through `SetId::parse()`; output is escaped.
- Changes go through `api.php` as POST with the `X-Studstash: 1` header (cross-site forms cannot
  send it); `Api::sameOrigin()` also checks the Origin.
- Files in the data folder are written with `AtomicFile`, set changes hold the set's `Lock`.
- New UI strings go into the feature's own area file in all six languages,
  `src/i18n/<lang>/<area>.json`; a new feature adds a new area file (the same name in every
  language) instead of adding to a shared one, so parallel work does not conflict. `I18n` merges
  them when a language is first used. `I18nTest` checks in CI that every language has every key
  with the same placeholders, the same area files, and that no key is defined in two files.

## Adding a page

Every page shares the chrome of `src/templates/layout.php`: the brand bar with the navigation and
the menu (theme, language), toasts in `#status`, and the footer with the disclaimer.

1. Add the page template `src/templates/<page>.php`; it renders `<main id="main" class="page">`
   and gets `$e` (escape) and `$t` (translate and escape) plus its own variables. It starts with
   `<h2 class="page-title">`, `<p class="page-intro">` and, for lists, the filter bar `.page-bar`
   (docs/UX.md, rule 1); reading and form pages add `page--text` to `<main>` to narrow their content.
2. Add `public/<page>.php`: load the config and the locale as `public/index.php` does, then
   `echo Page::render('<page>', $vars, $i18n, $_COOKIE, $version, '<page>', ['js/<page>.js'], $title);`
   with the same security headers.
3. Add the link to `Page::NAV` (`id`, `href`, label key, `group` in the drawer, `top` for the bar on wide screens, `advanced` when simple mode hides it) and the label to `src/i18n/<lang>/core.json` in all six languages.
   Strings the script needs go into `I18n::JS_KEYS`.
4. Colours only from the tokens at the top of `css/main.css` (docs/BRANDING.md); components
   (`.btn`, `.btn-primary`, `.icon-btn`, `.section-title`, `.card`, `.empty`, `.toast`) are shared.
5. A browser test with `axe()` from `tests/e2e/fixtures.js` in light and dark, and a screen in
   `tools/screenshots.mjs` plus `docs/screenshots.md`.

## Updating pdf.js

pdf.js is bundled in `public/vendor/pdfjs/` (see its `README.md` for the version and
[ADR 0005](adr/0003-bundled-pdfjs.md) for why). To update it, in an empty folder:

    npm pack pdfjs-dist && tar -xzf pdfjs-dist-*.tgz

then copy `package/legacy/build/pdf.min.mjs` and `pdf.worker.min.mjs`, `package/LICENSE` and
`package/wasm/{openjpeg,jbig2,qcms_bg}.wasm` with their `LICENSE_*` files over the bundled ones,
change the version in the `README.md` there, and let CI run the viewer tests. The folder is not
linted or covered (`eslint.config.js`, `.c8rc.json` only look at `public/js/`).
