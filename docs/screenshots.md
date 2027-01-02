# Screenshots

All pictures come from a demo instance with synthetic sets from the source simulator
(`tools/source-sim/`), built by `tools/dev.sh npm run screenshots` (`tools/screenshots.mjs`).
They are taken at device scale factor 2, in light and dark, on a 1280 px wide screen and on a
phone (390 px). CI builds them for every pull request and uploads them as the `screenshots`
artifact.

## Collection

The sets as a grid of cards: picture, brand, number, name and the instruction booklets. The bar
at the top carries the icon, the navigation and the menu.

| Light | Dark |
| --- | --- |
| ![The collection in light mode](screenshots/collection-light.png) | ![The collection in dark mode](screenshots/collection-dark.png) |

## Phone

Two cards per row and large touch targets.

| Light | Dark |
| --- | --- |
| ![The collection on a phone, light](screenshots/phone-light.png) | ![The collection on a phone, dark](screenshots/phone-dark.png) |

## Menu

The menu button opens a drawer with every page, grouped, the current page marked, and below it
the mode, theme and language. Simple mode shows only the pages children need. On wide screens the
bar keeps the main pages; it never wraps, and what does not fit is in the drawer.

| Light | Dark |
| --- | --- |
| ![The drawer, light](screenshots/menu-light.png) | ![The drawer, dark](screenshots/menu-dark.png) |
| ![The drawer on a phone, light](screenshots/drawer-light.png) | ![The drawer on a phone, dark](screenshots/drawer-dark.png) |
| ![820 px, light](screenshots/tablet-light.png) | ![820 px, dark](screenshots/tablet-dark.png) |

## Add a set

The round **+** button opens one box for the set number, with a hint below it. While the
download runs, the dialog shows what is happening and the page behind it is locked.

| Phone, ready | Wide screen, downloading |
| --- | --- |
| ![The add dialog on a phone](screenshots/add-light.png) | ![The add dialog while downloading](screenshots/add-busy-light.png) |
| ![The add dialog on a phone, dark](screenshots/add-dark.png) | ![The add dialog while downloading, dark](screenshots/add-busy-dark.png) |

