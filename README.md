<p align="center"><img src="docs/branding/icon.svg" alt="Studstash icon" width="96"></p>

<h1 align="center">Studstash</h1>

Studstash keeps the building instructions of your brick sets on your own disk. Type a set number,
and it downloads the PDF booklets and the product picture; then you browse, search and open them
from a simple picture grid, on any device in your home network. It is for families and collectors
who want the manuals at hand when the paper booklet is gone, and who do not want an account, a
cloud or a database for that.

Everything is stored as plain folders and text files on a volume you choose. You can copy, back up,
rename or delete sets with normal file tools, and nothing else holds your data.

> Studstash is an independent open-source project. It has no relation to the LEGO Group, Nanoblock
> (Kawada), Blocki or any of the sites it fetches from, and is neither endorsed nor supported by
> them. Brand names only say which brick systems and sources it works with.

**Works with:** LEGO building instructions today. Other brick systems (Nanoblock, Blocki, Cobi and
more) are planned, see below.

## What it does today

- **Add a set with the + button.** Type the number from the box and press *Download*: Studstash
  fetches the PDF instructions, thumbnails and a picture of the built set (from the local catalog
  when it has one, else from lego.com, the box only as a last resort), while the page stays locked so
  nothing else happens in between; the new set is then highlighted in the grid. Several numbers,
  separated by spaces or commas, work too. If a number is wrong or not found, the box says so in
  plain words and keeps what you typed.
- **Read the instructions in the page.** Tap a booklet on a card and it opens in a built-in
  viewer that fills the whole screen: the controls are translucent overlays that fade out and come
  back with a tap in the middle. Turn pages with the arrows on the edges, a tap on the left or right
  third, a swipe on a phone or tablet, or the arrow keys; double-tap in the middle to switch between
  the whole page and the page width, pinch to zoom, and show two pages side by side in landscape. A
  full-screen button and (on HTTPS or `localhost`) a screen that stays on while you build. The viewer remembers the page you were on, for
  each set and in each browser, and offers to start over. It works offline (the viewer is part of
  the image, nothing is loaded from the internet), also for booklets made from page scans. *Download
  PDF* is in the viewer and in the card menu.
- **Backup and restore** (footer link *Backup*): one click downloads all your data as a zip: sets,
  parts lists and corrections, loose parts and minifigures, tags and the settings (never the admin
  PIN); PDFs and pictures only when you ask for them. In advanced mode the same page restores such a
  zip: it is checked first, nothing is written before you confirm, and files that differ from yours
  are only replaced when you say so. The data folder is plain files, so copying it with a file manager
  works too.
- **Install it on a phone or tablet** (a web app, no store): add Studstash to the home screen and
  the pages and instructions you opened before keep working without a network at home. Installing
  needs HTTPS, so put a reverse proxy in front for phones; see [docs/pwa.md](docs/pwa.md). Everything else works over plain http on your home network
  (a CI test opens the app on an insecure address, not only on localhost).
