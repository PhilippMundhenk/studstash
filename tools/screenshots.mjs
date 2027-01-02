// Documentation screenshots (docs/screenshots.md) from a demo instance:
//   tools/dev.sh npm run screenshots
// Starts the source simulator and the app (tools/e2e-server.sh) on their own ports, downloads
// synthetic sets through the real app from the simulator, then shoots every screen in light and
// dark, on a 1280 px wide screen and a phone, at device scale factor 2. Synthetic data only: no
// real collections, names or paths. CI runs it and uploads the pictures as the `screenshots`
// artifact; SHOTS_OUT writes them elsewhere.
import { chromium } from '@playwright/test';
import { spawn } from 'node:child_process';
import { mkdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { resolve } from 'node:path';

const root = resolve(import.meta.dirname, '..');
const run = resolve(root, 'test-results/screenshots');
const out = resolve(root, process.env.SHOTS_OUT || 'docs/screenshots');
const PORT = 8874;
const SIM_PORT = 8875;
const BASE = `http://127.0.0.1:${PORT}`;
// the demo data is set up in advanced mode (#14); the pictures show simple mode unless a screen switches
const ADMIN = { 'X-Studstash': '1', Cookie: 'studstash_mode=advanced' };
const SETS = '6080, 10001, 10002, 10011, 10012, 10013, 10014, 10015, 10016, 10017, 10018';
const DEVICES = {
  desktop: { viewport: { width: 1280, height: 800 } },
  phone: { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true },
  tablet: { viewport: { width: 820, height: 1180 }, isMobile: true, hasTouch: true },
  'tablet-landscape': { viewport: { width: 1180, height: 820 }, isMobile: true, hasTouch: true },
};

/** Advanced mode (#14) for the screens that show editing; the others show simple mode, the default. */
const advanced = (page) => page.context().addCookies([{ name: 'studstash_mode', value: 'advanced', url: BASE + '/' }]);

/** Screens: name, device, and what to do before the picture. */
const SCREENS = [
  ['collection', 'desktop', async () => {}],
  ['phone', 'phone', async () => {}],
  // the drawer on a phone and the bar at 820 px (#125)
  ['drawer', 'phone', async (page) => {
    await page.locator('#menu-open').click();
    await page.locator('#drawer').waitFor();
    await page.waitForTimeout(300);
  }],
  ['tablet', 'tablet', async () => {}],
  // pictures on the photo stage (#126): a portrait with a transparent background and a dark one
  ['pictures', 'desktop', async (page) => {
    // three cards side by side: an ordinary picture, the portrait one and the dark one
    await page.locator('#cards > .card').evaluateAll((cards) => {
      for (const card of cards) card.hidden = !['lego/10016', 'lego/10017', 'lego/10018'].includes(card.dataset.id);
    });
    await page.locator('.card[data-id="lego/10017"] img').first().scrollIntoViewIfNeeded();
    await page.waitForLoadState('networkidle');
  }],
  ['menu', 'desktop', async (page) => {
    await page.locator('#menu-open').click();
    await page.locator('#drawer').waitFor();
  }],
  // advanced mode (#14): the menu on a card
  ['card-menu', 'desktop', async (page) => {
    await advanced(page);
    await page.reload();
    await page.locator('.card').nth(1).locator('.card-menu-btn').click();
  }],
  // every setting of config.json (#90, advanced mode)
  ['settings', 'desktop', async (page) => {
    await advanced(page);
    await page.goto(BASE + '/settings.php');
    await page.waitForLoadState('networkidle');
  }],
  // tag groups and their values (#20, advanced mode)
  ['tags', 'desktop', async (page) => {
    await advanced(page);
    await page.goto(BASE + '/tags.php');
    await page.waitForLoadState('networkidle');
  }],
  // a set by name (#24): the catalog's sets with big pictures, on a phone in simple mode
  ['add-search', 'phone', async (page) => {
    await page.locator('#add-open').click();
    await page.locator('#add-number').fill('castle');
    await page.locator('#add-submit').click();
    await page.locator('#add-choices .search-result').first().waitFor();
    await page.waitForLoadState('networkidle');
  }],
  ['add', 'phone', async (page) => {
    await page.locator('#add-open').click();
    await page.locator('#add-number').fill('10014');
  }],
  // adding a set by hand (#61, advanced mode)
  ['add-manual', 'desktop', async (page) => {
    await advanced(page);
    await page.reload();
    await page.locator('#add-open').click();
    await page.locator('.brand-chip[data-brand="nanoblock"]').click();
    await page.locator('#manual-brand').selectOption('nanoblock');
    await page.locator('#manual-name').fill('Sample Bird');
  }],
  // locked while the download runs: the request is held, so the picture shows the progress
  ['add-busy', 'desktop', async (page) => {
    await page.route('**/api.php?action=download', () => {});
    await page.locator('#add-open').click();
    await page.locator('#add-number').fill('10003');
    await page.locator('#add-submit').click();
    await page.locator('#add-dialog[aria-busy="true"]').waitFor();
  }],
  // several numbers go through the download queue (#116): each set's progress in the dialog
  ['add-queue', 'phone', async (page) => {
    const jobs = { 'lego/10020': 'a', 'lego/10021': 'b', 'lego/10022': 'c' };
    await page.route('**/api.php?action=download', (route) => route.fulfill({ json: { ok: true, queued: true, jobs } }));
    const job = (set, state, phase, done, total) => ({ set, state, phase, done, total, attempts: 0, next_at: 0, error: '', result: state === 'done' ? 'ok' : '' });
    await page.route(/api\.php\?action=queue$/, (route) => route.fulfill({ json: { ok: true, running: true, counts: {}, jobs: [
      job('lego/10020', 'done', 'storing', 4, 4), job('lego/10021', 'running', 'files', 2, 5), job('lego/10022', 'queued', '', 0, 0),
    ] } }));
    await page.locator('#add-open').click();
    await page.locator('#add-number').fill('10020 10021 10022');
    await page.locator('#add-submit').click();
    await page.locator('#add-jobs li').nth(2).waitFor();
  }],
  // a set the switched-on sources do not know: the switched-off ones, asked on a click (#225, advanced mode)
  ['add-other', 'desktop', async (page) => {
    await advanced(page);
    await page.reload();
    await page.locator('#add-open').click();
    await page.locator('#add-number').fill('6082');
    await page.locator('#add-submit').click();
    await page.locator('#add-dialog .other-look').click();
    await page.locator('#add-dialog .other-get:not([hidden])').waitFor();
  }],
  ['parts', 'desktop', async (page) => {
    await page.goto(BASE + '/parts.php');
    await page.waitForLoadState('networkidle');
  }],
  ['parts-phone', 'phone', async (page) => {
    await page.goto(BASE + '/parts.php');
    await page.waitForLoadState('networkidle');
  }],
  // the parts of the sets with one tag (#100)
  ['parts-tag', 'desktop', async (page) => {
    await page.goto(BASE + '/parts.php?tag=location%3DKids+room');
    await page.waitForLoadState('networkidle');
  }],
  ['parts-tag-phone', 'phone', async (page) => {
    await page.goto(BASE + '/parts.php?tag=location%3DKids+room');
    await page.waitForLoadState('networkidle');
  }],
  ['set', 'desktop', async (page) => {
    await advanced(page); // the editing forms (#14)
    await page.goto(BASE + '/set.php?id=lego/6080');
    await page.waitForLoadState('networkidle');
  }],
  // the instructions viewer (#25, #84): the page fills the screen, the controls are overlays that
  // are on screen for a few seconds after the page opens
  ['viewer', 'desktop', async (page) => viewer(page, 2)],
  ['viewer-menu', 'desktop', async (page) => {
    await viewer(page, 2);
    await page.locator('#viewer-menu-btn').click();
    await page.locator('#viewer-menu-panel').waitFor();
  }],
  ['viewer-phone', 'phone', async (page) => viewer(page, 3)],
  ['viewer-tablet', 'tablet', async (page) => viewer(page, 2)],
  // two pages side by side, like the booklet
  ['viewer-tablet-landscape', 'tablet-landscape', async (page) => viewer(page, 1, true)],
  ['minifigs', 'desktop', async (page) => {
    await page.goto(BASE + '/minifigs.php');
    await page.waitForLoadState('networkidle');
  }],
  // part suggestions from a figure's photo (#142): the regions, then Brickognize's answers
  ['photo-parts', 'desktop', async (page) => photoParts(page)],
  ['photo-parts-phone', 'phone', async (page) => photoParts(page)],
  ['bins', 'desktop', async (page) => {
    await page.goto(BASE + '/bins.php');
    await page.locator('#bins-find').fill('plate');
    await page.waitForLoadState('networkidle');
  }],
  // the suggested bins and your own bins below the finder (#45, #129)
  ['bins-suggested', 'desktop', async (page) => {
    await page.goto(BASE + '/bins.php');
    await page.waitForLoadState('networkidle');
    await page.locator('.bins-suggestion').evaluate((el) => el.scrollIntoView({ block: 'start' }));
  }],
  ['build', 'desktop', async (page) => {
    await page.goto(BASE + '/build.php?missing=5&color=any&min=0');
    await page.waitForLoadState('networkidle');
    await page.locator('.build-card .build-missing summary').first().click();
  }],
  ['missing', 'desktop', async (page) => {
    await page.goto(BASE + '/missing.php');
    await page.waitForLoadState('networkidle');
  }],
  ['loose', 'desktop', async (page) => {
    await advanced(page); // the editing forms (#14)
    await page.goto(BASE + '/loose.php');
    await page.waitForLoadState('networkidle');
  }],
  // the part picker (#134): words in any order, the result list with pictures
  ['picker', 'desktop', async (page) => {
    await advanced(page);
    await page.goto(BASE + '/loose.php');
    await page.locator('.loose-lot input[name="part"]').fill('brick');
    await page.locator('.loose-lot .part-picker-item').first().waitFor();
    await page.locator('.loose-lot .part-picker-results').scrollIntoViewIfNeeded();
    await page.waitForLoadState('networkidle');
  }],
  ['picker-phone', 'phone', async (page) => {
    await advanced(page);
    await page.goto(BASE + '/loose.php');
    await page.locator('.loose-lot input[name="part"]').fill('brick');
    await page.locator('.loose-lot .part-picker-item').first().waitFor();
    await page.locator('.loose-lot .part-picker-results').scrollIntoViewIfNeeded();
    await page.waitForLoadState('networkidle');
  }],
  ['loose-phone', 'phone', async (page) => {
    await advanced(page);
    await page.goto(BASE + '/loose.php');
    await page.waitForLoadState('networkidle');
  }],
  // backup and restore (#34): the export, and the restore form in advanced mode with a checked backup
  ['backup', 'desktop', async (page) => {
    await advanced(page);
    await page.goto(BASE + '/backup.php');
    await page.locator('#backup-file').setInputFiles({
      name: 'studstash-backup.zip',
      mimeType: 'application/zip',
      buffer: Buffer.from(await (await fetch(`${BASE}/backup-download.php`)).arrayBuffer()),
    });
    await page.locator('#backup-check').click();
    await page.locator('#backup-result:not(:empty)').waitFor();
  }],
  ['backup-phone', 'phone', async (page) => {
    await page.goto(BASE + '/backup.php');
    await page.waitForLoadState('networkidle');
  }],
  // status page (#36), advanced mode: the facts, the backfill, the sets that need a look
  ['status', 'desktop', async (page) => {
    await advanced(page);
    await page.goto(BASE + '/status.php');
    await page.waitForLoadState('networkidle');
  }],
  ['status-phone', 'phone', async (page) => {
    await advanced(page);
    await page.goto(BASE + '/status.php');
    await page.waitForLoadState('networkidle');
  }],
  // import (#28), advanced mode: a pasted list checked against the collection
  ['import', 'desktop', async (page) => {
    await advanced(page);
    await page.goto(BASE + '/import.php');
    await page.locator('#import-text').fill('10001\n6080-1, 2\n10014\n375\n10002, 3\nhello');
    await page.locator('#import-preview').click();
    await page.locator('#import-rows tr').first().waitFor();
  }],
  ['import-phone', 'phone', async (page) => {
    await advanced(page);
    await page.goto(BASE + '/import.php');
    await page.waitForLoadState('networkidle');
  }],
  // statistics (#30): needs no mode, every set of the demo collection is counted
  ['stats', 'desktop', async (page) => {
    await page.goto(BASE + '/stats.php');
    await page.waitForLoadState('networkidle');
  }],
  ['stats-phone', 'phone', async (page) => {
    await page.goto(BASE + '/stats.php');
    await page.waitForLoadState('networkidle');
  }],
  // wishlist (#27): wanted sets apart from owned ones, advanced mode shows "Got it" and "Remove"
  ['wishlist', 'desktop', async (page) => {
    await advanced(page);
    const add = (set, name, note) => fetch(`${BASE}/wishlist-api.php?action=add`, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded', ...ADMIN }, body: new URLSearchParams({ set_id: set, name, note }).toString() });
    await add('10020', 'Sample Rescue Boat', 'for the birthday');
    await add('10021', 'Sample Dragon', 'from Grandma');
    await fetch(`${BASE}/wishlist-api.php?action=create`, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded', ...ADMIN }, body: new URLSearchParams({ name: 'Christmas' }).toString() });
    await page.goto(BASE + '/wishlist.php');
    await page.waitForLoadState('networkidle');
  }],
  ['wishlist-share', 'phone', async (page) => {
    await page.goto(BASE + '/wishlist-share.php');
    await page.waitForLoadState('networkidle');
  }],
  // the 3D models of a set on its page (#203), one in 3D (#42), and the parts library page
  ['set-model', 'desktop', async (page) => setModel(page)],
  ['set-model-phone', 'phone', async (page) => setModel(page)],
  ['model', 'desktop', async (page) => model(page)],
  ['model-phone', 'phone', async (page) => model(page)],
  ['ldraw', 'desktop', async (page) => {
    await advanced(page);
    await page.goto(BASE + '/ldraw.php');
    await page.waitForLoadState('networkidle');
  }],
  // a bin's label (#35), advanced mode, with the fake Labeler's 12 mm tape
  ['labels', 'desktop', async (page) => {
    await advanced(page);
    await page.goto(BASE + '/bins.php');
    await page.locator('.bin-card').first().getByRole('button', { name: 'Label' }).click();
    await page.locator('#label-preview:visible').waitFor();
  }],
  ['catalog', 'desktop', async (page) => {
    await advanced(page); // the editing forms (#14)
    await page.goto(BASE + '/catalog.php');
    await page.waitForLoadState('networkidle');
  }],
];

/** Opens the demo castle's page at its 3D models (#203). */
async function setModel(page) {
  await advanced(page);
  await page.goto(`${BASE}/set.php?id=lego/6080`);
  await page.waitForLoadState('networkidle');
  // the block's top just below the sticky top bar
  await page.locator('#set-model').evaluate((el) => {
    el.scrollIntoView({ block: 'start' });
    el.ownerDocument.defaultView.scrollBy(0, -80);
  });
}

/** Opens the 3D model of the demo castle and waits until it is drawn. */
async function model(page) {
  await page.goto(`${BASE}/model.php?id=lego/6080&n=1`);
  await page.locator('#model canvas').waitFor();
  await page.locator('#model-message').waitFor({ state: 'hidden' });
}

/** Opens a booklet of the demo set on a page; `spread` shows two pages side by side. */
async function viewer(page, number, spread = false) {
  await page.evaluate((on) => localStorage.setItem('studstash.viewer-prefs', JSON.stringify({ fit: 'page', spread: on })), spread);
  await page.goto(`${BASE}/viewer.php?id=lego/10001&doc=1&page=${number}`);
  await page.locator('#viewer-canvas:visible').waitFor();
  await page.locator('#viewer-ui:not(.is-hidden)').waitFor();
}

rmSync(run, { recursive: true, force: true });
mkdirSync(out, { recursive: true });

const children = [
  spawn('php', ['-S', `127.0.0.1:${SIM_PORT}`, 'tools/source-sim/router.php'], { cwd: root, stdio: 'ignore', detached: true }),
  spawn('sh', ['tools/e2e-server.sh', String(PORT), run], {
    cwd: root,
    stdio: 'ignore',
    detached: true,
    env: { ...process.env, STUDSTASH_LEGO_BASE_URL: `http://127.0.0.1:${SIM_PORT}` },
  }),
];

async function waitFor(url) {
  for (let i = 0; i < 100; i++) {
    try {
      if ((await fetch(url)).ok) return;
    } catch {
      // not up yet
    }
    await new Promise((r) => setTimeout(r, 100));
  }
  throw new Error(`${url} did not come up`);
}

async function photoParts(page) {
  await advanced(page);
  await page.goto(BASE + '/minifigs.php');
  const card = page.locator('#fig-station-figure');
  await card.locator('details.photo-parts > summary').click();
  await card.locator('.photo-box').first().waitFor();
  await card.locator('[data-photo-send]').click();
  await card.locator('.photo-parts-panel > .form-status', { hasText: '.' }).waitFor();
  await page.waitForLoadState('networkidle');
  await card.locator('details.photo-parts').scrollIntoViewIfNeeded();
}

async function seed() {
  // the catalog comes from the simulator's synthetic Rebrickable dumps
  mkdirSync(resolve(run, 'data'), { recursive: true });
  // labels (#35) through the simulator's fake Labeler
  writeFileSync(resolve(run, 'data/config.json'), JSON.stringify({ catalog: { base_url: `http://127.0.0.1:${SIM_PORT}/media/downloads` }, labeler: { enabled: true, url: `http://127.0.0.1:${SIM_PORT}/labeler` }, rebrickable: { api_key: 'sim-key', base_url: `http://127.0.0.1:${SIM_PORT}` }, photo_parts: { enabled: true, base_url: `http://127.0.0.1:${SIM_PORT}`, delay_ms: 0 } }));
  const res = await fetch(`${BASE}/api.php?action=download`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded', ...ADMIN },
    body: new URLSearchParams({ set_id: SETS }).toString(),
  });
  const data = await res.json();
  if (!data.ok) throw new Error(`seeding failed: ${data.error}`);
  const catalog = await (await fetch(`${BASE}/api.php?action=catalog_refresh`, { method: 'POST', headers: ADMIN })).json();
  if (!catalog.ok) throw new Error(`catalog failed: ${catalog.error}`);
  // a loose parts lot and a minifigure for the loose parts screen
  const parts = (action, form) => fetch(`${BASE}/parts-api.php?action=${action}`, { method: 'POST', headers: ADMIN, body: new URLSearchParams(form) });
  await parts('lot_create', { name: 'Pick a Brick', source: 'Store', date: '2026-11-20' });
  await parts('lot_add', { lot: '2026-11-pick-a-brick', part: '3001', color: '4', quantity: '24', note: 'one cup' });
  await parts('lot_add', { lot: '2026-11-pick-a-brick', part: '3023', color: '71', quantity: '40' });
  await parts('lot_add', { lot: '2026-11-pick-a-brick', part: '2780', color: '0', quantity: '6', note: 'a long part name and a long note must wrap inside their own columns' });
  await parts('lot_add', { lot: '2026-11-pick-a-brick', part: '302301', color: '-', quantity: '2' });
  await parts('fig_add', { catalog: 'fig-000001', source: 'Gift', date: '2026-08-14' });
  // a lost brick and a lost spare, for the set page and the missing parts screen
  await parts('missing', { set_id: 'lego/6080', part: '3001', color: '4', spare: '0', kind: 'part', quantity: '2' });
  await parts('missing', { set_id: 'lego/6080', part: '4073', color: '14', spare: '1', kind: 'part', quantity: '1' });
  // a custom figure and a lost knight for the minifigures screen
  await parts('fig_add', { name: 'Astronaut', source: 'LEGOLAND Minifigure Factory', date: '2026-07-02' });
  // a figure with a (synthetic) photo for the part suggestions (#142)
  const fig = new FormData();
  fig.append('name', 'Station figure');
  fig.append('source', 'Minifigure station');
  fig.append('photo', new Blob([readFileSync(resolve(root, 'tests/e2e/assets/minifig.png'))], { type: 'image/png' }), 'figure.png');
  await fetch(`${BASE}/parts-api.php?action=fig_add`, { method: 'POST', headers: ADMIN, body: fig });
  // the suggested bins plus an own one, for the bins screen and the bin per part on the set page
  await parts('bins_apply', {});
  // a MOC's parts list for the build screen
  const moc = new FormData();
  moc.append('file', new Blob(['Part,Color,Quantity\n3001,4,8\n3023,0,4\n3024,15,6\n'], { type: 'text/csv' }), 'castle-tower.csv');
  moc.append('source', 'A fan designer');
  await fetch(`${BASE}/parts-api.php?action=moc_import`, { method: 'POST', headers: ADMIN, body: moc });
  await parts('bin_create', { name: 'Small plates', location: 'Drawer 1' });
  await parts('bin_rule_add', { bin: 'small-plates', part: '3024' });
  await parts('missing', { set_id: 'lego/6080', part: 'fig-000001', color: '-', spare: '0', kind: 'minifig', quantity: '1' });
  // tag groups and tags on some sets (#20)
  const api = (action, form) => fetch(`${BASE}/api.php?action=${action}`, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded', ...ADMIN }, body: new URLSearchParams(form).toString() });
  await api('tag_group_add', { name: 'Location' });
  for (const value of ['Living room', 'Kids room', 'Attic']) await api('tag_value_add', { group: 'location', value });
  await api('tag_group_add', { name: 'Status' });
  for (const value of ['Built', 'In box']) await api('tag_value_add', { group: 'status', value });
  await api('tags_set', { set_ids: 'lego/6080,lego/10001,lego/10011', 'tags[location]': 'Kids room', 'tags[status]': 'Built' });
  await api('tags_set', { set_ids: 'lego/10002,lego/10014', 'tags[location]': 'Attic', 'tags[status]': 'In box' });
  // 3D models (#42, #203): the parts library (simulated) and models imported by hand, from the
  // hand-written files of the tests (synthetic, not from LDraw.org); the OMR link and Studbench on
  const setting = (section, key, value) => fetch(`${BASE}/settings-api.php?action=set`, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded', ...ADMIN }, body: new URLSearchParams({ section, key, value }).toString() });
  await setting('omr', 'enabled', '1');
  await setting('integrations', 'studbench_origins', 'http://192.168.1.20:8080');
  await fetch(`${BASE}/model-api.php?action=library`, { method: 'POST', headers: ADMIN });
  for (let i = 0; i < 100; i++) {
    const status = await (await fetch(`${BASE}/model-api.php?action=status`)).json();
    if (status.library.available && !status.library.running) break;
    await new Promise((r) => setTimeout(r, 200));
  }
  for (const name of ['6080-1 - Old Castle.mpd', 'own tower.ldr']) {
    const form = new FormData();
    form.append('set_id', 'lego/6080');
    form.append('model', new Blob([readFileSync(resolve(root, 'tests/fixtures/omr', name))], { type: 'text/plain' }), name);
    const model = await (await fetch(`${BASE}/model-api.php?action=upload`, { method: 'POST', headers: ADMIN, body: form })).json();
    if (!model.ok) throw new Error(`3D model failed: ${model.error}`);
  }
}

async function shoot(browser, name, device, theme, before) {
  const context = await browser.newContext({ ...DEVICES[device], deviceScaleFactor: 2, colorScheme: theme, locale: 'en-US' });
  const page = await context.newPage();
  await page.goto(BASE + '/');
  await page.waitForLoadState('networkidle');
  const broken = await page.locator('img').evaluateAll((imgs) => imgs.filter((i) => i.complete && i.naturalWidth === 0 && i.loading !== 'lazy').length);
  if (broken > 0) throw new Error(`${name}: ${broken} pictures did not load`);
  await before(page);
  const file = resolve(out, `${name}-${theme}.png`);
  await page.screenshot({ path: file, animations: 'disabled' });
  await context.close();
  console.log(file);
}

let failed = false;
// the 3D view (#42) needs WebGL: headless Chromium draws it with the software renderer
const browser = await chromium.launch({
  ...(process.env.CHROME ? { executablePath: process.env.CHROME } : {}),
  args: ['--use-angle=swiftshader', '--enable-unsafe-swiftshader', '--ignore-gpu-blocklist'],
});
try {
  await waitFor(`http://127.0.0.1:${SIM_PORT}/de-de/service/building-instructions/10001`);
  await waitFor(`${BASE}/api.php?action=health`);
  await seed();
  for (const [name, device, before] of SCREENS) {
    for (const theme of ['light', 'dark']) await shoot(browser, name, device, theme, before);
  }
} catch (err) {
  console.error(err);
  failed = true;
} finally {
  await browser.close();
  for (const child of children) {
    try {
      process.kill(-child.pid);
    } catch {
      // already gone
    }
  }
}
process.exit(failed ? 1 : 0);