Several numbers at once go through the download queue; the dialog lists each set with what it is
doing until all are finished (#116).

| Light | Dark |
| --- | --- |
| ![Several sets in the add dialog](screenshots/add-queue-light.png) | ![Several sets in the add dialog, dark](screenshots/add-queue-dark.png) |

When the switched-on sources have nothing for a set, advanced mode names the switched-off sources
with the reason why each is off; one click asks one of them about this set, a second downloads it
from there for this set only (#225).

| Light | Dark |
| --- | --- |
| ![Switched-off sources in the add dialog](screenshots/add-other-light.png) | ![Switched-off sources in the add dialog, dark](screenshots/add-other-dark.png) |

## Parts

The parts of all owned sets, per part and colour, with picture, colour, the sets they come from and
the count; search, colour, category and set filters, and the exports.

| Light | Dark |
| --- | --- |
| ![The parts library, light](screenshots/parts-light.png) | ![The parts library, dark](screenshots/parts-dark.png) |
| ![The parts library on a phone, light](screenshots/parts-phone-light.png) | ![The parts library on a phone, dark](screenshots/parts-phone-dark.png) |

## Parts of the sets with a tag

The tag filter (the same as on the collection page) counts only the parts of the sets that carry the
tag, for example everything in the kids room. It is also on the missing parts, minifigures and bins pages.

| Light | Dark |
| --- | --- |
| ![The parts of one tag, light](screenshots/parts-tag-light.png) | ![The parts of one tag, dark](screenshots/parts-tag-dark.png) |
| ![The parts of one tag on a phone, light](screenshots/parts-tag-phone-light.png) | ![The parts of one tag on a phone, dark](screenshots/parts-tag-phone-dark.png) |

## Set

One set: its picture and details, the copies owned and its parts list; a part marked as missing
makes the set incomplete.

| Light | Dark |
| --- | --- |
| ![A set's page, light](screenshots/set-light.png) | ![A set's page, dark](screenshots/set-dark.png) |

## Instructions viewer

A booklet in the built-in viewer. The page fills the whole screen; the controls are translucent
overlays that fade out after a few seconds and come back with a tap in the middle (or a mouse
move): back, the menu (booklets, download, fit width, two pages, full screen, zoom), the arrows
on both edges and *Page N of M* with a box to jump to a page. A tap on the left or right third of
the page and a swipe turn it too. On a wide screen in landscape the booklet can be shown two pages
at a time.

| Light | Dark |
| --- | --- |
| ![The viewer, light](screenshots/viewer-light.png) | ![The viewer, dark](screenshots/viewer-dark.png) |
| ![The viewer's menu, light](screenshots/viewer-menu-light.png) | ![The viewer's menu, dark](screenshots/viewer-menu-dark.png) |
| ![The viewer on a phone, light](screenshots/viewer-phone-light.png) | ![The viewer on a phone, dark](screenshots/viewer-phone-dark.png) |
| ![The viewer on a tablet in portrait, light](screenshots/viewer-tablet-light.png) | ![The viewer on a tablet in portrait, dark](screenshots/viewer-tablet-dark.png) |
| ![Two pages on a tablet in landscape, light](screenshots/viewer-tablet-landscape-light.png) | ![Two pages on a tablet in landscape, dark](screenshots/viewer-tablet-landscape-dark.png) |

## Minifigures

Every minifigure in the house, from the sets owned and loose ones, with its picture and where it
came from; search, filter by source, and mark the lost ones.

| Light | Dark |
| --- | --- |
| ![Minifigures, light](screenshots/minifigs-light.png) | ![Minifigures, dark](screenshots/minifigs-dark.png) |

### Parts from a photo

Opt-in (#142): the photo of a loose figure with one box per region, and the parts Brickognize
suggests for each, ready to add with one tap; the photo is a synthetic drawing.

| Light | Dark |
| --- | --- |
| ![Part suggestions, light](screenshots/photo-parts-light.png) | ![Part suggestions, dark](screenshots/photo-parts-dark.png) |
| ![Part suggestions on a phone, light](screenshots/photo-parts-phone-light.png) | ![Part suggestions on a phone, dark](screenshots/photo-parts-phone-dark.png) |

## Bins

Find a part and see its bin, the sorting scheme Studstash suggests for the collection with the
pieces per bin, and your own bins with what goes in them.

| Light | Dark |
| --- | --- |
| ![Bins, light](screenshots/bins-light.png) | ![Bins, dark](screenshots/bins-dark.png) |
| ![Suggested and own bins, light](screenshots/bins-suggested-light.png) | ![Suggested and own bins, dark](screenshots/bins-suggested-dark.png) |

## What can I build?

Catalog sets that the parts in the house make, complete or with a few pieces missing (here up to
5, in any colour, any size), with the owned sets that supply most parts, what is missing and its
wanted list; size, sort, tag and substitute options (#144, #104).

| Light | Dark |
| --- | --- |
| ![Buildable sets, light](screenshots/build-light.png) | ![Buildable sets, dark](screenshots/build-dark.png) |

## Missing parts

Parts marked as missing on a set's page: the incomplete sets with what each misses, and the
combined wanted list to download.

| Light | Dark |
| --- | --- |
| ![Missing parts, light](screenshots/missing-light.png) | ![Missing parts, dark](screenshots/missing-dark.png) |

## Loose parts

Parts and minifigures that belong to no set: lots from Pick a Brick or BrickLink orders (added by
hand or imported), minifigures from the catalog or your own with a photo.

| Light | Dark |
| --- | --- |
| ![Loose parts, light](screenshots/loose-light.png) | ![Loose parts, dark](screenshots/loose-dark.png) |

## Backup and restore

The export as one zip (settings and text files, optionally with the PDFs and pictures) is open to
everybody. In advanced mode the page also restores such a zip: it is checked first and the page
says what is new, what is the same and what differs; nothing is written before the next click.
In simple mode (phone) the restore is not offered.

| Light | Dark |
| --- | --- |
| ![Backup and restore after checking a backup, light](screenshots/backup-light.png) | ![Backup and restore after checking a backup, dark](screenshots/backup-dark.png) |
| ![Backup in simple mode on a phone, light](screenshots/backup-phone-light.png) | ![Backup in simple mode on a phone, dark](screenshots/backup-phone-dark.png) |

## Status

Advanced mode only: version, data folder and disk use, the catalog date, the fill-in of existing
sets with a button to run it, the last source check recorded on this server, the sets that need a
look (empty or broken folder, no instructions found, several variants) with a *Download again*
button each, and the latest log lines.

| Light | Dark |
| --- | --- |
| ![The status page, light](screenshots/status-light.png) | ![The status page, dark](screenshots/status-dark.png) |
| ![The status page on a phone, light](screenshots/status-phone-light.png) | ![The status page on a phone, dark](screenshots/status-phone-dark.png) |

## Import

Advanced mode only: bring in the sets you already own from a Rebrickable or Brickset CSV, a BrickLink
XML or a plain list of numbers. The page shows what is new, what is already in the collection and
what needs a choice; only the new sets you select are put in the download queue.

| Light | Dark |
| --- | --- |
| ![Import after checking a list, light](screenshots/import-light.png) | ![Import after checking a list, dark](screenshots/import-dark.png) |
| ![Import on a phone, light](screenshots/import-phone-light.png) | ![Import on a phone, dark](screenshots/import-phone-dark.png) |

## Statistics

Sets per theme, year (or decade) and brand, per value of every tag group, the pieces and minifigures
in the house and the oldest and largest sets. Open in every mode; sold sets are not counted.

| Light | Dark |
| --- | --- |
| ![The statistics page, light](screenshots/stats-light.png) | ![The statistics page, dark](screenshots/stats-dark.png) |
| ![The statistics page on a phone, light](screenshots/stats-phone-light.png) | ![The statistics page on a phone, dark](screenshots/stats-phone-dark.png) |

## Wishlist

Wanted sets, kept apart from the sets you own. Everybody can add a wish; in advanced mode *Got it*
downloads the set through the queue and takes it off the list, *Remove* drops it. The share page is
read-only and prints cleanly.

| Light | Dark |
| --- | --- |
| ![The wishlist, light](screenshots/wishlist-light.png) | ![The wishlist, dark](screenshots/wishlist-dark.png) |
| ![The share page on a phone, light](screenshots/wishlist-share-light.png) | ![The share page on a phone, dark](screenshots/wishlist-share-dark.png) |

## Catalog

The local catalog from Rebrickable's downloads: when it was fetched, how much it holds, the
automatic update and the button to update it now.

| Light | Dark |
| --- | --- |
| ![The catalog page, light](screenshots/catalog-light.png) | ![The catalog page, dark](screenshots/catalog-dark.png) |

## A set by name

Children who do not know the number type a word, for example *castle*: the dialog shows the sets of
the local catalog with big pictures, newest first, and a tap adds the set.

| Light | Dark |
| --- | --- |
| ![Search by name, light](screenshots/add-search-light.png) | ![Search by name, dark](screenshots/add-search-dark.png) |

## Adding a set by hand

In advanced mode the add dialog also takes sets of other brands and your own booklets: brand,
name, an optional number, PDFs or photos of the pages, and a picture of the box.

| Light | Dark |
| --- | --- |
| ![Adding by hand, light](screenshots/add-manual-light.png) | ![Adding by hand, dark](screenshots/add-manual-dark.png) |

## Advanced mode

Advanced mode adds a menu to every card: rename, catalog links, mark as sold, delete.

| Light | Dark |
| --- | --- |
| ![The card menu, light](screenshots/card-menu-light.png) | ![The card menu, dark](screenshots/card-menu-dark.png) |

## Tags

Tag groups (for example where a set is, or whether it is built) and their values; a group can be
required for new sets, and the add dialog then asks for it with big buttons. Cards show their tags,
and a filter shows the sets with one tag.

| Light | Dark |
| --- | --- |
| ![The tags page, light](screenshots/tags-light.png) | ![The tags page, dark](screenshots/tags-dark.png) |

## Settings

Every setting of `config.json` in advanced mode, saved at once; what the container's environment
sets is shown read only. The admin PIN is set, changed or removed here.

| Light | Dark |
| --- | --- |
| ![Settings, light](screenshots/settings-light.png) | ![Settings, dark](screenshots/settings-dark.png) |

## 3D models of a set

The 3D models on a set's page (advanced mode, `omr.enabled` and Studbench on): each model with its
credit read from the file (authors, licence, "file not modified", the OMR page), *View in 3D* and
*Open in Studbench*; the link to the set's page on LDraw.org with why that step is manual, and the
import of `.mpd`/`.ldr` files by choosing or dropping them (#203). Synthetic, hand-written models.

| Light | Dark |
| --- | --- |
| ![The 3D models of a set, light](screenshots/set-model-light.png) | ![The 3D models of a set, dark](screenshots/set-model-dark.png) |
| ![The 3D models of a set on a phone, light](screenshots/set-model-phone-light.png) | ![The 3D models of a set on a phone, dark](screenshots/set-model-phone-dark.png) |

## 3D view

A set's LDraw model (here a synthetic, hand-written model imported by hand), drawn by the bundled
three.js: turn and zoom it, and build it up step by step (#42), with its credit.

| Light | Dark |
| --- | --- |
| ![The 3D view of a set, light](screenshots/model-light.png) | ![The 3D view of a set, dark](screenshots/model-dark.png) |
| ![The 3D view on a phone, light](screenshots/model-phone-light.png) | ![The 3D view on a phone, dark](screenshots/model-phone-dark.png) |

## 3D parts library

The LDraw parts library, downloaded only when asked for (advanced mode), with its licences
(CC BY 2.0 and CC BY 4.0, CAreadme.txt).

| Light | Dark |
| --- | --- |
| ![The 3D parts library page, light](screenshots/ldraw-light.png) | ![The 3D parts library page, dark](screenshots/ldraw-dark.png) |

## Labels

The label of a bin (advanced mode, labels switched on): a black-and-white preview at the height of
the printer's tape, the copies, *Print* through the Labeler and the PDF sheet (#35).

| Light | Dark |
| --- | --- |
| ![A bin's label, light](screenshots/labels-light.png) | ![A bin's label, dark](screenshots/labels-dark.png) |

## Pictures

Every picture sits on the same light photo stage in both themes and is never cropped: a portrait
picture with a transparent background (Tall Tower) and a dark product photo (Night Rover) next to
the usual ones.

| Light | Dark |
| --- | --- |
| ![Pictures on the photo stage, light](screenshots/pictures-light.png) | ![Pictures on the photo stage, dark](screenshots/pictures-dark.png) |
