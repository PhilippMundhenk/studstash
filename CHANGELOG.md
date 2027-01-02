# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## [Unreleased]

### Removed

- The "New instructions" badge on the set cards; instructions that arrive later no longer mark the card (#228).

### Deprecated

- The image name `ghcr.io/philippmundhenk/legoinstructionsdownloader` is still published with every release as an
  alias of the same image, until version 0.3.0 is released, two minor releases after the first release 0.1.0 (the old name then receives no new versions; this date is corrected here if the version numbers differ). A container
  started from the old name prints a notice in its log.

### Removed

- The automatic access to the LDraw Official Model Repository (#42 until #203, ADR 0009): the OMR list (`omr_list`,
  `bin/ldraw.php omr`), *Get the 3D model from LDraw* (`omr_fetch`) and `ldraw.omr_base_url`. LDraw.org offers no
  download interface for programs (docs/SOURCES.md, read 2026-12-10). Models fetched before stay, with their credit
  read from the file ("licence unknown" when the file names none); a leftover `ldraw/omr-sets.tsv` is not used.
- The MOCs from Rebrickable's API (alternates of owned sets, #144, #178): Rebrickable's terms forbid automating MOC data (§5.1). Their stored data is deleted at start; imported parts lists stay (#194).

### Changed

- Pictures of new LEGO sets (#217): the main picture is a picture of the built set again, not the box that lego.com's
  new page (#211) shows. Order: the Rebrickable catalog's set picture (`img_url` of `sets.csv`, fetched once per set
  and kept, Rebrickable ToS §5.2; for a set the catalog does not list yet at `catalog.pictures_base_url`), then a set
  picture from lego.com, then the box. The box stays as a second picture. The catalog's `.jpg` pictures that are really
  (transparent) PNGs are stored as `.png`, so their card copies sit on white. Booklet covers come from lego.com's
  `/products/pdf/<set>/<id>.png` address derived from each PDF (a 404 means no cover and the "PDF" placeholder stays),
  also when the page lists the box instead. Rendering the PDF's first page with poppler-utils was dropped: it would
  add about 13 MB (installed) to the image. The set page no longer says "New instructions arrived on …"; the card
  keeps its "New instructions" badge.
- A Playwright project runs the main flows on an insecure origin (`http://studstash.test`, mapped by Chromium's `--host-resolver-rules`), so plain http on a LAN address stays covered (#196).
- CI runs PHPUnit, the Playwright suite (4 shards) and the screenshots as parallel jobs with cached dev image and dependencies; the gates are unchanged (#198).
- BrickLink part-number lookups are batched (`part_nums=`), strictly respect 429 and send the key only in the header (#194).

### Added

- Switched-off sources on the person's click (#225): when the switched-on sources have no instructions for a LEGO set,
  the add dialog and the card of a set without instructions (advanced mode) name brickinstructions.com (and archive.org
  when it is off) with the reason why it is off, and offer *Look on … for this set* (one lookup, nothing downloaded),
  then *Download from … for this set* (this set only), or *Switch on for every set*. Nothing is fetched without the click.
- `integrations.studbench_url` (#219): the address *Open in Studbench* links open, editable on the settings page (read-only
  when `STUDSTASH_INTEGRATIONS_STUDBENCH_URL` is set); empty falls back to the first allowed address, and its origin is allowed automatically.
- The set page shows all pictures of a set (#217), credits Rebrickable's, and has a *LEGO shop page* button
  (`shop_url:` in set.txt, `https://www.lego.com/<locale>/product/<number>`, opened in the browser, never fetched).
  In advanced mode: *Use this picture as the main picture* (remembered as `image_chosen:`, never overwritten by a
  download or the migration), *Add pictures* by choosing, dropping or pasting JPEG and PNG files (also on plain http;
  `added_picture:` lines), and the shop address can be replaced with the full one. A migration on the first run after
  the update (bin/backfill.php, logged per set, safe to run again, `<data>/picture-migration.tsv`) gives every LEGO set
  its shop link, fetches the missing booklet covers and gives sets whose main picture is or may be a box picture the
  Rebrickable set picture; hand-made choices stay.

- Sets without instructions are checked again automatically (#212): daily for 14 days after the first failed lookup,
  then weekly until 90 days, then monthly (`recheck.*` in config.json), at most once a day per set through the download
  queue; every set a source can serve is checked at once when the source works again. The status page lists *Sets
  without instructions* with the last and next check and a *Check again now* button; instructions that come later show
  in the log and as "New instructions" on the set. The first run after the update checks every LEGO set marked missing
  since 2026-12-01 once (the lego.com page change of #211).

- A red source check can no longer go unnoticed (#211): the weekly workflow keeps one issue "Source check failing:
  <source>" per source (assigned to the owner, deduplicated by title, also under the old title), writes the results into
  the job summary and closes the issue when the source is green again. The status page warns when every lookup of a
  source in the last `sources.warn_days` days (default 7, `0` = off) failed for at least two sets; lookups are counted in
  `<data>/source-lookups.tsv`.

- Models of official sets by hand (#203, ADR 0009): with `omr.enabled` (off by default) the set page links to the set's
  page in the LDraw OMR (*Find the 3D model on LDraw.org*) and says why the step is manual; `.mpd`/`.ldr` files are added
  by choosing or dropping them, several per set (`model-2.mpd`, …), stored byte for byte. Only the licences of the
  LDraw.org Contributor Agreement are accepted (CC BY 4.0, CC0 1.0, CC BY 2.0 and CC BY 4.0, CCAL 2.0); anything else
  is refused with the reason, embedded parts keep their own lines. Every model shows its authors, licence (linked),
  "file not modified" and OMR page; *Open in Studbench* appears only with the Studbench connection. Models of earlier
  versions get their `model.txt` completed from the file once. The parts credit names CC BY 2.0 and CC BY 4.0, and
  the LDraw™ trademark notice is in the footer.
- Studbench by address (#197, ADR 0008): `integrations.studbench_origins` (empty = off) lets exactly those origins read the parts export (new `format=json`) and send a MOC parts list; the import needs the secret `integrations.studbench_token`. No other endpoint gets CORS.
- The catalog downloads Rebrickable's CSV dumps at most once every 24 hours (button, schedule, force), as their terms ask; CI downloads them once a day (#192).

- Part suggestions from a loose minifigure's photo (#142, ADR 0007), opt-in (`photo_parts.enabled`, off by default)
  and in advanced mode: *Suggest parts from photo* cuts the photo into hair or headgear, head, torso, legs and
  accessory (movable, resizable boxes), sends only those pieces to Brickognize after *Send*, keeps the answers of each
  region's category, maps them to catalog parts (same number, or Rebrickable's BrickLink lookup with the API key) in
  the nearest colour the part exists in, and adds one with a tap; unsure answers offer a catalog search and Google Lens.
- The part picker finds a part by a BrickLink number that differs from Rebrickable's: from an imported BrickLink list
  that names both numbers, or, with the Rebrickable API key, asked in the background through the queue and kept in
  `part-numbers.tsv`; it says plainly when neither source knows the number (#162).
- The add dialog asks for the brand first: coloured brand buttons (LEGO preselected, the last choice remembered), automatic
  download for LEGO and COBI, every other brand goes straight to the by-hand form, also in simple mode (#147).
- The add dialog sends several numbers through the download queue and shows each set's progress (waiting, files done,
  done, or why it failed) until all are finished; a single number keeps the direct flow (#116; restored after it was
  undone by a merge, #185).
- The *Build* tab lists real builds only (#144): books, gear, bulk and supplementary packs, service packs,
  collectible and other minifigure-only packs, and sets under 30 pieces are left out by default (size choice and
  an option to include them again); sorting by best match, size, year or name; a neutral brick picture instead of
  an empty box; each set names the owned sets that supply most of its parts. The build index gains the theme and a
  minifigure-pack flag (format 2, rebuilt once).
- Several named wishlists, for example per child, birthday or Christmas (#133). Every list has its own page, share/print
  page and "Got it"; a new list can be made in simple mode, renaming and deleting is advanced mode. Lists live in
  `wishlists/<name>.tsv` with `wishlists/lists.tsv`; the single `wishlist.tsv` of earlier versions moves unchanged into
  the first list on first use (a restored old backup is merged in). Backups include all lists.
- MOCs from Rebrickable on the *Build* tab (#144), with the user's own free API key (`rebrickable.api_key`,
  `STUDSTASH_REBRICKABLE_API_KEY`; off by default; the settings page shows only its last four characters, and it is
  never logged, shown on the status page or put in backups): the queue worker fetches the MOCs of every owned set and
  their parts lists (about one request per second, waiting out 429s, pausing an hour after a refused key) into text
  files in `mocs/rebrickable/`; they are matched like sets, with a wanted list, the designer and a link to the MOC on
  Rebrickable (no MOC pictures, as Rebrickable's terms ask). Weekly contract check of the two API calls with the
  repository secret `REBRICKABLE_API_KEY` (`rebrickable-contract.yml`).
- The *Build* tab can count only the parts of the sets with a tag, and can allow substitute parts (other moulds,
  prints, patterns and alternates from Rebrickable's `part_relationships`, now part of the catalog), for the catalog
  sets and the MOCs alike, with the wanted lists to match (#104).
- The collection is sorted by set number alone, in natural order (6080 < 10871 < 60370, variants after their number,
  numbers with letters after the numeric ones), not by brand first (#151). Advanced mode has a sort choice next to
  the search box (number, name, brand, year, theme, pieces, recently added), remembered per browser; simple mode
  keeps the number order.
- Simple mode shows no disabled admin controls and no "switch to advanced mode" hints on any page (#130): the
  catalog page shows only its date and what it is used for, the settings as plain values, the backup page only
  the download.
- Set page: the booklets are large covers with "Booklet N" under them instead of "Open instructions N" buttons (#128).
- Cards: the booklet strip and the badges sit in a row below the picture and never cover it; one fixed picture
  height per card, portrait and dark-backed pictures padded inside the plate (#161).
- docs/UX.md: UX principles every page follows (#157)
- Small pictures for the cards (#124, #156): every set gets 400 and 800 px copies of its picture and 200 and 400 px
  copies of its booklet covers (GD in the image), made when the set is saved and for existing sets by the backfill,
  served as static files with a long cache time. The Sets page is paged by the server and every list loads the next
  page while the end nears (one module, `lists.js`); "Show more" stays as the link without script. The first
  screenful's pictures load first, the rest ahead of scrolling.
- Minifigures in one place (#131): the *Minifigures* tab explains that figures of your sets are found
  automatically and how to add one built elsewhere (a catalog figure by its number, or your own with name,
  photo and parts); adding and editing loose figures moved there from the Loose parts page, which now keeps
  only lots. Every field of a loose figure (name, catalog number, quantity, source, date, note, photo) and of
  a lot (name, source, date, note) can be edited afterwards in advanced mode. Existing figures and lots stay
  as they are, nothing to migrate

- Part picker (#134) on every parts list form (set corrections, loose lots, loose minifigures): one search
  box for a part number, a LEGO element ID (the colour is filled in from `elements.csv`), a BrickLink
  number that equals the Rebrickable one, or words, with a help text; the minifigure categories (heads,
  upper body, lower body, headwear, accessories) come first with pictures, and the colour list shows
  only the colours the part exists in (a colour word works too: `3001 yellow`). One shared matcher
  (`TextMatch`, `match.js`: all words, any order, case and accents ignored) now serves every search box
  (collection, set search in the add dialog, parts library, minifigures, bins, picker). Every parts list
  of the correction pages is one grid (picture, quantity, number, name, colour, note, actions at the
  right; stacked on phones). Migration: lines saved with an element ID in loose lots, loose minifigures
  and set corrections become part and colour (the ID stays in the note) when the backfill runs or the
  catalog is installed; lines that cannot be resolved are marked "unknown part"

- Queue and problem messages in plain words (#132): the status page names the set (name and number, no
  internal ids), says what happened ("LEGO has no building instructions online for this set."), links to the
  set page, LEGO.com and Rebrickable, and lists a set once, either in the queue or in the problems. *Ignore*
  marks a set as having no instructions online (`instructions_ignored: <date>` in `set.txt`, advanced mode,
  `api.php?action=ignore` / `unignore`): it is not retried, not asked by the backfill and not listed as a
  problem; the status page lists ignored sets apart with *Stop ignoring*. The technical message stays in
  the log and as a tooltip

- Tag filter on the parts library, the missing parts, the minifigures and the bins pages (#100): the same
  select as on the collection page (`?tag=group=value`) counts only the parts of the sets with that tag; the
  exports follow it. Loose parts and figures carry no tags and are left out; the suggested bin scheme stays
  about the whole house

- COBI's manuals as a source (#62): `cobi/<number>` downloads every manual version of a COBI set
  (the FlippingBook PDFs on cobi.eu) and its cover, found through the manuals catalog on
  cobibricks.com, cached in `cache/cobi-manuals.tsv` for 30 days. New keys `sources.cobi`,
  `sources.cobi_base_url`, `sources.cobi_manuals_base_url`; two COBI reference sets in the weekly
  source check. Lumibricks is not a source: its terms forbid copies without written permission
  (docs/SOURCES.md). Existing sets are not touched
- Wishlist (#27), `wishlist.php` (footer link): wanted LEGO sets in the text file `wishlist.tsv`
  (id, date, name, note), apart from the owned sets (not counted, searched or listed with them;
  included in backups). Everybody can add a wish (simple mode too, a number already owned or with
  several variants is explained); in advanced mode *Got it* puts the set in the download queue
  and the worker takes it off the list when it has arrived (a failed download stays wanted
  and shows why), *Remove* drops it. `wishlist-share.php` is a read-only page to hand around or print
  (no buttons, no navigation, print style), sets that arrived are left out. New file only: nothing
  to migrate or backfill

- Labels for bins and set boxes (#35), off by default (`labeler.enabled`, `labeler.url`,
  `labeler.token`, `labeler.printer` in `config.json`, `STUDSTASH_LABELER_*` overrides): in advanced
  mode a *Label* button on every bin and set page opens a preview drawn in black and white at the
  height of the printer's tape, printed through a Labeler's HTTP API (`label-api.php` sends it on,
  the token stays on the server), and a PDF sheet of 3 × 8 labels works without a printer (also
  *Labels for all bins*). When labels are off nothing about them appears and `label-api.php`
  answers 404. Nothing is stored, so nothing is migrated
- Collection statistics (#30), `stats.php` in every mode (footer link): sets, copies, pieces and
  minifigures in the house, sets per theme (top ten, the rest as "other"), year (by decade when
  there are more than twenty years) and brand, and per value of every tag group (sets without a
  value counted too), the oldest and largest sets. Bars are inline SVG in one hue inside a table
  (no script, no CDN; label, bar and number in each row), sold sets are not counted, sets without
  a year, theme or piece count are counted as not known. `api.php?action=stats` gives the numbers.
  Reads what is on disk: nothing to migrate or backfill
- Import of an existing collection (#28), advanced mode (`import.php`, linked in the footer): a
  Rebrickable CSV, a Brickset CSV (owned sets; wanted ones are shown, not imported), a BrickLink
  XML (sets only; read without an XML extension and without ever expanding entities, a DOCTYPE is
  refused) or a plain list of numbers (optionally with the copies) is read, shown as a preview with
  new, already owned (also under the other way of writing the variant) and ambiguous sets, and
  the chosen new sets go into the download queue with their copies, which are recorded when the
  set arrives and never replace a number somebody set. Nothing is written by the preview. Old
  data needs nothing: an import only adds sets (docs/import.md)
- 3D view of sets (#42): *View in 3D* on a set's page when it has an LDraw model (`model.mpd` or
  `model.ldr` in its folder, with `model.txt` naming source, author and licence): orbit, zoom and
  building steps, drawn by three.js r187 with its LDrawLoader, bundled in `public/vendor/three/` (no
  CDN). In advanced mode the set page fetches the model from the LDraw Official Model Repository
  (`ldraw/omr-sets.tsv` maps set numbers, fetched on the new `ldraw.php` page) or takes an uploaded
  `.ldr`/`.mpd`; the LDraw parts library (CC BY 4.0, about 140 MB) is downloaded on the same page
  only when asked for and stays a packed zip in `ldraw/` with an index. New `ldraw` section in
  `config.json` (`library_url`, `omr_base_url`). Backups include the models. Existing sets have no
  model, so nothing is migrated. See docs/adr/0006-3d-viewer.md
- Persistent download queue (#32, backend of #57): jobs are text files in `<data>/queue/`, one
  worker (`bin/queue.php`, started by the app, at container start and hourly) downloads them one at
  a time with retries after 30 s, 2 min, 10 min and 1 h, and a job that was running when the container
  stopped is queued again. The backfill of existing sets now goes through it (its state file knows
  `queued`; the worker writes the outcome). `download` with `queue=1` queues several numbers;
  `api.php?action=queue` lists the jobs with their progress per file, `action=progress&set_id=` tells
  what one download does (lookup, files done of all, saving), `queue_retry` / `queue_remove` are
  advanced mode. The status page lists the queue with *Try again* and *Remove*. `queue.autostart`
  in `config.json` switches off the start of the worker by the app. Details in docs/queue.md. Old data
  needs nothing: the queue starts empty
- Status page and health check (#36): `status.php` (advanced mode, linked in the footer) shows the
  version, the data folder with its disk use and the largest sets, the catalog date, the state of the
  fill-in of existing sets (backfill and catalog backfill) with a button to run it, the last source
  check recorded on this server, the latest log lines and the sets with problems (empty or broken
  folder, missing or empty files, no instructions found, several variants) with a *Download again*
  repair for each (`api.php?action=repair`, advanced mode, removes only empty or non-PDF files first,
  keeps name, tags and copies). `api.php?action=health` now also reports the version and answers
  503 when the data folder is missing or read-only. `php bin/source-check.php --record <data>` writes
  `source-check.txt` for the page. The image carries its version (`STUDSTASH_VERSION`, build argument
  `VERSION`). The page reads what is on disk, so nothing is migrated or backfilled
- Backup and restore (#34): `backup.php` downloads the collection as one zip (text files, tags,
  loose parts and minifigures, brands and `config.json` without the admin PIN; `media=1` adds PDFs
  and pictures; the catalog, caches and locks are never included) and, in advanced mode, restores such
  a zip: checked first, only paths of the data layout and known file types are accepted (no traversal,
  no scripts, no links, no zip bombs), nothing is overwritten without asking, the PIN of the
  installation is kept. Zip files are read and written in PHP (no zip extension needed). Nothing is
  stored by this feature, so there is nothing to migrate or backfill
- Installable web app (#33): a service worker (`sw.js`, `js/pwa.js`) saves the pages you open and the
  instructions you read in the viewer for offline use at home (network first, never a stale page
  online), a new release replaces the old saved shell and says so, an offline page and notice,
  manifest with `id`, `scope` and relative `start_url`; docs/pwa.md says that installing on phones
  needs HTTPS (reverse proxy), ADR 0004. Also: `node_modules` is ignored as a link too (an
  accidentally committed link is removed)
- Instructions viewer (#25): a booklet opens in the page (`viewer.php`) with the bundled pdf.js
  (no CDN, works offline), big previous/next buttons, swipe and arrow keys, zoom and a page box; the
  last page is remembered per set and per browser (localStorage); booklets made from page scans
  and sets with scans only open too; *Download PDF* moved to the viewer, the set page and the card
  menu. The simulator now serves real four-page PDFs. Nothing is stored on the server, so there is
  nothing to migrate or backfill (`data-tag` is the hook for a bookmark per tag value, #20)

### Changed

- The repository is renamed to `PhilippMundhenk/studstash` and the container image to
  `ghcr.io/philippmundhenk/studstash` (#44). GitHub redirects the old repository URL. Links, the compose example
  and the page footer use the new names. To switch, change only the image line (see the README); data and
  configuration stay.
- All documentation screenshots refreshed after the UX review (#157), with the add dialog's queue progress and the
  suggested bins added.
- Settings and Build follow docs/UX.md too (#157): the config key of a setting is a tooltip instead of monospace text,
  the settings page has the width of the other form pages, and Build uses the shared title, intro and filter bar.
- Lists and words follow docs/UX.md (#157): set pictures in a 3:2 plate with a thin margin (less white around small
  pictures), quantities read ×N, the suggested bins use the row style of every other list, forms that add something come
  after the list (wishlist, lots, bins, figures), visible labels and help text instead of placeholders (tags, lots,
  bins, import), minifigure numbers only as a tooltip, catalog times as 2026-12-08 01:31, plain words for the
  automatic catalog update.
- Every page starts the same way (#157): title, one sentence what it is for, then the filter bar, at one page width; the
  sets page gains its title and intro, the parts area shows the tag filter in the filter bar after the intro, the log is
  a page of the app (*View log*), and the status, import and backup pages no longer use a monospace font.
- The *Build* tab lists the alternate builds of every owned set from Rebrickable (#178) as "built from the parts of
  <set>", with designer, size and link, buildable when that set is complete. Rebrickable gives MOC parts lists only
  to special keys, so nobody asks for them any more and there is no parts comparison for these designs; imported
  parts lists keep the exact one. The weekly Rebrickable contract check tests only the alternates.
- The Rebrickable credit says where the data comes from (their CSV downloads) instead of calling it a courtesy: footer,
  Catalog page (links to their downloads page) and README (#135). Their terms could not be read automatically and still
  need a human check.
- Compact set cards (#127): smaller cards (more per row), the picture on a pure white plate so white product
  photos blend in without seams (in dark mode inset, rounded, with a soft shadow and dimmed a little), and the
  picture opens the set page. The booklets are a strip over the bottom of the picture, at most four, then `+N`
  to the set page; without booklets a small "No instructions found" badge sits there. The copies count and
  the incomplete badge moved to the top
- UI strings are split into one file per feature area and language, `src/i18n/<lang>/<area>.json`,
  merged at load time; CI checks for missing and duplicate keys (#94)
- Instructions viewer (#84): the page fills the screen and every control is a translucent overlay
  that fades out (back, menu with booklets, download, fit width, two pages, full screen and zoom,
  edge arrows, *Page N of M* with a jump box); taps on the left/right third turn the page, a tap in
  the middle brings the overlays back, a double tap switches between the whole page and the page
  width, two pages side by side on a wide landscape screen, full screen button, Screen Wake Lock
  while the viewer is open; the set number uses the body font. Pages without brand bar and footer
  use `Page::render(..., bare: true)`

- Part numbers in the body font with tabular figures, like set numbers; the simulator draws grey part, minifigure and set pictures for the screenshots instead of green squares (#82)
- Release runs on main no longer cancel each other: the running one finishes (tests and `edge` image), newer pushes queue; only pull-request runs are replaced (#77)
- New icon: a 2 x 2 sorting box of bricks on an open instruction booklet, in the page, favicon, PWA icons and social preview (#70)
- Container and release (#11, closes #4): the image is built in two stages on Alpine 3.22 (lighttpd,
  php-cgi 8.3, tini) instead of `python:3-bookworm`; image size 416 MB before (1.59 GB
  disk usage in `docker image ls`), 13.4 MB after (53.3 MB disk usage), measured in CI. lighttpd and php-cgi run as the user `UID`/`GID` (default 1000:1000), never as
  root, and `docker run --user N:N` works too; the data folder is `/data`, a volume at the old
  `/downloads` is still used; the log is `/var/log/studstash/studstash.log` (`STUDSTASH_LOG_FILE`
  or the old `LEGO_LOG_FILE` set it). Unchanged: the 100 MB upload limit, `config.json` and
  `locks/` not served, php-cgi gets the whole environment, the health check on
  `api.php?action=health`
- `release.yml` replaces `publishBranchesPRs.yml`, `publishMain.yml` and `publishTags.yml`: a `v*` tag
  publishes `1.2.3`, `1.2`, `1` and `latest` (amd64, arm64, arm/v7) and a GitHub release with the
  CHANGELOG section; a push to main publishes `edge`; pull requests only build the image
- The container smoke test runs against the built image (and against the published digest): old
  folder migration, download, list, delete, non-root, a volume of another owner (`UID=4242`) and
  `--user 5151:5151`
- Dependabot for GitHub Actions, npm, Composer and Docker; secret scan (gitleaks) on pull requests
  and weekly; every action is pinned by commit

### Fixed

- Old sets such as 2847 are no longer "not found" (#225): lego.com's generic page for a set it does not know (no
  booklets, an empty set number) counts as "lego.com does not know this set", so a set the Rebrickable catalog knows is
  kept with the catalog's name and picture, marked without instructions and checked again later; a generic page's
  og:title is never taken as the name. Sources that answer "not here" are logged and counted as such, not as errors.
- COBI sets work with COBI's new shop on cobi.com (#207): names and box pictures come from the shop's product
  sitemap (at most once a day, one request at a time, `Retry-After` honoured after a 429, cached). COBI offers no
  manuals online since December 2026, so their download is switched off (`sources.cobi_manuals`, default false); a
  COBI set without instructions says so and points to *Add by hand*, which now adds PDFs or booklet photos to a set
  whose instructions no source has. A monthly light probe (app and workflow) watches for the manuals to come back,
  shows it on the status page and opens the issue "COBI manuals may be back"; nothing switches on by itself. The
  weekly source check marks the COBI manuals references "expected unavailable" and checks one COBI set's name and
  picture.

- lego.com instructions are found again (#211): the building-instructions page now embeds the set as JSON with the
  PDFs on LEGO's instruction CDN (`assets.prod.dbix.i.lego.com`, covers and set pictures on
  `imageresizer.prod.dbix.i.lego.com`). Booklets keep the page's order (`sequence`), extra booklets of additional
  information are kept and shown as "Extra booklet" (`extra_booklet:` in set.txt), covers become the booklet thumbnails,
  and the set's picture is used even when its file name follows no known pattern. The old page shape stays as a fallback.
  The weekly source check has new references (42115, 42652, 71829 next to 31099, 10179 and 6080).

- The label printer token (`labeler.token`) is a password field on the settings page like the Rebrickable key (#179):
  only its last four characters are shown; one list of secret keys (`Secrets`) serves the page, the API and backups.

- *Bins*: the rows of the suggested bins line up in columns, and a rule that only repeats the bin's name is not shown
  again (#129).
- A loose minifigure added by hand was not found on the Minifigures tab (#143): the catalog-number field no
  longer shows an example that looks like a value (help text instead), an unknown number is refused with a
  hint, the note is searched too, and figures saved with the old example number `fig-000001` and a name or
  photo of their own become your own figures when the backfill runs (the number is cleared)
- Pages no longer wait for part pictures (#122): `part-image.php` has php-cgi workers of its own in
  lighttpd, so while the pictures of a parts page are fetched from the CDN every other page still
  gets a worker at once. The empty loose parts page renders in a few milliseconds; it was slow only
  because it waited behind the pictures. Measured with 40 pictures from a CDN that takes 1.5 s each:
  40,132 ms before, 3-5 ms after
- Part pictures that were never found (#119): when the catalog's element picture is gone, its
  thumbnail on the CDN (`/media/thumbs/…/250x250p.jpg`) and then Rebrickable's LDraw render of the
  part in that colour are tried, also for parts the catalog has no picture of. A miss for a passing
  reason (no answer, HTTP 429 or 5xx) is tried again after an hour instead of a week. The log names
  the part and colour in words: `no picture for 43722 Wedge Plate 3 x 2 Right in Lime (27): HTTP 404
  from …`

- The parts page is fast with a real collection (#121): the parts library totals are kept in
  `cache/parts-totals-*.json` with a fingerprint of the files they come from (size, inode and time
  of every set, correction, loose-parts and catalog file) and only computed again after a change;
  the page shows the first 200 matching parts, the filters and *Show more* ask the server
  (`parts.php?fragment=1`), and work without the script as a GET form. On a synthetic collection of
  300 sets and 3,187 different parts (`tools/collection-bench.php`, also run by the *Collection
  benchmark* workflow): page 1,133 ms → 133 ms, HTML 3,368 KB → 230 KB

- The status page opens at once (#123): the slow part (disk use of every set, the sets with
  problems, what the catalog backfill did, the sets with several variants) is measured in the
  background (`bin/status-measure.php`) into `cache/status.json` and shown with its time; it is
  measured again when older than 5 minutes or when a set folder changed, and the page reloads
  itself when the new figures are there. On a synthetic collection of 300 sets: 934 ms → 40 ms
  (the measurement itself takes 900 ms in the background). `api.php?action=status` still measures
  at once; `&measured=1` only says when the last measurement was made
- The container no longer turns unhealthy while the parts page loads many part pictures (#118):
  the health check has a php-cgi of its own in lighttpd, and part pictures are fetched with short
  timeouts (4 s connect, 10 s at most, no retries; were 30 s, 300 s and two retries), at most 4 at
  a time; a request that finds no free slot within 8 s answers 503 with `Retry-After`. Measured with
  40 pictures from a CDN that takes 1.5 s each: health check 29,645 ms before, 2-3 ms after
- Creating a tag group in the container failed with an empty HTTP 500 (#117): the file name of the
  group was made with `iconv()`, and the image has no iconv extension. It is plain PHP now, the
  image gets `php83-simplexml` (the BrickLink XML import needed it too), and
  `tests/php/ExtensionsTest.php` checks every PHP function and class the code uses against the
  Dockerfile. Every JSON endpoint answers a failure as JSON with a message (`kind: server_error`)
  and logs it, never as an empty 500
- Flaky e2e test "spares and adjustments": it asserted and typed before the save and the page refresh had finished; it now waits for both (#106)
- README: the icon sits centred above the title, so the line under the title no longer runs through it (#70)
- A download into a folder whose set.txt lists no instructions no longer hides the PDFs already there (#49)
- brickinstructions.com: page scans of short set numbers (0375 for 375) are found; the first run of the weekly source check caught it (#17)

### Added

- What can I build? (#22): the *Build* tab lists the catalog sets the parts in the house make, complete or within up to 20 missing pieces, in exact or any colour, with or without the sets owned, each with its missing parts and a BrickLink XML / Rebrickable CSV wanted list; MOCs and third-party sets are compared through parts lists the user imports (`mocs/<slug>.tsv`); computed offline from a precomputed index (`catalog/rebrickable/build/sets.tsv`, built with each catalog update and once for existing catalogs) with cached results, 0.1 to 0.6 s per search on the full catalog (ADR 0005)
- Storage bins (#45): the *Bins* tab suggests a sorting scheme from the size of the collection (by colour under 1,500 pieces, by category under 15,000, else by category and colour) with the pieces per bin, creates its bins on request, and keeps the user's bins in `bins/<slug>.txt` (parts, categories, colours or everything else); *Find a part* and every set's parts list show the bin of a part; advanced mode only for changes
- Minifigures (#31): the *Minifigures* tab of the parts page lists every minifigure from the sets owned and the loose ones, with pictures (`part-image.php?fig=`), the set or source it came from, search and a source filter; lost ones are marked (a set's `missing.tsv`, `lost:` in a loose figure's `minifig.txt`) and no longer count in the parts library. Set pages show minifigure pictures
- Missing and lost parts (#26): mark parts of a set as missing on its page (`missing.tsv`), the set shows as incomplete, the parts library subtracts them, and the *Missing* tab of the parts page lists all incomplete sets with a combined wanted list (BrickLink XML, Rebrickable CSV)
- Manual part corrections (#47): per set, spares on or off (`spares: no`) and signed changes in
  `parts-adjust.tsv` with note and date; loose parts lots in `loose-parts/<lot>.tsv`, created by
  hand or imported from BrickLink XML / Rebrickable CSV; loose minifigures in
  `loose-minifigs/<slug>/` from the catalog or custom with a photo and parts; all summed in the
  parts library, corrected rows marked; part search from the catalog; `parts-api.php`
- Copies of a set (#29): `quantity` in `set.txt` is edited on the new set page (`set.php?id=…`,
  linked from the parts library) through `api.php?action=quantity`, and the parts library
  multiplies the set's parts by it; the set page also lists the set's parts
- Parts per set and the parts library (#19): `parts.tsv` per set from the catalog (latest
  inventory version or `inventory_version` in `set.txt`, spares, minifigures, multipacks
  expanded), written for existing sets too; the *Parts* page sums all owned, not sold sets per
  part and colour with pictures (fetched once into `cache/part-images/`), colour, category and
  set filters, and exports as Rebrickable CSV or BrickLink XML
- Local catalog (#18): the *Catalog* page downloads Rebrickable's CSV dumps (only when they
  changed), unpacks them and swaps them in atomically, with bucketed plain-text index files for
  fast lookups (ADR 0002 with the measurements); optional automatic update
  (`catalog.refresh_days` in `config.json`); existing and new sets get year, theme, piece count
  and picture URL from it, names stay (#49); Rebrickable credited in the footer, on the page and in
  the README; dump simulator in `tools/source-sim/rebrickable/`
- Backfill for existing sets (#49): `bin/backfill.php` fills in year, pieces and missing details from
  the catalog and asks the sources again for sets without instructions or picture, in the
  background after start, rate-limited, resumable (`backfill.tsv`), remembering "no instructions
  found"; never overwrites names, sold dates, tags or part corrections. `api.php?action=backfill`
  (GET status, POST start), config section `backfill`
- Other brands and sets added by hand (#21): `api.php?action=add` stores uploaded PDFs and JPEG
  photos of a paper booklet (made into one PDF) and a cover for a set of any brand; brands are
  built in (LEGO, Nanoblock, Blocki, Cobi, Mould King, Other) or added in `brands/`
  (`action=brand`, `action=brands`); sets carry `brand_name`; `uploads.max_mb` in `config.json`;
  the container allows uploads of up to 100 MB
- Weekly source check (#17): `source-check.yml` looks up reference sets on the real sites, fails
  when a page changed, and opens or closes the issue "Source check failed: <source>". References in
  `tools/source-check/references.json`, documented in `docs/SOURCES.md`
- Old sets and variants (#16): `6080`, `6080-1`, `6080-2` keep the variant in folder and metadata;
  a bare number that the catalog (`catalog/rebrickable/sets.csv`) knows under several variants is
  answered with HTTP 409 and the candidates (name, year, pieces, picture) instead of a guess;
  `api.php?action=variants` lists them. Year, pieces and a picture come from the catalog when the
  sources lack them, and a set only the catalog knows is kept without instructions. Folders
  without a variant keep working
- Source chain with automatic fallback: lego.com, then archive.org (search API), then
  brickinstructions.com as an opt-in (page scans become one PDF), then "no instructions found"
  with link-outs. The set records its source in `set.txt`; `docs/SOURCES.md` documents what each
  source fetches and why the scan archive is off by default. Requests to one host are spaced
  (`http.delay_ms`). `api.php?action=download` takes an optional `source`, `action=sources` lists
  them (#15)
- Storage design in `docs/adr/0001-storage.md`: one folder per set with a `set.txt`, brands and
  variants, quantity, parts inventories with manual corrections, loose parts and minifigures,
  tags, `config.json`, catalog dumps, atomic writes and locking, migration of old folders (#8)
- Foundation (#7): `src/` + `public/` layout; the download logic of `fetch.sh` in PHP behind a
  source interface (`LegoSource`), parallel downloads without a shell; the storage format of
  ADR 0001 with `set.txt` per set under `sets/<brand>/<number>/` and the migration of old folders
  at start (`bin/migrate.php`, replaces `migrate.sh`); `config.json` in the data folder with
  `STUDSTASH_<SECTION>_<KEY>` overrides and the old variable names as fallbacks; source simulator
  `tools/source-sim/`; PHPUnit and Playwright with a 95 % line coverage gate per file; development
  container `tools/dev/`; `ci.yml` with lint, tests and a container smoke test (closes #2, #5)
- Independence disclaimer in the page footer, in all six languages (#7)
- Studstash icon (hand-drawn SVG), favicon, apple-touch and web app icons, web app manifest,
  social preview, and `docs/BRANDING.md` with the light and dark palette and its WCAG AA contrast
  values (#10)
- `SECURITY.md`, `CONTRIBUTING.md`, `CLAUDE.md`, `docs/DESIGN.md`, issue templates, `CODEOWNERS`
  and `.gitattributes` (#9)
- New design from the `docs/BRANDING.md` tokens with a light, dark and system theme, switched in
  the menu of the top bar and kept in a cookie without a flash on load; navigation and shared page
  chrome for further pages; cleaner cards with brand badge, responsive grid and 44 px targets;
  axe accessibility checks in light and dark; documentation screenshots built in CI
  (`tools/screenshots.mjs`, `docs/screenshots.md`) with synthetic pictures from the simulator (#13)
- One global `[hidden] { display: none !important; }` rule; the per-component workarounds are gone
- Pictures (#126): every set, booklet, part and minifigure picture sits on the same light photo stage
  in both themes and is never cropped (scaled to fit, centred); the simulator has a portrait,
  a transparent and a dark-backed picture for the screenshots
- A set's page belongs to *Sets* in the navigation and has a *Back* link to where it was opened (#120)
- Navigation for phones (#125, #115): the menu button opens a side drawer with every page grouped
  (collection, parts, manage), the current page marked, simple mode reduced to what children need,
  and the mode, theme and language below; Statistics and Wishlist are in the bar, Import, Backup,
  Status and Settings in the drawer; the bar never wraps and leaves what does not fit to the drawer
- Settings page (#90, *Menu, Settings* in advanced mode): every key of `config.json` with labels in six
  languages, saved at once through `settings-api.php`, environment and container keys read only;
  the admin PIN is set, changed or removed there (the current PIN is needed). The add box is labelled
  *Set number or name*
- Add a set by name or picture (#24): words instead of a number search the local catalog
  (`api.php?action=search_sets`); the dialog shows the sets with big pictures, newest first, with a
  year filter, and a tap adds the set
- Cards of sets with missing or lost parts show *Incomplete: N missing*, linking to the set page (#105)
- The add dialog counts the files of a download ("2 of 7 files") from `api.php?action=progress` (#57)
- Tags (#20): tag groups with values on a new *Tags* page (advanced mode: create, rename, delete,
  required for new sets), stored as `tags/<group>.txt` and `tag: group=value` lines in `set.txt`;
  tags on the cards, a tag filter, tagging one set from its menu or several selected sets at once;
  the add dialog asks for required groups with big buttons, also in simple mode, where tags are
  only ever added
- Adding sets by hand in the add dialog (#61, advanced mode): brand (with a new brand), name, optional
  number, PDFs or booklet photos and a cover through `api.php?action=add`; cards show the brand's
  own name, and a brand filter appears once the collection has more than one brand
- Sources in the page (#52): advanced mode chooses the source in the add dialog (automatic or one
  enabled source); a set kept without instructions shows "No instructions found" and, in advanced
  mode, where to look; a set number already owned offers "Add another copy" (`api.php?action=add_copy`,
  only ever adds, also in simple mode)
- Set cards link to the set's page (title, and *Parts and copies* in the card menu) and show a
  ×N badge when more than one copy is owned (#80)
- Simple and advanced mode (#14): simple by default (add, browse, open; larger text and 48 px
  targets), advanced adds the card menu and the sold filter; switch in the menu, kept per browser
  in an HttpOnly cookie; optional admin PIN (`admin.pin`, `STUDSTASH_ADMIN_PIN`) signs the cookie;
  `api.php` refuses delete, rename, sold, brand and source choice in simple mode and never
  downloads an owned set again there; `api.php?action=mode`; the copies form, the part corrections
  and the loose parts page are read-only in simple mode and `parts-api.php` refuses changes (#81)
- Add dialog (#63): the box and both buttons are visibly disabled while a download runs; a set
  already in the collection is named ("You already have …") instead of being downloaded again
  (`only_new=1` on `api.php?action=download` answers 409 with `owned`)
- Add-set dialog (#12): a round + button opens one box with a short label and a hint; Enter or
  *Download* adds the set while the page is locked (modal, `aria-busy`, Escape only when idle) and
  shows what is happening; the new sets are highlighted after the reload; plain-words messages
  for unknown numbers, partial downloads and network errors keep the input; several numbers
  separated by spaces or commas; when several sets share a number (#16) the dialog asks which one
  with big buttons; `api.php?action=download` names the kind of each failure
- Footer disclaimer in the wording of the README in all six languages, `theme-color`, link to
  the source code (#9)

### Changed

- Changes go through `api.php` as POST with an `X-Studstash` header and a same-origin check;
  the page uses the new icon and web app manifest, the title is Studstash, and the download
  button shows its translated busy label (#7)
- Set files are now served under `/downloads/sets/lego/<number>/`; `config.json` and lock files
  in the data folder are not served (#7)
- The product is now called Studstash; the README is written for end users, states what works
  today and points to issue #1 for the plan, and carries the independence disclaimer (#9)

### Removed

- `fetch.sh`, `migrate.sh`, `lib.php`, the `list.php` stub and the separate endpoint files; the shell
  tests are ported to PHPUnit and Playwright, `tests.yml` is replaced by `ci.yml` (#7)
