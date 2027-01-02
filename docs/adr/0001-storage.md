# 0001. Plain text files in one data folder, one folder per set

Date: 2026-12-06 · Status: accepted

## Context

Studstash keeps a household's brick collection: sets of several brands (#21), each with
instructions, pictures and text metadata, later a parts inventory (#19), tags (#20), a local catalog
from Rebrickable's CSV dumps (#18) and the configuration. Everything stays local. People look at, back up and
fix this data with a file manager, `grep` and a text editor, often on a NAS share (SMB/NFS), so the
format must be readable without the app. The collection is small (hundreds of sets); only the
catalog is large: Rebrickable's dumps are about 150 MB unpacked, `inventory_parts.csv` alone
about 135 MB, so it can never be loaded into memory as a whole.

Earlier versions wrote three layouts, all as `/downloads/<number>/` with only digits as name, and
those folders must keep working without manual steps:

| Version | Marker files | Title from |
| --- | --- | --- |
| v1 (API era) | `data.json` (lego.com search response) | `display_title`, `de-de` first; `data.json` also names the canonical PDFs, so duplicate language copies are hidden |
| v2 (scraper) | `name.txt` (+ `id.txt`, the raw HTML page, also stored as `<number>`) | `name.txt` |
| v0 (oldest) | none, only PDFs and pictures | raw HTML page if present, else `Set <number>` |
| any | `sold.txt` (ISO date) | sold marker |

## Decision

### Data folder

One data folder, `STUDSTASH_DATA_DIR` (falls back to `DOWNLOADS_DIR`, default `/downloads`):

```
<data>/
  studstash.txt                 storage format version: "format: 1"
  backfill.tsv                  what the backfill checked (#49): id, status, date, attempts, note
  source-lookups.tsv            every lookup of a source (#211): time, source, set, ok|none|fail; 90 days
  recheck.tsv                   sets without instructions that are asked for again (#212): id, since, last, next, checks
  recheck.txt                   key: value, the one-time migration of #212 and the last recovery handled per source
  cobi-manuals-probe.txt        key: value, the last monthly look whether COBI's manuals are back (#207)
  config.json                   configuration, every key with its value
  sets/<brand>/<number>/        one folder per set
    set.txt                     metadata (key: value)
    parts.tsv                   parts inventory from the catalog (#19), optional
    parts-adjust.tsv            manual corrections to it (#47), optional
    missing.tsv                 missing or lost parts (#26), optional, same columns + note, date
    *.pdf, *.png, *.jpg         instructions, their thumbnails, pictures
  loose-parts/<lot>.tsv         parts not tied to a set (#47)
  loose-minifigs/<slug>/        minifigures not from a set (#47): minifig.txt, parts.tsv, photo
  tags/<group>.txt              tag groups and their values (#20)
  bins/<slug>.txt               storage bins and what goes in them (#45)
  mocs/<slug>.tsv               parts lists of MOCs and other designs the user imported (#22)
  brands/<brand>.txt            brands added by the user (#21), optional
  catalog/rebrickable/          catalog dumps (#18)
  cache/                        derived data, safe to delete (part pictures, buildable results)
  locks/                        lock files
  <number>/                     a folder of an earlier version, until it is migrated
```

Names starting with `.` and Synology's `@eaDir` are never sets. Downloads write into a hidden
`sets/<brand>/.tmp-*` folder first.

### Set identity

A set is `<brand>/<number>`, for example `lego/31099`, `lego/6080-1`, `nanoblock/NBH-123`,
`blocki/KB0123`, `custom/grandmas-castle`. This string is the id in URLs, forms, logs and in
`set.txt`, and the relative folder under `sets/`.

- `brand`: lower-case slug `[a-z][a-z0-9-]{0,31}`. Built in: `lego`, `nanoblock`, `blocki`, `cobi`,
  `mouldking`, `custom`; more in `brands/`.
- `number`: `[A-Za-z0-9][A-Za-z0-9_-]{0,63}` (no dots, no slashes, so it can never leave its
  folder). For LEGO: digits with an optional variant, `^[0-9]{1,8}(-[0-9]{1,3})?$`. A folder
  without a variant (`31099`) stays without one; #16 adds variants where the user picks one.
  Variants are different sets (`375-1` and `375-2` have different contents), so `lego/375-1` and
  `lego/375-2` are two folders; `lego/375` means "variant not known" and the catalog links use
  `-1` for it.
- A bare number typed by the user (`31099`) means `lego/31099`.

### `set.txt`

UTF-8 text, one `key: value` per line, keys `[a-z_]+`, values on one line (line breaks in input
are collapsed to spaces). A key may repeat to form a list. Lines starting with `#` are comments.
Unknown keys are kept when the app rewrites the file, so newer and hand-made keys survive.

```
id: lego/31099
brand: lego
number: 31099
name: Propeller Plane
year: 2019
theme: Creator 3-in-1
pieces: 128
image: 31099_Prod.jpg
instruction: 6308552.pdf
instruction: 6308553.pdf
source: lego.com
source_url: https://www.lego.com/en-us/service/building-instructions/31099
added: 2026-12-06
updated: 2026-12-06
quantity: 1
sold: 2026-09-28
tag: location=Basement
tag: status=Built
migrated_from: data.json
```

- `instruction` lists the instructions to show, in order. Without it every PDF in the folder is
  shown (sorted naturally); this is how hand-copied PDFs keep appearing. Listed files that are
  missing are skipped; when none of them exists, all PDFs are shown.
- `extra_booklet` (#211, optional, repeatable) names an instruction that is an extra booklet
  (additional information from lego.com, not building steps); the set page and the viewer call it
  "Extra booklet". Folders without it show every booklet as "Booklet N", as before.
- A thumbnail is the picture with the PDF's base name (`6308552.png`).
- `image` names the main picture; without it the picture is found by name (`<number>_Prod*`,
  `*Prod*`, `*WEB_PRI*`, `<number>_Box1*`). Since #217 `image_source` says where it came from
  (`rebrickable`, `lego.com`, `lego.com box`, `by hand`, or the source's name) and `image_url` the
  address it was fetched from; the Rebrickable catalog's set picture is `catalog-image.png`/`.jpg`.
  `image_chosen: <date>` marks a main picture chosen by hand on the set page: downloads and the
  migration never change it. `added_picture` (repeatable) names the pictures added by hand
  (`added-<date>-<time>-<n>.png`). Every picture in the folder except booklet covers and page scans
  shows in the set page's gallery.
- `shop_url` (#217) is the set's LEGO shop page, `https://www.lego.com/<locale>/product/<number>` or
  the full address the person put in; Studstash only links to it.
- `quantity` is the number of copies owned (#29), 1 when missing. Copies of one set share one
  folder; their instructions are the same. Corrections in `parts-adjust.tsv` count once, for all copies
  together.
- `sold` is present only for sold sets; its value is the date. It applies to all copies; selling
  one of several copies lowers `quantity` instead.
- `source` records where the instructions came from (#15): `lego.com`, `archive.org`,
  `brickinstructions.com`, or `manual` for sets added by hand; `source_url` is the page. A set that
  no source has instructions for gets `instructions_missing: <date of the check>` instead of
  failing, and keeps its name and pictures. When instructions come later for such a set (#212),
  `instructions_arrived: <date>` replaces it (a record only: the card's "New instructions" badge was removed in #228). Page scans (`scan-001.jpg`, ...) are made into
  `scans.pdf` with the first page as `scans.jpg`, and `scan_pages` counts them.
- Brands without an online catalog (most non-LEGO brands, #21) are added by hand: the add dialog
  creates the folder and `set.txt` and stores uploaded PDFs or photos of a paper booklet as
  instructions (`instruction` lines in upload order) and a picture (`image`). Nothing else differs
  from downloaded sets.
- Text that is longer than a line (notes, descriptions) goes into its own file, `notes.txt`.

`grep` works as expected: `grep -l "^theme: Technic" sets/*/*/set.txt`, `grep -c "^sold:"
sets/*/*/set.txt`, `grep -l "^tag: location=Basement" sets/*/*/set.txt`.

### `parts.tsv` (#19)

Tab-separated with a header line, one line per part and colour, Rebrickable numbering (the catalog
maps other numbering):

```
# source: rebrickable
# set: 6080-1
# version: 1
# versions: 1
# catalog: 2026-12-06T07:12:00Z
part	color	quantity	spare	kind
3001	4	2	0	part
3001	4	1	1	part
fig-001234	-	1	0	minifig
```

The `# key: value` lines say where the list came from: the source, the catalog set, the
inventory version used and the versions the catalog has, the catalog date. The catalog's latest
version is used unless `set.txt` names another with `inventory_version: <n>`. The sets in a
multipack are expanded into their parts. Readers find the columns by the header line and skip
lines they cannot read.

`kind` is `part` or `minifig`. `color` is the Rebrickable colour id (`-` for minifigures). Parts of
non-LEGO brands carry their brand's numbers and stay separate in the parts library (#21).
`parts.tsv` is only ever written from a source (catalog, BrickLink, PDF parts list) and may be
replaced by a refresh, so nothing typed by a person goes into it.

### Manual part corrections, loose parts and minifigures (#47)

Corrections a person makes live in files that no import touches, with the same columns as
`parts.tsv` plus a free-text `note`:

- `sets/<brand>/<number>/parts-adjust.tsv`: signed changes to one set's inventory. A negative
  `quantity` removes parts (spares given away, a part lost for good), a positive one adds extra
  parts; a line with `spare` `0` and the spare's part keeps a spare as a normal part.

  ```
  part	color	quantity	spare	kind	note	date
  3001	4	-1	1	part	spare given away	2026-12-06
  3023	15	4	0	part	extra plates	2026-12-06
  ```

  The files a person edits through the app carry a `date` column with the day of the change.
  `spares: no` in `set.txt` leaves the set's spare parts out of the parts library (they count by
  default).

- `loose-parts/<lot>.tsv`: parts bought on their own (Pick a Brick, BrickLink orders, bulk lots),
  one file per lot named by the user (`loose-parts/2026-11-pick-a-brick.tsv`), with an optional
  `# key: value` header for `name`, `date`, `source` and `brand` (default `lego`).

- `loose-minifigs/<slug>/`: a minifigure not from a set (a LEGOLAND Minifigure Factory figure, a
  single bought figure). `minifig.txt` in the `set.txt` format with `name`, `catalog` (the
  Rebrickable `fig-…` number when it is a catalog figure, empty for a custom one), `quantity`,
  `photo` (a picture in the folder, optional), `source`, `date` and `note`; an optional
  `parts.tsv` lists its pieces. The slug follows the rules of a set number.

  ```
  name: Astronaut with my name
  catalog:
  quantity: 1
  photo: front.jpg
  source: LEGOLAND Minifigure Factory
  date: 2026-08-14
  ```

  `lost: <n>` (#31) says how many of them are lost; they no longer count. A figure from a set is
  marked lost through the set's `missing.tsv` (a `minifig` line).

### Missing and lost parts (#26)

`sets/<brand>/<number>/missing.tsv` lists the parts of a set that are missing or lost, in the
columns of `parts-adjust.tsv` (`part color quantity spare kind note date`). Each line names one
line of the set's `parts.tsv` (part, colour, spare, kind) and how many of it are missing, for all
copies together (at most the line's quantity times `quantity`); a minifigure line means the
whole figure. A set with lines there is incomplete. Lines with a quantity of 0 or less are
ignored, a catalog refresh never touches the file, and sets without it are complete, so sets of
earlier versions need no migration.

```
part	color	quantity	spare	kind	note	date
3001	4	2	0	part		2026-12-06
fig-000001	-	1	0	minifig		2026-12-06
```

The house-wide parts library is the sum over all sets without `sold` of
`parts.tsv` × the set's `quantity` + `parts-adjust.tsv` − `missing.tsv`, plus all `loose-parts/*.tsv`, plus the
`parts.tsv` of every loose minifigure × its `quantity` (a catalog figure without one uses the
catalog's inventory);
negative totals count as zero. A computed copy may be kept in `cache/`. Everything stays
grep-able: `grep -P "^3001\t4\t" sets/*/*/parts*.tsv loose-parts/*.tsv
loose-minifigs/*/parts.tsv`.

### MOCs (#22)

`mocs/<slug>.tsv` holds the parts list of a MOC or a third-party set the user imported from a
Rebrickable CSV or BrickLink XML file, in the `parts.tsv` format with `# name`, `# source` and
`# date` lines. It is compared with the parts library like a catalog set (ADR 0005).

### Storage bins (#45)

`bins/<slug>.txt` per bin, in the `set.txt` format: `name`, `location`, `note` and what goes in,
one rule per line (a key may repeat):

```
name: Red
location: Shelf 2, left
part: 3001 4
category: 11
color: 4
other: yes
```

`part: <number>[ <colour>]` is a part in any or one colour, `category: <id>[ <colour>]` a
Rebrickable part category, `color: <id>` every part of a colour, `other: yes` everything no
other bin takes. A part goes into the bin whose rule fits it most closely (part and colour, part,
category and colour, category, colour, other); on a tie the first bin by name. The suggested
sorting scheme only creates bins that do not exist yet (by name) and never changes a bin.
`grep -l "^color: 4$" bins/*.txt` finds the bins of red parts.

### Tags (#20)

`tags/<group>.txt` per tag group, the file name is the group's slug:

```
name: Location
mandatory: yes
value: Basement
value: Kid 1
```

A set carries `tag: <group>=<value>` lines in `set.txt`. Renaming a value rewrites the sets that
use it (under the lock below).

### Configuration

`config.json` in the data folder holds the whole configuration, grouped in sections:

```json
{
  "lego": { "locale": "de-de", "base_url": "https://www.lego.com" },
  "http": { "timeout": 30, "delay_ms": 1000 },
  "sources": { "archive_org": true, "brickinstructions": false },
  "uploads": { "max_mb": 100 },
  "backfill": { "enabled": true, "delay_ms": 2000, "retry_days": 30 },
  "log": { "file": "/var/log/studstash.log" },
  "web": { "public_prefix": "/downloads" }
}
```

- The first start writes the file with every key and its default; a newer version adds its new keys
  with their defaults and keeps the values and unknown keys already there.
- Optional features (labeler integration #35, admin PIN #14 as `admin.pin`, empty by default,
  catalog refresh #18) get their own
  section, switched off by default, and are switched on and configured there.
- An environment variable `STUDSTASH_<SECTION>_<KEY>` (for example `STUDSTASH_LEGO_LOCALE`)
  overrides a single key; it is not written to the file. The variable names of earlier versions
  (`LEGO_LOCALE`, `LEGO_LOG_FILE`) still work as fallbacks.
- Only the data folder itself comes from the environment (`STUDSTASH_DATA_DIR`, falling back to
  `DOWNLOADS_DIR`), because the file lives in it.
- Changes in the advanced UI are written back atomically; keys overridden by the environment are
  shown read-only there.
- JSON instead of `key: value` because the configuration is nested and typed (numbers, booleans,
  lists); it is still one readable, hand-editable file. A file that does not parse is left
  untouched and the defaults are used, with an error in the log.

### Catalog dumps (#18)

`catalog/rebrickable/` holds the unpacked CSV files (`sets.csv`, `themes.csv`, `parts.csv`,
`colors.csv`, `inventories.csv`, `inventory_parts.csv`, `inventory_minifigs.csv`, `minifigs.csv`,
`elements.csv`, `part_categories.csv`, `inventory_sets.csv`), a `meta.txt` (download date, `Last-Modified` and row
count per table) and `index/` with lookup files built after the download, so lookups need
neither a database nor reading the whole dump: a lookup reads one index file of a few hundred
KB. A refresh downloads into
`catalog/.tmp-rebrickable-*`, checks the files, then swaps the folders by rename and deletes the
old one; a failed refresh leaves the previous catalog in place. The index layout and the
measurements on the full dump are in [0002](0002-catalog-index.md).

### Writes and locking

- Every file is written atomically: write `<file>.tmp-<random>` in the same folder, flush, then
  `rename()` over the target. A reader sees the old or the new file, never half of one.
- A new set is downloaded into `sets/<brand>/.tmp-<number>-<random>/` and renamed into place when
  its `set.txt` is written, so a broken download never shows as a card. A download for an existing
  set writes its files into the set folder and updates `set.txt` last, keeping the user's name,
  `sold`, tags and `added`.
- Read-modify-write of a set (rename, sold, tags, download) holds an exclusive `flock()` on
  `locks/<brand>/<number>.lock`; the migration holds `locks/migrate.lock`. Locks are advisory and
  per host; that is enough for one Studstash container per data folder, which is the supported
  setup.

### Old folders

Migration runs at container start (`bin/migrate.php`, logged) and is idempotent. For every
top-level folder whose name is a LEGO number and that contains `data.json`, `name.txt` or at least
one PDF or picture:

1. It writes `set.txt` into the old folder: `name` from `name.txt`, else `data.json`, else the raw
   HTML page, else `Set <number>`; `sold` from `sold.txt`; the canonical PDFs of `data.json` as
   `instruction` lines (duplicate language copies stay on disk but are not shown);
   `added` from the folder's modification date; `migrated_from`.
2. It renames the folder to `sets/lego/<number>/`. When the target exists or the rename fails
   (permissions, another file system), the folder stays where it is and the error is logged.

The old marker files (`data.json`, `name.txt`, `id.txt`, `sold.txt`, the raw page) are kept, never
deleted, but no longer read once `set.txt` exists. Until a folder is migrated, the app reads it
in place with the rules of its version, so nothing disappears when the migration could not run;
a change to such a set writes `set.txt` into the old folder.

## Consequences

- The data folder is self-describing: a person can read, back up, grep and repair it, and a set
  folder can be copied between installations.
- Several brands, variants and custom sets fit without special cases; folder names never come from
  free text.
- Downloaded file URLs move from `/downloads/<number>/…` to `/downloads/sets/lego/<number>/…`;
  bookmarks to single PDFs of earlier versions break once a set is migrated.
- Going back to an earlier version after the migration hides the migrated sets from it (they are
  no longer at the top level) but loses nothing; moving the folders back restores them.
- No database: listing reads one small file per set, fine for thousands of sets. The catalog is
  the only large data and gets prebuilt index files instead (#18).
- `flock()` is unreliable on some network file systems. With one container per data folder the
  locks only order requests of that container, where they work.
