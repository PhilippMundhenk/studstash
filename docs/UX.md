# UX principles

Studstash is used by children and adults on phones, tablets and desktops. Every page follows the
rules below, so the app feels like one product. Colours, type and components come from
[BRANDING.md](BRANDING.md); this page says how pages behave. When a rule and a page disagree, fix the
page (#157).

## 1. Page structure

Every page has the same order: title, one sentence what the page is for, the filter/action bar,
then the content. Same spacing and widths on every page.

- Good: *Minifigures* · "Every minifigure in the house …" · search, source, tag · the list.
- Bad: a form first, the explanation in the middle, the filters at the bottom.

The filter/action bar keeps its order everywhere: search (widest) · filters · sort · primary action
on the right. Filters live in the address (GET), so a reload or a shared link shows the same view.

Content first: forms that add something (a tag group, a wish, a list, a lot, a bin, a figure) come
after the things they add to.

## 2. Navigation

- Top bar on wide screens, the side drawer (menu button) everywhere else, current page marked (#125).
- A detail page (set, figure) belongs to its list page in the navigation and has "← Back" to the page
  it was opened from.
- Clicking an item's picture or name opens its page; booklet thumbnails open the viewer.

## 3. Lists, cards and rows

- One component per kind of thing: set card, part row, minifigure row, MOC card. Do not invent a
  new layout for the same kind of thing on another page.
- Parts have two row components, each used for one job:
  - the *part row* of lists (library, missing, bins, minifigures, Build): picture · number and name
    (wraps) · colour · where from, the quantity right;
  - the *part line* of lists you edit (lots, figures, corrections): one grid of picture · quantity ·
    number · name (wraps in its column) · colour · note · actions.
  Actions are always right-aligned and vertically centred.
- Badges (brand, incomplete, sold, loose) have one style; they never cover the picture.
- Cards in a row have the same height; long names wrap, they do not stretch the card.

## 4. Pictures

- Always on the white plate, never cropped (`object-fit: contain`, centred), in both themes (#126,
  #127). Portrait, landscape, transparent and dark pictures look alike.
- Lists load small local thumbnails, never the full product picture (#124).
- The first screenful loads first; the rest loads ahead of scrolling. Long lists scroll on
  without a button (infinite scrolling, #156); *Show more* is only the no-script fallback.
- Nothing waits for a remote picture: a missing picture shows a neutral placeholder.

## 5. Simple and advanced mode

- Simple mode (default) is for children: browse, search, open instructions, add a set, add tags and
  wishes. Nothing that changes or deletes data.
- Simple mode shows no disabled admin controls and no "switch to advanced mode" hints (#130); the
  control is simply not there.
- Every change or deletion is checked on the server as well (403 `simple_mode`). Deleting asks for
  confirmation and names what is deleted.
- Nothing is fetched from a source that is switched off without a click (#225). Where the switched-on
  sources have no instructions (the add dialog, the card of a set without instructions), advanced mode
  names the switched-off sources with the short reason why each is off and offers, per source, *Look on
  … for this set* (say what was found: "brickinstructions.com has scans for this set (pages: 2)"), then
  *Download from … for this set*, and *Switch on for every set*. Simple mode shows none of it (#130).

## 6. Words

- Plain words, short sentences, no exclamation marks. Errors say what to do next.
- Never show internal ids (`lego/10848`, `fig-000001`, error codes) as the main text: show the
  name and number (*Old Castle (6080)*, *Wedge Plate 3 x 2 Right in Lime*). Technical details go to
  the log or a tooltip.
- One term per thing, in all six languages:

  | Term | Means |
  | --- | --- |
  | set | a product with a number, from any brand |
  | booklet | one instruction PDF of a set |
  | part | a part number in a colour (Rebrickable numbering) |
  | element | LEGO's element ID: one part in one colour |
  | minifigure | a figure from a set or a loose one |
  | lot | loose parts bought together |
  | bin | a storage box for parts |
  | tag | a value of a tag group, e.g. *Location: Attic* |

## 7. Forms

- Every field has a visible label; the help text with one example sits under the field.
- Placeholders never look like a real value (#143); prefer help text over placeholders.
- Errors appear next to the field that caused them, in plain words.
- One primary button per form, on the right; secondary actions are outlined.

## 8. Feedback and states

- Anything that takes longer than a moment shows a loading indicator in place.
- Success: a short toast; failure: a message that says what to do next.
- Empty states say what the page is for and what to do first ("No bins yet. Create the suggested
  ones or your own.").

## 9. Numbers and type

- Body font everywhere, numbers with tabular figures; no monospace (#12, #82).
- Counts use the word ("4 sets", "1 set"); quantities use ×N.

## 10. Touch, keyboard, accessibility

- Touch targets at least 44 × 44 px; nothing important only on hover.
- Every control reachable by keyboard, focus visible; dialogs trap focus and close with Escape when
  idle.
- axe clean in light and dark, desktop and phone (Playwright `axe()` helper).
- Phone first: layouts are designed at 390 px and widened, not squeezed from desktop.

## 11. Speed

- The first screenful of any page renders in well under a second on a home server; expensive
  numbers come from a cache or are measured in the background (#121, #123).
- Remote services (catalog, pictures, sources) never block a page; they run in the queue or in
  their own workers (#118, #122).

## Checking a page

Before merging a UI change, check the page against this list in both modes, light and dark, at
390 px and 1280 px, and update its screenshots (`tools/screenshots.mjs`).