- **Browse and search.** A grid of cards with live search by number or name.
- **Pictures of a set.** The set page shows every picture of a set: the main one (a picture of the
  built set, credited when it is Rebrickable's) and the others, such as the box. A *LEGO shop page*
  button opens the set in LEGO's shop in a new tab. In advanced mode you can make any picture the main
  picture (Studstash never changes that choice again), add pictures by choosing, dropping or pasting
  them (for example a picture copied from the shop page), and replace the shop address with the full
  one you ended up on.
- **Rename a set** (saved in `name.txt`) and **mark it as sold** (saved in `sold.txt`). Sold sets
  are hidden unless you switch on *Show sold sets*.
- **Parts library** (*Parts* page): every part of the sets you own and have not sold, counted per
  part and colour, with picture, colour, category and the sets it comes from; search, filter by
  colour, category or set, and export as a Rebrickable CSV or BrickLink XML list. Parts lists come
  from the catalog (`parts.tsv` in each set's folder), also for sets you had before.
- **Copies of a set**: a set's page (linked from the parts library) shows its parts list and how
  many copies you own; with two copies its parts count twice in the parts library.
- **Corrections and loose parts**: on a set's page choose whether its spare parts count and add
  or remove parts (lost, given away, extra); the *Loose parts* page keeps parts bought on their own
  (Pick a Brick, BrickLink orders, imported from a BrickLink XML or Rebrickable CSV file); name,
  source, date and note of a lot can be changed afterwards. Loose minifigures live on the
  *Minifigures* tab (below). All of it counts in the parts library and stays in plain text files
  a catalog update never touches.
- **Minifigures** (*Minifigures* tab of the parts page): every minifigure in the house, from your
  sets and loose ones, with pictures and where each came from; search, filter, and mark the lost
  ones, which then no longer count in the parts library.
- **Bins** (*Bins* tab of the parts page): Studstash suggests how to sort your parts (by colour,
  by category, or by category and colour, depending on how many you have) with the expected fill
  of each bin, creates those bins for you, and lets you describe your own (name, place, which
  parts, categories or colours go in). *Find a part* shows which bin a part belongs in, and a
  set's parts list shows the bin of every part.
- **What can I build?** (*Build* tab of the parts page): the sets of the catalog that your parts
  make, complete or with up to N pieces missing, optionally in any colour and including the sets
  you own, with what is missing and a wanted list per set. Books, gear, parts packs, minifigure
  packs and sets under 30 pieces are left out unless you ask for them. Count only the parts of the sets
  with a tag, or allow substitute parts (other moulds, prints, alternates). Import the parts list of a
  MOC or a third-party set (Rebrickable CSV or BrickLink XML) to compare it the same way. All offline.
  Studstash never fetches MOC data from Rebrickable (their terms forbid automating it).
- **Parts from a photo** (opt-in, advanced mode): on a loose minifigure with a photo, *Suggest
  parts from photo* cuts the picture into hair or headgear, head, torso, legs and accessory (boxes you
  can move and resize), sends only those pieces to [Brickognize](https://brickognize.com) when you
  press *Send*, and offers the matching catalog parts in the colour that fits; one tap adds a part.
  Printed parts need your Rebrickable API key to be found in the catalog; otherwise a region offers a
  catalog search and Google Lens. Off by default (section `photo_parts`).
- **Missing parts**: lost a part? Press *Missing* next to it on the set's page. The set shows as
  incomplete, the parts library stops counting the part, and the *Missing* tab of the parts page
  lists every incomplete set with a combined wanted list to download (BrickLink XML or
  Rebrickable CSV).
- **Local catalog** of sets, parts, colours and minifigures from Rebrickable's free downloads,
  fetched on the *Catalog* page (link in the footer) and kept on your server. It fills in the
  year, theme and piece count of your sets, including sets you had before; names you gave a set
  stay as they are.
- **Links** from each card to the set's pages on LEGO.com, BrickLink, Brickset and Rebrickable.
- **Delete a set** after a confirmation, which removes its folder.
- **Six languages:** English, German, Spanish, French, Hindi and Chinese, chosen from your
  browser's language or the language switcher.
- **No duplicate booklets** when the same instructions exist for several regions.
- **Log view** with the last output of the downloader, and an empty page that tells you what it
  sees when the downloads folder is missing or unreadable.

- **Add a set by name.** Do not know the number? Type the name, for example *castle*, and tap
  your set among the pictures (needs the local catalog).
- **Tags.** Sort your sets with your own tag groups, for example *Location* (living room, kids
  room) or *Status* (built, in the box), and filter the grid and the parts pages by them (for example only the parts in the kids room). A group can be required for
  new sets; the add dialog then asks for it with big buttons.
- **Sets in 3D.** A set with an LDraw model gets *View in 3D* on its page: turn it with a finger or
  the mouse, zoom, and build it up step by step. A set can have several models (the main model and
  its alternates, or your own). In advanced mode you add `.mpd`/`.ldr` files on the set page, by
  choosing them or dropping them on the 3D box. Models of official sets come from the
  [LDraw Official Model Repository](https://library.ldraw.org/omr): with the option `omr.enabled`
  (off by default) the set page has a button *Find the 3D model on LDraw.org* that opens the set's page
  there; you download the `.mpd` in your browser and add it. This step is by hand because LDraw.org
  offers no download for programs, and Studstash never downloads from it by itself. Studstash keeps
  the file unchanged and shows its credit (the authors, the licence named in the file, the OMR page);
  a model of an official set without a licence that allows it (CC BY or CC0) is refused with the
  reason. Models need the LDraw parts library (about 140 MB), downloaded on the *3D parts library*
  page (`ldraw.php`) when you ask for it. Everything is drawn on your server's copy, nothing is
  loaded from the internet when you look at a model. With Studbench connected (see `integrations`
  below), each model also gets *Open in Studbench*.

- **Labels for bins and set boxes** (optional, off by default). Switch them on in `config.json`
  (section `labeler`) and, in advanced mode, every bin and every set page gets a *Label* button: a
  preview with the bin's name, place and contents (or the set's number, name and tags), printed
  through a [Labeler](https://github.com/PhilippMundhenk/labeler) on a Brother P-touch or QL
  printer, or as a PDF sheet of 3 × 8 labels (70 × 37 mm) for any printer. While they are off, no
  label button appears anywhere.

- **COBI sets** download like LEGO sets: type `cobi/` and the number (for example `cobi/4858`);
  the name and the box picture come from COBI's shop on cobi.com. COBI offers no manuals online
  since December 2026, so their download is switched off (`sources.cobi_manuals`); add the PDF or
  photos of the booklet with *Add by hand* (brand COBI, the set's number). Studstash looks once a
  month whether the manuals are back and says so on the status page.
- **Other brands and your own booklets.** In advanced mode, *Add by hand* takes a set of any
  brand with its name, PDFs or photos of the booklet pages and a picture of the box. A brand
  filter appears once there is more than one brand.

## Planned

Studstash is growing from a downloader into a local collection manager: adding sets from the
page, simple mode for children, more sources, a local catalog, parts lists, tags and other brick
brands. None of this is built yet. The plan and its status are in
[issue #1](https://github.com/PhilippMundhenk/studstash/issues/1).

## Quick start

Save as `docker-compose.yml`:

```yaml
services:
  studstash:
    image: ghcr.io/philippmundhenk/studstash:latest
    ports:
      - "8080:80"
    environment:
      - UID=1000            # user id that owns the folder below
      - GID=1000            # group id that owns the folder below
      # - LEGO_LOCALE=de-de # region used for lego.com downloads
    volumes:
      - ./sets:/data        # your sets live here, as plain folders (an old /downloads mount keeps working)
    restart: unless-stopped
```

```sh
docker compose up -d
```

Open <http://localhost:8080> (or the address of the machine that runs it). The image is named like
the repository: `studstash`.

### Switching from the old image name

Until the old name is removed (see the deprecation note in the [CHANGELOG](CHANGELOG.md)), the image is also
published as `ghcr.io/philippmundhenk/legoinstructionsdownloader`. If your compose file or `docker run`
still uses it, change only the image line and restart:

```diff
-    image: ghcr.io/philippmundhenk/legoinstructionsdownloader:latest
+    image: ghcr.io/philippmundhenk/studstash:latest
```

```sh
docker compose pull && docker compose up -d
```

Your data folder, configuration and environment variables stay exactly as they are. The old name stops
receiving new versions after the deprecation date given in the changelog; a container started from it prints
a notice in its log until you switch.

Do not expose the page to the internet: it has no login. Use your home network or a VPN, see
[SECURITY.md](SECURITY.md).

### Settings

| Variable | Default | Purpose |
|---|---|---|
| `STUDSTASH_DATA_DIR` | `/data` | Where sets are stored inside the container (old name: `DOWNLOADS_DIR`). A volume mounted at the old `/downloads` is used when this is not set |
| `STUDSTASH_LOG_FILE` | `/var/log/studstash/studstash.log` | The log shown by *View log* (old name: `LEGO_LOG_FILE`) |
| `STUDSTASH_LEGO_LOCALE` | `de-de` | Region for lego.com (old name: `LEGO_LOCALE`) |
| `UID` / `GID` | `1000` | User the web process runs as; it should own the mounted folder. The web server never runs as root; `docker run --user N:N` works too |
| `STUDSTASH_PORT` | `80` | Port inside the container (only needed when `--user` is used on a host that blocks low ports) |

The old names still work when the new one is not set. Every other setting lives in `config.json`
in the data folder, written with all keys and defaults on the first start; an environment
variable `STUDSTASH_<SECTION>_<KEY>` overrides a single key. Folders created by earlier versions
keep working.

The sources of instructions (section `sources`, or `STUDSTASH_SOURCES_<KEY>` variables; all keys in
[docs/SOURCES.md](docs/SOURCES.md#configuration)):

| Key | Default | Purpose |
|---|---|---|
| `archive_org` | `true` | Look for old sets on archive.org when lego.com has no instructions |
| `brickinstructions` | `false` | Page scans from brickinstructions.com (opt-in) |
| `cobi` | `true` | Names and box pictures of COBI sets from the shop on cobi.com (its sitemap, at most once a day) |
| `cobi_manuals` | `false` | COBI's manuals; off because COBI offers none online since December 2026 (#207). The status page says when they may be back |
| `warn_days` | `7` | The status page warns when a source found no instructions for any set looked up in this many days (a changed site, #211); `0` = never |

Sets without instructions are asked for again (section `recheck`, or `STUDSTASH_RECHECK_<KEY>` variables, #212):

| Key | Default | Purpose |
|---|---|---|
| `enabled` | `true` | Check sets without instructions again through the download queue, at most once a day per set; the status page lists them with a *Check again now* button |
| `daily_for_days` | `14` | Every day for this many days after the first failed lookup |
| `weekly_for_days` | `90` | Then every week until this many days, then every month |

The local catalog is configured in `config.json` in the data folder (section `catalog`, or
`STUDSTASH_CATALOG_<KEY>` variables):

| Key | Default | Purpose |
|---|---|---|
| `refresh_days` | `0` | Update the catalog automatically every this many days; `0` only when you press *Update catalog* |
| `backfill` | `true` | Fill in year, theme and piece count of sets from the catalog |
| `base_url` | `https://cdn.rebrickable.com/media/downloads` | Where the CSV dumps come from |
| `pictures_base_url` | `https://cdn.rebrickable.com/media/sets` | Where the set picture of a set the catalog does not list yet is looked for (`<number>-<variant>.jpg`, #217) |

The catalog takes about 18 MB to download and about 200 MB on disk (`catalog/rebrickable/`).

The 3D models (section `ldraw`, or `STUDSTASH_LDRAW_<KEY>` variables):

| Key | Default | Purpose |
|---|---|---|
| `library_url` | `https://library.ldraw.org/library/updates/complete.zip` | Where the LDraw parts library comes from (about 140 MB, kept packed in `ldraw/`) |

Models of official sets (section `omr`, or `STUDSTASH_OMR_<KEY>` variables), off by default:

| Key | Default | Purpose |
|---|---|---|
| `enabled` | `false` | Show *Find the 3D model on LDraw.org* and its help text on the page of a LEGO set (advanced mode). Only a link: Studstash never fetches from LDraw.org's model repository. See [ADR 0009](docs/adr/0009-omr-by-hand.md) |

Labels (section `labeler`, or `STUDSTASH_LABELER_<KEY>` variables), off by default:

| Key | Default | Purpose |
|---|---|---|
| `enabled` | `false` | Show the *Label* buttons (advanced mode) and the PDF label sheet |
| `url` | `""` | The Labeler that prints, e.g. `http://192.168.1.20:8631`; empty: PDF sheet only |
| `token` | `""` | The Labeler's access token, if it has one (never in backups) |
| `printer` | `""` | The id of one of several printers of that Labeler |

BrickLink part numbers from Rebrickable's API (section `rebrickable`, or `STUDSTASH_REBRICKABLE_<KEY>` variables), off by default; no MOC data is ever requested:

| Key | Default | Purpose |
|---|---|---|
| `api_key` | `""` | Your own free API key from rebrickable.com (your account's API page). Never shown again, logged or put in backups |
| `base_url` | `https://rebrickable.com` | Rebrickable's address (the tests point it at the simulator) |

Part suggestions from a photo (section `photo_parts`, or `STUDSTASH_PHOTO_PARTS_<KEY>` variables), off by default.
When on, the pieces of a photo you send go to Brickognize, whose terms let it keep them and train
with them:

| Key | Default | Purpose |
|---|---|---|
| `enabled` | `false` | Show *Suggest parts from photo* on loose minifigures with a photo (advanced mode) |
| `base_url` | `https://api.brickognize.com` | Brickognize's address (the tests point it at the simulator) |
| `timeout` | `20` | Seconds to wait for an answer |
| `delay_ms` | `1000` | Pause between two requests to Brickognize |

Studbench by address (section `integrations`, or `STUDSTASH_INTEGRATIONS_<KEY>` variables), off by default. Studbench
([the 3D building app](https://github.com/PhilippMundhenk/studbench)) runs on its own address; to let it read your parts
and send a MOC parts list, put its address here and set the same address (`studstashUrl`) and token in Studbench.
Only your own data moves, between your own two apps; nothing is fetched from other sites:

| Key | Default | Purpose |
|---|---|---|
| `studbench_origins` | `[]` | Addresses of Studbench, exactly as the browser shows them (`http://192.168.1.20:8080`; in the environment, separated by commas). Empty: off |
| `studbench_url` | `""` | The address the links to Studbench (*Open in Studbench*) open, for example the public `https://` one when several are allowed. Editable on the settings page (shown read-only when `STUDSTASH_INTEGRATIONS_STUDBENCH_URL` sets it). Its address is allowed automatically. Empty: the first of `studbench_origins` |
| `studbench_token` | `""` | A password that Studbench sends with the MOC import. Never shown again, logged or put in backups |

Allowed addresses may read `parts-export.php` (`format=json` gives `part`, `color`, `quantity`, `missing`; `tag=`
filters; CSV and XML work too), a set's 3D model files (`model-api.php?action=file&id=<set>&n=<model>`, the link
*Open in Studbench* sends it as `?open=<address>`) and send `parts-api.php?action=moc_import` (a multipart `file` plus `name`, header
`X-Studstash-Token`). No other page or action answers them. Plain `http` on the LAN works. See
[ADR 0008](docs/adr/0008-studbench-integration.md).

The menu in the top bar switches the theme (light, dark, or the system's setting) and the
language. `?lang=en|de|es|fr|hi|zh` forces the language. Cookies remember the choices: `theme`,
`lang` and `show_sold` (*Show sold sets*).

### Simple and advanced mode

The page starts in **simple mode**, made for children: add a set with the **+** button, browse,
search and open the instructions. Nothing in simple mode deletes or changes a set, and the server
refuses such requests too. **Advanced mode** (*Menu, Mode, Advanced*) adds the menu on each card
(rename, mark as sold, delete, links to catalog sites) and *Show sold sets*. The choice is kept
per browser.

*Menu, Settings* (advanced mode) shows and changes every setting of `config.json`, including the
admin PIN. To keep children out of advanced mode, set an admin PIN in `config.json` in the data folder
(`"admin": { "pin": "2468" }`) or with `STUDSTASH_ADMIN_PIN`. Switching to advanced mode then asks
for it; changing the PIN sends every browser back to simple mode. The PIN only guards the page in
your home network; it is no replacement for keeping Studstash off the internet.

## Screenshots

| Light | Dark |
| --- | --- |
| ![The collection in light mode](docs/screenshots/collection-light.png) | ![The collection in dark mode](docs/screenshots/collection-dark.png) |

More, also on a phone, in [docs/screenshots.md](docs/screenshots.md).

## Your data on disk

One folder per set, named after the set number:

```
sets/
  31099/
    name.txt          your own name for the set (wins over the downloaded one)
    sold.txt          present when the set is sold; contains the date
    31099_Prod.jpg    product picture
    6308552.pdf       building instructions
    6308552.png       thumbnail of the booklet
    data.json         what the source reported about the set
    model.mpd         the set's 3D model (LDraw), with model.txt: source, author, licence
```

Marking a set as sold writes `sold.txt`, unmarking removes it, renaming writes `name.txt`; the
downloaded files are never changed. You can do the same by hand with `touch` and `rm`.

## Documentation

- [docs/BRANDING.md](docs/BRANDING.md): name, icon, colours (light and dark), tone
- [docs/DESIGN.md](docs/DESIGN.md): goal, how it works, decisions, open questions
- [SECURITY.md](SECURITY.md): reporting a vulnerability, deployment notes
- [CONTRIBUTING.md](CONTRIBUTING.md): how to work on it, checks, pull requests
- [CHANGELOG.md](CHANGELOG.md): what changed in each version

Status: early; the downloader works, the collection manager is planned. Questions and problems:
[GitHub issues](https://github.com/PhilippMundhenk/studstash/issues).

## Credits

- Set, part, colour and minifigure data from the [CSV downloads of Rebrickable](https://rebrickable.com/downloads/)
  (Rebrickable is a separate service and not affiliated with Studstash; its terms for the files apply, see
  its downloads page). Studstash downloads them on
  your server when you ask for it; they are not part of the image. Credited in the page footer and
  on the *Catalog* page.
- 3D parts from [LDraw](https://www.ldraw.org/): the LDraw.org Parts Library by its part authors,
  under [CC BY 2.0](https://creativecommons.org/licenses/by/2.0/) and
  [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/) (each part names its licence, see
  [CAreadme.txt](https://library.ldraw.org/library/official/CAreadme.txt)); downloaded on your server
  when you ask for it, credited on the 3D pages. Models of official sets from the
  [LDraw Official Model Repository](https://library.ldraw.org/omr) are added by you, each under the
  licence named in its file (CC BY or CC0) and credited to its authors next to the model.
  LDraw™ is a trademark owned and licensed by the Estate of James Jessiman. The 3D view
  uses [three.js](https://threejs.org/) (MIT), part of the image.
- Building instructions and pictures are downloaded from the manufacturer's site for your own use;
  they belong to their owners.

## License

[MIT](LICENSE)
