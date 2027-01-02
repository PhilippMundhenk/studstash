# Sources

Where Studstash gets a set's name, pictures and instructions, in the order it tries them. The code
is in `src/` (`LegoSource`, `ArchiveOrgSource`, `BrickInstructionsSource`, `CobiSource`, `SourceChain`); the
simulator that the tests and the browser tests use is `tools/source-sim/`.

## The chain

1. **lego.com**: the building instructions page of the set. Always on.
2. **archive.org**: PDFs that users uploaded. On by default (`sources.archive_org`).
3. **brickinstructions.com**: page scans of old booklets, made into one PDF. **Off by default**
   (`sources.brickinstructions`), see below.
4. **cobi.eu**: COBI's manuals, for COBI sets only (`cobi/<number>`, #62). On by default
   (`sources.cobi`).
5. **No instructions found**: the set is kept with its name and pictures (when a source gave them)
   and `set.txt` gets `instructions_missing: <date>`. The card menu links to where to look
   (catalog pages, archive.org search, the scan archive). Backfill (#49) does not retry the set
   forever: it sees the date.

The first source with at least one PDF (or booklet scan) wins. A source that fails or has only
pictures is logged with its reason (`[lego/6081] ERROR: lego.com: failed to fetch ... (HTTP 404)`)
and the next one is asked. Pictures and the name of an earlier source are kept when a later one
brings the instructions. If no source knows the set at all, the download fails with every reason
listed, and no folder is created, unless the Rebrickable catalog knows the set: then it is kept with
the catalog's name and picture and `instructions_missing:` (#212, #217). An answer with nothing about
the set (no name, no files, #225) counts as "does not know the set", not as a partial answer. A source
that answers "not here" (HTTP 404 of the scan archive, no archive.org item, lego.com's generic page) is
logged without `ERROR:` and counted as `none` on the status page; only failures count as `fail`.

## Switched-off sources, on the person's click (#225)

When the switched-on sources have no instructions for a LEGO set, the add dialog (after "not found",
or after the set was kept without instructions) and the card of a set without
instructions (advanced mode, *Look in other places*) name the switched-off sources that might have
it, in advanced mode: brickinstructions.com (off by default) and archive.org when it was switched off. Each comes
with the short reason why it is off (for brickinstructions.com the one of "Why it is off by
default" below). Nothing is fetched from them without a click:

- *Look on <source> for this set*: `POST api.php?action=source_look` with `set_id` and `source` asks
  that one source about this one set, with the same requests, User-Agent and pauses it uses when it is
  on (brickinstructions.com: one page; archive.org: the search and the item's file list). The answer
  says what is there (`found`, `pages` of scans, `pdfs`; `reason: none` when the source has nothing,
  `failed` when it could not be reached); nothing is downloaded.
- *Download from <source> for this set*: `POST api.php?action=download` with `source` and `once=1`
  downloads the set from that source only, for this request only; the switch in `config.json` stays off.
- *Switch on for every set*: the setting `sources.<key>` through `settings-api.php` (advanced mode,
  the PIN and the same-origin rules of the settings page; a key set by the environment answers that
  it must be changed there).

Both endpoints are advanced mode only (HTTP 403 `simple_mode`); simple mode does not show the offer
(no admin hints in simple mode, docs/UX.md). The opt-in stays an opt-in: the offer only
makes the choice visible.

`set.txt` records the winner: `source: archive.org` and `source_url: <page of the item>`. A set that
already has PDFs keeps its `source` when a later download finds nothing new.

Advanced mode can ask for one source: `POST api.php?action=download` with `source=archive.org`
(and `set_id`). A source that is switched off in `config.json` is refused (HTTP 400).
`GET api.php?action=sources` lists the sources and whether they are on. The choice in the page waits
for the advanced UI (#14).

## Reading page scans (#25)

`scans.pdf` made from scans (and `booklet.pdf` from photos) is a normal PDF for the instructions
viewer. A set that has `scan-NNN.jpg` or `page-NNN.jpg` files but no PDF (for example when the
booklet could not be made) is shown by the viewer page by page from these pictures.

## Other brands and sets added by hand (#21)

Nanoblock, Blocki and most other brands have no machine-readable catalog or manual download that
could be checked (the sites were unreachable from the container, or are shops without a manuals
API), so they are added by hand: `POST api.php?action=add` (multipart, `X-Studstash: 1`) with
`brand` (a built-in brand or one from `brands/`), `name`, optional `number` (made from the name when
empty), `instructions[]` (PDFs and JPEG photos of a paper booklet, in the order they are sent) and
an optional `cover` (JPEG or PNG). PDFs are stored as `instruction-N.pdf`; photos as `page-NNN.jpg`
and made into `booklet.pdf` (its first page is the cover when none is sent). The set records
`source: manual`. File types are checked by content, not by name or the browser's type; a file is
at most `uploads.max_mb` (100) MB. `GET action=brands` lists the brands, `POST action=brand` adds
one (`brands/<slug>.txt`). An existing set is never overwritten (HTTP 409).

COBI sets have a source (`cobi.eu`, below); add them with the number `cobi/<number>` (for example
`cobi/2149`). **Lumibricks** has none, see "Not used, and why". Brickset theme pages can be a
link-out later.

## Checking sets without instructions again (#212)

New sets often get their PDFs on lego.com weeks after release, and a source that was broken for a
while (#211) leaves sets without instructions. `bin/recheck.php` (run by `start.sh` at start and every
hour) queues such sets in the download queue, so they are looked up one at a time with the pauses of
`http.delay_ms`, by the same sources the set already uses:

- **Back-off per set**, counted from the first failed lookup: every day for `recheck.daily_for_days`
  (14), then every week until `recheck.weekly_for_days` (90), then every month; never more than once a
  day. At most 50 scheduled checks are queued per run; the rest follow in the next hour.
- **When a source works again**, every set without instructions that it can serve is checked at once:
  a lookup that found instructions after at least two different sets found none since the last success
  (counted in `<data>/source-lookups.tsv`, #211), or a recorded source check (`source-check.txt`) where
  every reference of the source is green.
- **Migration:** the first run after the update checks every LEGO set marked `instructions_missing`
  since 2026-12-01 once, because the lego.com page change broke lookups from about then.
- Sets marked by hand as having no instructions online (#132) and brands without an online source are
  skipped. The status page lists the sets with their last and next check and a *Check again now*
  button (advanced mode; `POST api.php?action=recheck`, refused in simple mode). When instructions
  arrive, the log says `new instructions arrived from <source>` and the set shows "New instructions".
- `recheck.enabled` (default true) switches it off. State: `<data>/recheck.tsv` (id, since, last,
  next, checks) and `<data>/recheck.txt`.

## Backfill for existing sets (#49)

`bin/backfill.php` (started in the background by `start.sh`, and by `POST api.php?action=backfill`)
brings the sets that existed before a feature up to date, one set at a time with a pause
(`backfill.delay_ms`, default 2000), resumable through `<data>/backfill.tsv` (`id`, `status`, `date`,
`attempts`, `note`; deleting it only makes the next run look at every set again):

- details the catalog knows and the set lacks: `year`, `pieces`, a missing `id`/`brand`/`number`, and
  the name while it is still the placeholder `Set <number>`;
- a set without instructions or without a picture asks the source chain again;
- "no instructions found" is remembered (`instructions_missing`, status `missing`) and asked again
  only after `backfill.retry_days` (30; the recheck above asks much sooner); a failing set is tried three times, then remembered the same way;
- numbers the catalog knows under several variants are listed by `GET action=backfill` (`ambiguous`)
  for the person to decide (#16); they are never changed.

It only adds: names a person gave, sold dates, tags, quantity and part corrections are never touched.
Other brands only get the missing id lines. `backfill.enabled` (default true) switches the start-up run
off; the manual trigger still works. `GET action=backfill` gives counts, `ambiguous` and `running`.

Still open for #49 (needs the catalog of #18 and the features of #19, #31, #36, #32): parts
inventories and minifigures for owned sets, the admin page with progress and a "repair" action for
broken folders, running through the persistent download queue, a run after each catalog refresh
(call `bin/backfill.php`), theme from `themes.csv`.

## Pictures migration (#217)

`bin/backfill.php` first runs `PictureMigration` (whatever `backfill.enabled` says), once per LEGO set, logged per
set (`[lego/71829] migration (#217): shop link added; cover of 6556879.pdf fetched; main picture 71829_Box1_v29.png
(the name contains 'box') -> Rebrickable set picture catalog-image.png, 71829_Box1_v29.png kept as a second picture`)
and remembered in `<data>/picture-migration.tsv` (`id`, `status`, `date`, `attempts`, `note`), so a second run asks
nobody:

1. a missing `shop_url` is added (no request);
2. a booklet `<id>.pdf` without a cover gets `<id>.png` from lego.com's `/products/pdf/<set>/<id>.png` (a 404 is
   noted, not retried);
3. a main picture that is a box picture, or whose name says nothing (`a1b2c3.png`: it may be a box), is replaced by
   the Rebrickable catalog's set picture when the catalog has one (the old picture stays in the gallery); without a
   catalog picture nothing changes. Pictures of the built set (`*_Prod*`, `*WEB_PRI*`, the catalog's), pictures
   added by hand and a main picture chosen by hand (`image_chosen:`) are never touched.

A network error is tried again at the next run, three times at most. Between sets that needed a request it pauses
`backfill.delay_ms`.

## Variants

lego.com and the scan archive only know the bare number, so `6080-2` is looked up as `6080`.
`VariantCatalog` (`RebrickableSets` reads `catalog/rebrickable/sets.csv`) knows the variants. A bare
number with two or more variants is not guessed: `download` answers 409 with `choices` and the page
asks; a typed variant, an existing folder for the bare number, or a single variant is taken as
typed. Without the catalog file nothing is asked. A richer catalog (#18) implements the same
interface.

## Politeness

Every request names the project in its User-Agent (`Studstash (+<repository URL>)`). Page and
search requests to one host are at least `http.delay_ms` apart (default 1000 ms); the scans of a
booklet are downloaded one by one with the same pause. Nothing is fetched twice: a set that is
already complete is not looked up again unless the user asks.

## Per source

### lego.com

- Fetches `https://www.lego.com/<locale>/service/building-instructions/<number>`, the number
  without its variant (`6080-1` becomes `6080`).
- **Since December 2026 (checked 2026-12-24, #211)** the page embeds the set as JSON in
  `<script id="__NEXT_DATA__" type="application/json">`: an object with `name`, `setNumber`,
  `setImage.src` and `buildingInstructions`, a list of booklets with `pdf.pdfUrl`
  (`https://assets.prod.dbix.i.lego.com/pdf/<set>/<7 digits>.pdf`), `pdf.coverImage.src` (on
  `https://imageresizer.prod.dbix.i.lego.com/`), `sequence.element`/`sequence.total` (the booklet's
  place) and `isAdditionalInfoBooklet`. Studstash takes the PDFs in their sequence, extra booklets
  (additional information) after the others and marked `extra_booklet:` in set.txt, the covers as
  thumbnails (stored under the PDF's base name) and the set picture. Only http(s) URLs on these two
  hosts or on lego.com itself are taken. Verified that day with a few requests: 42652 (1 booklet),
  71829 (1), 42115 (2), 31099 (3) and 10179 (1) find their PDFs; 6080 answers without any.
- The page before that listed the PDFs as `https://www.lego.com/cdn/product-assets/product.bi.core.pdf/<7 digits>.pdf`
  with thumbnails (`product.bi.core.png`) and pictures (`product.img.pri`); this pattern stays as a fallback.
- The instruction CDN hosts are LEGO's own and serve the same files lego.com links for download;
  `assets.prod.dbix.i.lego.com` has no robots.txt (404), the one of `imageresizer.prod.dbix.i.lego.com`
  is empty, and www.lego.com's robots.txt does not disallow `/service/` (all read 2026-12-24). Every
  request carries the honest User-Agent below.
- Sets before about 2000 have no instructions there ("noResults"): the page answers 200 without PDFs,
  so the chain goes on.
- **The generic page (checked 2027-01-02, #225):** for a set it does not know (2847, for example) the
  page answers 200 with a generic page: no `pdfUrl`, an empty `"setNumber":""` and no name. A page with
  no booklets, no pictures and neither a JSON object nor a name anchored on the set's number is read as
  "lego.com does not know this set" (logged `[lego/2847] lego.com: does not know the set: … is a
  generic page without set 2847`, counted as `none`, not as a failure), and its `og:title` is never
  taken as the set's name. The JSON of another set number on a page is not used either. When the
  Rebrickable catalog knows the set, it is kept with the catalog's name and picture and
  `instructions_missing:`, and the re-check (#212) asks again later.
- robots.txt does not disallow `/service/`. The product pages (`/product/<n>`) sit behind a
  Cloudflare challenge and are not used.
- **Booklet covers (checked 2026-12-25, #217):** a booklet's cover is at
  `https://imageresizer.prod.dbix.i.lego.com/products/pdf/<set>/<id>.png`, the id of its PDF, also when the page
  does not list it (71829's and 42652's pages give the box as `coverImage`; their `/products/pdf/` addresses answer
  200 image/png). Studstash derives that address from each `pdfUrl` when the page lists no cover of its own (or the
  box); a 404 means the booklet has no cover and the "PDF" placeholder stays, without counting as a failed download.
  The migration below fetches the missing covers of booklets stored earlier from the same address. Rendering the
  PDF's first page instead (poppler-utils) was dropped: it would add about 13 MB installed to the image (poppler,
  nss, cairo, fontconfig and others, computed from Alpine 3.25's package index).
- **Set pictures (#217):** the page's `setImage` and `coverImage` are both the box picture, and the old
  `product.img.pri/<set>_Prod.jpg` address answers 404 (also for old sets such as 21103). The set photos are only on
  the shop page, which answers automated requests with a bot challenge (403 "Just a moment..."), so Studstash does
  not fetch it and does not try to get around it. The main picture is the Rebrickable catalog's set picture (see
  "Rebrickable's set pictures" below), then a set picture from lego.com, and the box only when there is no other.
  A box picture is told by its name or address (`box` in any case, such as `71829_Box1_v29.png`) or by
  `image_source: lego.com box` in set.txt.
- **The shop page is a link (#217):** every LEGO set gets `shop_url: https://www.lego.com/<locale>/product/<number>`
  (lego.com redirects a browser to the full product address). The set page's *LEGO shop page* button opens it in a
  new tab; the person can replace it with the full address and add pictures from it by hand (choose, drop or paste).
  Studstash never requests it.

### archive.org

- Search: `advancedsearch.php?q=title:(<number>) AND title:lego`, up to 10 hits. The first hit
  whose title contains the number as a whole number (not `60801` for `6080`) and says "LEGO" is
  taken. Then `metadata/<identifier>` lists the files and `download/<identifier>/<file>` serves
  them.
- Of the item's PDFs the uploaded originals are taken (derived text PDFs are skipped), at most 8.
- No key. archive.org asks API users to be gentle: three requests per set plus the PDF.
- Coverage of old sets is thin (one of four old test sets had an item), and the files are user
  uploads of copyrighted material that can disappear. Files can be large (a 131 MB PDF for 6080).
  A user who does not want this switches it off: `sources.archive_org: false`.

### brickinstructions.com (opt-in)

- `lego.brickinstructions.com/lego_instructions/set/<number>` lists one JPEG scan per page
  (`/instructions/<bucket>/<number>/001.jpg`). The scans are stored as `scan-001.jpg`, ... in the
  set folder and made into `scans.pdf` (the JPEG data is embedded as it is); the first page is
  `scans.jpg` and is the picture of the set when there is no other. `set.txt` gets `scan_pages`.
- **Why it is off by default.** The site has no terms of use (no terms page, `robots.txt` is an
  HTML page without rules), the scans are LEGO's copyright and user-contributed, and a booklet of
  300 pages is 300 requests. Whether automated downloads are welcome is unclear, so Studstash
  does not do it unless the user switches it on, and then asks politely (one request per second,
  named User-Agent). Checked 2026-12-06.
- The page's scan URLs are rebuilt on the configured host, so a changed page cannot send the
  download elsewhere.
- The name is read from the page title (`LEGO Instructions for set 6080 King's Castle, Castle -
  Lion Knights`); the site writes `{null}` for unknown names, which is dropped.

### cobi.eu (COBI sets, #62, #207)

**Since 2026-12-24 (#207):** COBI moved to a Shopify shop on `cobi.com`. `cobibricks.com/manuals-catalog`
and `cobi.eu` answer `301` to the shop's home page, and the shop offers no manuals: neither the home
page nor the page sitemap nor the FAQ lists building instructions. So the source has two parts now.

**Names and pictures (on with `sources.cobi`)** come from the shop's product sitemap:
`cobi.com/sitemap.xml` lists `sitemap_products_<n>.xml` (the copies below `/fr-fr/` etc. are not
read), whose `<url>` entries have the product page and an `<image:image>` with the box picture (on
`cdn.shopify.com`) and a title such as `COBI U-Boot VIIB U-47 Submarine : Set #4858`. The number
comes from the title (`Set #4858`, `#26600-S3` becomes `cobi/26600-s3`) or the end of the page's
handle, the name is the title without "COBI" and the number. On 2026-12-24 the sitemap had 459
products, 447 of them sets with a number. Only sets the shop sells now are known; older ones keep
what they have.

- Requests: the sitemap index and the product sitemap, **at most once a day** (the list is kept in
  `<data>/cache/cobi-shop.tsv`: number, name, picture, page), one at a time, plus one picture per set
  when the set is downloaded. Product pages and the shop's JSON are never fetched.
- The shop rate-limits quickly: on 2026-12-24 product pages answered `429 local_rate_limited` after
  about ten requests. A `429` (or any other failure) keeps the old list and waits for `Retry-After`
  (at least a minute, without one an hour, at most a day), remembered in `<data>/cache/cobi-shop.wait`.
- **robots.txt** (`https://cobi.com/robots.txt`, read 2026-12-24, twice): the standard Shopify file.
  `User-agent: *`, `Allow: /`, and `Disallow` for `/admin`, `/cart`, `/checkout`, `/account`, `/apps`,
  `/services`, `/*.json`, `/products/*.json`, `/collections/*/products/*` and filter, sort and preview
  parameters. The sitemaps are allowed (`Sitemap:` lines point to them). `https://cdn.shopify.com/robots.txt`
  disallows only some scripts.
- **Terms** (`https://cobi.com/pages/terms-conditions`, "These Terms and Conditions shall apply from:
  17.09.2026", read 2026-12-24): sales terms. § 3 "Use of the Store": "Browsing Goods and placing orders
  through the Store are free of charge. […] It is prohibited to provide unlawful content through the
  Store, undertake activities that interfere with its operation, or use the Store in a manner that
  infringes the rights of COBI or third parties." Two cached sitemap requests a day and one picture
  per downloaded set, with the honest User-Agent, do not interfere with the shop's operation. The
  pictures are kept privately with the owner's set, as the manuals were.

**Manuals (`sources.cobi_manuals`, default `false`)** stay switched off while COBI offers none online.
A COBI set without instructions says so on its page and points to *Add by hand* with brand COBI and
its number: for a set whose instructions no source has (`instructions_missing`), *Add by hand* puts
the PDFs or booklet photos into the existing set and keeps its name, picture and tags. When the
manuals are back and the setting is switched on, the re-check (#212) fetches the waiting sets. The
code for the old place is kept for that:

- The catalog `cobibricks.com/manuals-catalog` (two pages) linked about 50 theme pages; each theme
  page listed its manuals as links to `cobi.eu/instructions/<theme>/<number>-cobi/` with the number
  and name as text (`2149 BMW R75 (v.1)`, `26609 - Boeing 747`, `26600/s3 - …` for a second
  edition, stored as `cobi/26600-s3`). The list (number, name, manual URL) is kept in
  `<data>/cache/cobi-manuals.tsv` and fetched again after 30 days (about 55 requests, one per second);
  a failed refresh keeps the old list.
- Every manual was a FlippingBook; its PDF `files/assets/common/downloads/publication.pdf`, its
  cover `files/assets/cover300.jpg`. All versions of a set (`v.1`, `v.2`) are downloaded; the shop's
  picture is preferred to the cover. Manual URLs are rebuilt on the configured host
  (`sources.cobi_manuals_base_url`), so a page cannot send the download elsewhere.
- **Terms then** (checked 2026-12-06): `robots.txt` of cobibricks.com and cobi.eu disallowed only `/ajax`,
  `/api`, search and query strings. COBI's copyright notice (`cobibricks.com/copyright`, gone since)
  forbade copying its content "for commercial or non-private purposes"; a private copy of the manual
  of a set one owns, on one's own server, is neither. Read the terms of the new place again before
  switching the manuals on.

**Watching for the comeback.** About once a month (`bin/cobi-probe.php`, from `start.sh`'s hourly
loop while COBI is on and its manuals are off) one light look, one request at a time: `cobi.com/service`
(a page there with links to PDFs or manuals), the former catalogue `cobibricks.com/manuals-catalog`
(themes again instead of the redirect), and the shop's page sitemap (a page about manuals or
building instructions). A hit is logged and shown on the status page; the result is kept in
`<data>/cobi-manuals-probe.txt`. A `429` or failure ends the look until the next day. **Nothing
switches on by itself.** The workflow `source-check.yml` runs the same probe on the 3rd of every
month and opens the issue "COBI manuals may be back" (one, assigned to the owner) when it finds them.

### Rebrickable API (BrickLink part numbers, #162, #194, opt-in)

- Only with the user's own API key (`rebrickable.api_key`), off by default, for **part lookups**: BrickLink
  numbers that differ from Rebrickable's (`lego/parts/`). **No MOC data at all** (see the terms below): the
  alternates endpoint (`lego/sets/{set}/alternates/`, #178) is gone, the stored `mocs/rebrickable/` of earlier
  versions is deleted by `bin/migrate.php` at start, and MOCs exist only as parts lists the user imports.
- Bulk lists come from the CSV dumps, never from the API. Lookups are **batched**: the wanted numbers go
  in one request with `part_nums=` (up to 100), `inc_color_details=0`; only what that does not answer is asked
  one by one with `bricklink_id=`, at most one request per 1.1 s (`RebrickableApi`), a few per worker pass.
- The key goes only in the `Authorization: key …` header, never in a URL, the log or an error message.
- A 429 is respected strictly: the wait it names ("Expected available in N seconds") is slept, doubled on each
  repeat; after 3 answers (or 120 s) the call stops, the job stops and the failure is shown for an hour.
  A refused key (401) stops lookups until it changes.
- **API page** (read 2026-12-08, pasted by the maintainer): MOC support was removed on 2020-04-19 ("too many sites
  stealing our MOC data"); "If you just want a full list of all Sets/Parts/Minifigs/etc you must use the CSV
  files"; the API "is currently severely overloaded"; about 1 request per second with small bursts, ignoring 429s
  can lead to bans of 1-2 days or permanent; batch lookups with `part_nums`, use `inc_color_details=0`; authenticate
  with the `Authorization: key …` header.
- **Terms of Service** (read 2026-12-08, pasted by the maintainer):
  - §5.1 "It does not include any data on MOCs. Under no circumstances are you allowed to automate or manually
    scrape any MOC related data." The API may be used for any purpose, including commercial; a statement that
    the data is sourced from Rebrickable is appreciated (the footer and pages say so). **So nothing here calls or
    stores MOC data.**
  - §5.2 Images: hotlinking with a local cache is allowed; no automated bulk downloading of images except the
    LDraw-rendered parts images offered on the Downloads page; no MOC images. Studstash fetches a part picture only
    when a page shows it (`part-image.php`, then cached in `cache/`); nothing prefetches part pictures (queue,
    backfill, catalog refresh and thumbnails never do; `tests/php/NoScrapingTest.php` checks that `PartImages` is
    only used by that endpoint).
  - **Rebrickable's set pictures (#217).** These terms were recorded on 2026-12-08 from the text the maintainer
    pasted; on 2026-12-25 the terms page answered an automated read with HTTP 402, so they were not read again and
    the wording above is the one of 2026-12-08. Studstash fetches **one set picture per set the person owns**, when
    the set is added (the download the person asked for) and once by the migration above for sets added before,
    and keeps it in the set's folder as `catalog-image.png`/`.jpg` (the local cache; never fetched again while it is
    there). The address is the catalog's `img_url` (`sets.csv`, on `cdn.rebrickable.com`); only for a set the
    installed catalog does not list yet (a brand-new set until the daily download has it) it is
    `<catalog.pictures_base_url>/<number>-<variant>.jpg`, and a 404 there is no error. No pictures of sets the person
    does not own, no MOC images, nothing in bulk. The set page credits it ("Picture: Rebrickable", linked).
  - §5.3 No other automation than the API and the Downloads page (the CSV dumps, at most once a day, see above).
  - §5.4 No Rebrickable content for AI training. Brickognize (photo suggestions) receives only the user's own
    photo crops, never Rebrickable data.
- Weekly contract check: `.github/workflows/rebrickable-contract.yml` (Tuesdays and on demand) runs
  `tools/rebrickable-contract.php` with a dedicated CI key (repository secret `REBRICKABLE_API_KEY`): one batched
  `lego/parts/?part_nums=3001,3002` lookup and a 401 for a wrong key, 2 calls, no MOC endpoint. Without the
  secret (forks) it says so and passes; on a failure it opens "Source check failed: Rebrickable API" with
  `tools/source-check-report.sh` and closes it when green.

### Brickognize (part suggestions from a minifigure photo, #142, opt-in)

- Only when `photo_parts.enabled` is on (off by default), in advanced mode, after the user presses
  *Send* in the panel of a loose minifigure's photo. The browser cuts the regions; each crop (at most
  512 px, JPEG) goes through `parts-api.php?action=photo_suggest` to
  `POST https://api.brickognize.com/predict/parts/` as the `query_image` file. No key; no other data.
- At most one request per `photo_parts.delay_ms` (1000) for the whole installation, `timeout` 20 s.
  No documented rate limit and no rate-limit headers (checked 2026-12-08); a 429 is shown as "busy".
- Answers carry BrickLink numbers and categories, a score, no colour. The same number in the catalog
  is used directly; other numbers go through Rebrickable's `lego/parts/?bricklink_id=…` when a
  Rebrickable key is set (cached in `photo-parts/bricklink.tsv`). Research and numbers: ADR 0007.
- **Terms** (brickognize.com/terms-of-service, read 2026-12-08): no API-specific terms. Uploaded
  content gives Brickognize a perpetual, irrevocable licence to store it and to train models with it;
  time and IP address may be logged. The panel says so before anything is sent.

### LDraw.org (3D models: the parts library and models of official sets, #42, #203)

Read on 2026-12-10 (with an honest User-Agent naming Studstash, about 15 requests by hand, no model files):
the OMR [Rules and Procedures](https://library.ldraw.org/documentation/official-model-repository-omr-standards/rules-and-procedures-for-the-official-model-repository)
(revision "6-Dec-2026: Allow CC0"), the
[OMR Specification](https://library.ldraw.org/documentation/official-model-repository-omr-standards/official-model-repository-omr-specification)
(revision "22-Nov-2023"; `ldraw.org/article/593.html` redirects there), the
[Contributor Agreement](https://library.ldraw.org/documentation/licenses-and-legal/ldraworg-contributor-agreement)
(2024-06-06), the [Legal Information](https://library.ldraw.org/documentation/licenses-and-legal/legal-information),
the Policies and Procedures, [CAreadme.txt](https://library.ldraw.org/library/official/CAreadme.txt),
`/updates`, `/omr`, `/omr/sets`, `/omr/set/6712` and both `robots.txt` files. Findings: issue #203.

**Parts library (fetched, when the user asks for it).** `ldraw.library_url`, default
`https://library.ldraw.org/library/updates/complete.zip`: the archive LDraw.org offers for download on its
[updates page](https://library.ldraw.org/updates), a documented download, not scraping. One file, only when the user
presses the button on the parts library page (advanced mode), kept packed as `ldraw/complete.zip` with
`CAreadme.txt`, the licence texts and every part's header unchanged. `LdrawPacker` copies parts with their whole
header (author, `!LICENSE`, `!HISTORY`) into a packed model; `tests/php/LdrawPackerTest.php` checks it.

> LDRAW.ORG PARTS LIBRARY AGREEMENT: CAreadme.txt […] licensed by the Creative Commons Attribution License 2.0
> (CC BY 2.0) and Creative Commons Attribution License 4.0 International (CC BY 4.0) as specified by the LDraw
> Contributor Agreement (CA). (CAreadme.txt §1)

> Given the following attribution is provided: 1. Name the creator 2. Provide a URL for the work 3. Name the
> license 4. Provide a URL for the license 5. Note whether the work has been modified (CAreadme.txt §2)

> Model files containing references only (the source code for the part may NOT be included in any form) to
> parts in the official LDraw Parts Library […] Anything else should be considered a Derivative work and an
> attribution would be required. (CAreadme.txt §4)

> The following line was originally used in the Parts Library and its use is considered to be depreciated.
> "CCAL version 2.0" should be read to mean CC BY 2.0. (CAreadme.txt §1)

The parts credit on the 3D pages names the library's authors, "CC BY 2.0 and CC BY 4.0" with links to both
licence texts, CAreadme.txt and LDraw.org.

**Official Model Repository (never fetched; linked, and imported by hand).**

> The OMR is named "official" because it contains only LDraw replicas of sets (and their submodels) released by
> the LEGO Group. (Rules)

> The OMR will only consider new models that contain the `0 !LICENSE Licensed under CC BY 4.0 : see CAreadme.txt`
> or `0 !LICENSE Marked with CC0 1.0 : see CAreadme.txt` statements […] All embedded parts will retain the
> original, unaltered part license line. Legacy and model updates will use `0 !LICENSE Licensed under CC BY 2.0
> and CC BY 4.0 : see CAreadme.txt` unless it is absolutely certain that the original author has agreed to release
> the model under the CC BY 4.0 license (Rules)

> By submitting work ("the Work") to The LDraw Organization ("LDraw.org"), the submitter ("the Author"), agrees
> to release the Work under the Creative Commons Attribution License 4.0 International License ("CC BY 4.0") […]
> or, at the Author's option, to the public domain via the Creative Commons CC0 Public Domain Dedication ("CC0").
> (Contributor Agreement, 2024-06-06)

> For the purposes of this license The Work is defined as the LDraw Parts Library (and all parts within it) and
> all items at the Official Model Repository (OMR) the CCAL 2.0 will be used. […]
> `0 !LICENSE Redistributable under CCAL version 2.0 : see CAreadme.txt` (legacy Contributor Agreement 4.2, 23-Oct-04)

> Should any person wish to use LDraw models for building instructions or other rendered images for sale or
> otherwise the LDraw SteerCo would appreciate that the items include due credit to reward the efforts of all
> those who have contributed to the library. (Legal Information)

> LDraw™ is a trademark owned and licensed by the Estate of James Jessiman (footer of every LDraw.org page)

What the pages do **not** say: nothing allows or forbids automated access, no rate is named, `robots.txt` of
library.ldraw.org allows everything (`User-agent: * / Disallow:`). There is **no API** (`/api` is 404), **no OMR
archive** (`/updates` offers only the parts library), and **no download address per set**:
`https://library.ldraw.org/omr/set/<number>` (e.g. `/omr/set/6712-1`) is an HTML page whose *Download* button is
an internal Livewire action (`mountAction('downloadModel', …)`, a session- and CSRF-bound POST keyed by an internal
model id); the site's own 3D view loads internal JSON from `/webgl/omr/<id>`. A program would have to drive that
private UI protocol, which LDraw.org has not offered as an interface. Decision (Philipp, 2026-12-10, #203):
**import by hand, no automated fetching, no backfill.**

What Studstash does about it:

- **Only a link.** With `omr.enabled` (off by default) the set page of a LEGO set shows *Find the 3D model on
  LDraw.org*, opening `https://library.ldraw.org/omr/set/<number>-<variant>` in a new tab, with a help text that
  says why this step is manual. The user downloads the `.mpd` there in the browser.
- **Import by hand** (advanced mode, upload or drag and drop, several models per set): the file is stored byte
  for byte; the header decides (`ModelLicense`). Accepted model licences: CC BY 4.0, CC0 1.0, "CC BY 2.0 and
  CC BY 4.0" and the legacy CCAL 2.0 (= CC BY 2.0). A model of the OMR (`0 !LDRAW_ORG Model`) without a licence
  line, or any other licence line in the model's own files, is refused with the reason. Parts embedded in an MPD
  keep their own, unaltered licence lines and do not decide. A file with neither line is the user's own model.
- **Attribution next to every model** (set page and 3D view), all read from the file: the creators (`0 Author:`),
  the licence with links to its text(s), "file not modified", and the work's page in the OMR.
- **Models fetched by earlier versions** (the automatic access of #42, removed in #203) stay: the licences are
  irrevocable. Their `model.txt` is completed once from the file's header; a licence the file does not name is not
  shown (the assumed "CC BY 4.0" of #42 is dropped), the credit says "licence unknown", and *Open in Studbench* is
  not offered for them. A leftover `ldraw/omr-sets.tsv` and `ldraw/omr.txt` of #42 are left in place and unused.
- `tests/php/NoScrapingTest.php` fails when code mentions library.ldraw.org other than the set link, the library
  archive and CAreadme.txt, or uses the OMR's internal addresses.

## Not used, and why

| Site | Why not |
| --- | --- |
| Brickset pages and `/ajax` | robots.txt disallows `/ajax`; old sets only have link-outs. The API v3 (own key) may come as a metadata source |
| BrickLink | the terms forbid robots and copying without permission |
| Lumibricks (`manuals.lumibricks.com`, #62) | reachable (2026-12-06: one page listing 258 PDFs), but the terms of service (`lumibricks.com/policies/terms-of-service`, "Intellectual Property") say "You may not reproduce or distribute any content without our written permission", with no exception for private copies. Lumibricks sets are added by hand with the PDF opened in the browser |
| Rebrickable pages | behind a Cloudflare challenge, robots.txt disallows the PDFs. The CSV dumps are the catalog (#18) |
| LDraw OMR, automated (`/omr/sets`, `downloadModel`, `/webgl/omr/`; #42 until #203) | no API, no archive and no download address for programs; the only way is the site's internal UI protocol, which LDraw.org has not offered (read 2026-12-10, above). Its models are imported by hand |

## Configuration

The catalog's set pictures (#217) are looked for at `catalog.pictures_base_url` (default
`https://cdn.rebrickable.com/media/sets`, env `STUDSTASH_CATALOG_PICTURES_BASE_URL`; the tests point it at the
simulator) for sets the catalog does not list yet.

```json
"http": { "timeout": 30, "delay_ms": 1000 },
"sources": {
  "archive_org": true,
  "archive_org_base_url": "https://archive.org",
  "brickinstructions": false,
  "brickinstructions_base_url": "https://lego.brickinstructions.com",
  "cobi": true,
  "cobi_shop_url": "https://cobi.com",
  "cobi_manuals": false,
  "cobi_base_url": "https://cobibricks.com",
  "cobi_manuals_base_url": "https://cobi.eu",
  "warn_days": 7
}
```

`warn_days` (#211): the status page warns when every lookup of a source in that many days found no
instructions, for at least two different sets (`0` switches the warning off). Each lookup adds a
line to `<data>/source-lookups.tsv` (time, source, set, `ok`/`none`/`fail`); lines older than 90
days are dropped.

Environment: `STUDSTASH_SOURCES_ARCHIVE_ORG`, `STUDSTASH_SOURCES_BRICKINSTRUCTIONS`, `STUDSTASH_SOURCES_COBI`, `STUDSTASH_SOURCES_COBI_MANUALS`, `STUDSTASH_SOURCES_WARN_DAYS`,
`STUDSTASH_HTTP_DELAY_MS`, and the `..._BASE_URL` keys (the tests point them at the simulator).

## Weekly check against the real sites

`.github/workflows/source-check.yml` runs every Monday (and on demand: Actions, "Source check",
Run workflow). `bin/source-check.php` looks up the reference sets in
`tools/source-check/references.json` on the real sites and checks, per reference, that a name is
found, that there are at least the expected number of PDFs, page scans and pictures, and that the
first PDF, scan and picture start like the real thing (a partial request, nothing large is
downloaded). The list has sets with several booklets (42115, 31099), new sets (42652, 71829), a large set
(10179), an old set that lego.com answers without instructions, and the old sets of the other two sources. It also checks the
opt-in scan source; that does not switch it on for anybody.

The run is red when a reference fails. `tools/source-check-report.sh` then opens ONE issue
"Source check failing: <source>" (label `area: sources`, assigned to the repository owner) with the
problems and the log, comments on it in every further red run, and closes it when the source is
green again; an open issue under the old title "Source check failed: <source>" is reused, so there
is never a second one. The results also go into the job summary of the run. (#211: the check had
been red for ten days without anyone noticing.) To add a reference, add a line to
the JSON file; keys are `source`, `set`, `label`, `name` (default true), `min_pdfs`, `min_scans`,
`min_images`, and `unavailable` (#207): something a source does not offer now, such as COBI's
manuals. Such a reference never fails the run; its note says "expected unavailable" or "available
again". COBI is checked with one normal reference for the shop's name and picture (4858) and its
manuals references marked `unavailable`. Locally: `php bin/source-check.php` (needs network; not part of the test suites).

## Adding a source

Implement `Source` (`name()` and `lookup(SetId): SourceResult`, throw `SourceException` with a
reason that makes sense to a user), add it to `SourceChain::fromConfig()` and to
`SourceChain::NAMES`, add its pages and files to `tools/source-sim/` including the failure paths,
test it, and describe what it fetches here.

## Source check result on the status page (#36)

`php bin/source-check.php --record <data folder>` (where the real sources can be reached) also writes
`<data>/source-check.txt`: a `checked:` line and one tab-separated line per reference
(`ok|FAIL`, source, set, label, problems). The status page shows it; the app never runs the check
itself. The weekly workflow does not write it (it runs outside your server).

## Rebrickable's terms for the CSV dumps (#192)

Checked 2026-12-08 on Rebrickable's downloads page (https://rebrickable.com/downloads/; the page
blocks scripted access, so it was read by hand and is not fetched by any code or workflow):

> You can use these files for any purpose, including commercial, provided you acknowledge Rebrickable as your source of data.

Automated downloads of the zipped CSV files are allowed **at most once a day**. Scraping their web pages is prohibited.

What Studstash does about it:

- **App**: every download of the dumps (the Catalog page's button, `bin/catalog.php scheduled|refresh`, the backfill
  that follows a refresh, `--force`) goes through `CatalogUpdater`, which downloads at most once per 24 hours per
  install. A failed attempt counts too. The time of the last download is `downloaded:` in the catalog's
  `meta.txt` (and `last-download.txt` next to it for attempts). A click inside the window answers HTTP 429 and says
  when the next download is possible. The "only when changed" check (HEAD) stays. A mirror or the test simulator
  (`catalog.base_url` not on rebrickable.com) is not limited.
- **CI**: `catalog-bench.yml` is the only workflow that downloads the real dumps. It runs once a day on a schedule
  and on manual dispatch (not on pull requests), caches the catalog by date with `actions/cache`, and the
  Arm job restores that cache instead of downloading again.
- **Acknowledgement**: the footer, the Catalog page, the Build tab, the README and `meta.txt` credit Rebrickable.
- **No scraping**: only the CSV dumps and pictures on `cdn.rebrickable.com`, and the API under `/api/v3/` with
  the user's own key are fetched. Pages of rebrickable.com are only links the user clicks.
  `tests/php/NoScrapingTest.php` fails when code mentions a rebrickable.com address in any other way.
