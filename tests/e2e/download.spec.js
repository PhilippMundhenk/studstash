// Adding sets with the + dialog (#12), through the real endpoints from the source simulator.
import { mkdirSync, writeFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { test, expect, readData, exists, log, DATA, axe } from './fixtures.js';

const dialog = (page) => page.locator('#add-dialog');
const errors = (page) => page.locator('#add-error');

/** Opens the dialog, types the numbers and presses Download. */
async function add(page, numbers, { enter = false } = {}) {
  if (!(await dialog(page).isVisible())) await page.locator('#add-open').click();
  await expect(page.locator('#add-number')).toBeFocused();
  await page.locator('#add-number').fill(numbers);
  if (enter) await page.locator('#add-number').press('Enter');
  else await page.locator('#add-submit').click();
}

/** Adds and waits for the reload that shows the new cards. */
async function addAndReload(page, numbers, options) {
  const reloaded = page.waitForEvent('load');
  await add(page, numbers, options);
  await reloaded;
  await expect(dialog(page)).toBeHidden();
}

test('the + button opens one box; Cancel and Escape close it', async ({ page }) => {
  await page.goto('/');
  await expect(dialog(page)).toBeHidden();
  const fab = await page.locator('#add-open').boundingBox();
  expect(fab.width).toBeGreaterThanOrEqual(64);
  await page.locator('#add-open').click();
  await expect(dialog(page)).toBeVisible();
  await expect(page.locator('label[for="add-number"]')).toHaveText('Set number or name');
  await expect(page.locator('#add-hint')).toContainText('It is on the box, for example 31099.');
  await page.locator('#add-cancel').click();
  await expect(dialog(page)).toBeHidden();
  await page.locator('#add-open').click();
  await page.keyboard.press('Escape');
  await expect(dialog(page)).toBeHidden();
  // nothing typed: a hint, nothing sent
  await page.locator('#add-open').click();
  await page.locator('#add-number').fill('  , ');
  await page.locator('#add-submit').click();
  await expect(errors(page)).toHaveText('Type the set number first.');
  expect(log()).not.toContain('looking up');
});

test('adds a set and highlights it after the reload', async ({ page }) => {
  await page.goto('/');
  await addAndReload(page, '10001');
  const card = page.locator('.card[data-id="lego/10001"]');
  await expect(card).toHaveClass(/is-new/);
  await expect(card).toBeInViewport();
  await expect(card.locator('.card-title')).toHaveText('Sample Propeller Plane');
  await expect(card.locator('a.instruction')).toHaveCount(3);
  await expect(card.locator('.card-image-link img')).toHaveAttribute('src', /^\/downloads\/sets\/lego\/10001\/thumbs\/10001_Prod\.jpg\.400\.jpg\?v=\d+$/);
  await expect(page.locator('#status')).toHaveText('Added: 10001');
  expect(readData('sets/lego/10001/set.txt')).toContain('source: lego.com\n');
  expect(log()).toContain("[lego/10001] completed — 8 ok, 0 failed — 'Sample Propeller Plane'");
  // the highlight is for this one reload only
  await page.reload();
  await expect(card).not.toHaveClass(/is-new/);
  await expect(page.locator('#status')).toHaveText('');
});

test('the first set of an empty collection', async ({ page }) => {
  for (const id of ['31099', '30640', '7696', '30699']) {
    await page.request.post('/api.php?action=delete', { form: { set_id: id }, headers: { 'X-Studstash': '1' } });
  }
  await page.goto('/');
  await expect(page.locator('main .empty')).toHaveText('No sets yet. Press + to add your first set.');
  await addAndReload(page, '10002', { enter: true });
  await expect(page.locator('.card[data-id="lego/10002"]')).toHaveClass(/is-new/);
});

test('several numbers with commas or spaces, and a variant', async ({ page }) => {
  await page.goto('/');
  const seen = [];
  page.on('request', (r) => { if (r.url().includes('action=download')) seen.push(r.postData()); });
  await addAndReload(page, '10002 6080-1,  10011', { enter: true });
  // one request puts all three in the download queue (#116)
  expect(seen).toEqual(['set_id=10002%2C6080-1%2C10011&only_new=1&queue=1']);
  for (const id of ['10002', '6080-1', '10011']) await expect(page.locator(`.card[data-id="lego/${id}"]`)).toHaveClass(/is-new/);
  await expect(page.locator('.card[data-id="lego/6080-1"] .card-id')).toHaveText('#6080-1');
  await expect(page.locator('.card[data-id="lego/6080-1"] a.card-menu-item[target="_blank"]').nth(3)).toHaveAttribute('href', 'https://brickset.com/sets/6080-1');
  await expect(page.locator('#status')).toHaveText('Added: 10002, 6080-1, 10011');
});

test('the page is locked while the download runs, with what is happening', async ({ page }) => {
  await page.goto('/');
  let release;
  const gate = new Promise((r) => { release = r; });
  await page.route('**/api.php?action=download', async (route) => { await gate; await route.continue(); });
  await add(page, '10002, 10013');
  await expect(page.locator('#add-progress')).toBeVisible();
  await expect(page.locator('#add-progress-text')).toHaveText('Downloading 2 sets one after the other. Keep this window open.');
  await expect(dialog(page)).toHaveAttribute('aria-busy', 'true');
  await expect(page.locator('#add-submit')).toBeDisabled();
  await expect(page.locator('#add-cancel')).toBeDisabled();
  await expect(page.locator('#add-number')).toBeDisabled();
  // visibly locked, not only disabled
  for (const el of ['#add-number', '#add-cancel', '#add-submit']) {
    expect(Number(await page.locator(el).evaluate((e) => getComputedStyle(e).opacity)), el).toBeLessThan(0.6);
  }
  // Escape does not close it, Enter does not send twice, and the page behind does not react
  await page.keyboard.press('Escape');
  await expect(dialog(page)).toBeVisible();
  await page.locator('#add-number').press('Enter');
  // the modal dialog makes the page behind it inert
  const clickBehind = await page.locator('#search').click({ timeout: 1000 }).then(() => true, () => false);
  expect(clickBehind).toBe(false);
  const reloaded = page.waitForEvent('load');
  release();
  await reloaded;
  await expect(page.locator('#status')).toHaveText('Added: 10002, 10013');
});

test('several numbers: each set shows its own progress until all are finished', async ({ page }) => {
  await page.goto('/');
  // the first two answers of the queue are made up, so each state can be seen; the real worker does the rest
  let polls = 0;
  await page.route(/api\.php\?action=queue$/, (route) => {
    polls += 1;
    if (polls > 2) return route.continue();
    const job = (set, state, phase, done, total) => ({ id: set, set, number: set.slice(5), state, phase, done, total, attempts: 0, next_at: 0, error: '', reason: state });
    return route.fulfill({ json: { ok: true, running: true, counts: {}, jobs: polls === 1 ? [job('lego/10002', 'running', 'files', 2, 5), job('lego/10013', 'queued', '', 0, 0)] : [job('lego/10002', 'done', 'storing', 5, 5), job('lego/10013', 'running', 'lookup', 0, 0)] } });
  });
  const reloaded = page.waitForEvent('load');
  await add(page, '10002, 10013');
  await expect(page.locator('#add-jobs li')).toHaveText(['Set 10002: 2 of 5 files', 'Set 10013: waiting']);
  await expect(page.locator('#add-jobs li[data-state="running"]')).toHaveCount(1);
  await expect(page.locator('#add-jobs li')).toHaveText(['Set 10002: done', 'Set 10013: looking up']);
  await reloaded;
  await expect(page.locator('#status')).toHaveText('Added: 10002, 10013');
  for (const id of ['10002', '10013']) await expect(page.locator(`.card[data-id="lego/${id}"]`)).toHaveClass(/is-new/);
});

test('several numbers: a set the queue lost, and a queue that does not answer, are said in plain words', async ({ page }) => {
  await page.goto('/');
  await page.route(/api\.php\?action=queue$/, (route) => route.fulfill({ json: { ok: true, running: false, counts: {}, jobs: [] } }));
  await add(page, '10002, 10013');
  await expect(errors(page).locator('p')).toHaveText(['Set 10002 could not be downloaded right now. Try again later.', 'Set 10013 could not be downloaded right now. Try again later.'], { timeout: 20000 });
  await expect(page.locator('#add-number')).toHaveValue('10002, 10013');
  await expect(dialog(page)).toHaveAttribute('aria-busy', 'false');
  await page.unroute(/api\.php\?action=queue$/);
  await page.route(/api\.php\?action=queue$/, (route) => route.abort());
  await add(page, '10001, 10011');
  await expect(errors(page)).toContainText('Studstash did not answer');
  await expect(dialog(page)).toHaveAttribute('aria-busy', 'false');
  // the download request itself fails too
  await page.unroute(/api\.php\?action=queue$/);
  await page.route('**/api.php?action=download', (route) => route.abort());
  await add(page, '10003, 10004');
  await expect(errors(page)).toContainText('Studstash did not answer');
});

test('one set: the progress names it', async ({ page }) => {
  await page.goto('/');
  const seen = [];
  page.on('request', (r) => { if (r.url().includes('action=download')) seen.push(r.postData()); });
  let release;
  const gate = new Promise((r) => { release = r; });
  await page.route('**/api.php?action=download', async (route) => { await gate; await route.continue(); });
  await add(page, '10013');
  await expect(page.locator('#add-progress-text')).toHaveText('Looking up 10013 and downloading its instructions…');
  const reloaded = page.waitForEvent('load');
  release();
  await reloaded;
  // a single number keeps the direct flow, no queue
  expect(seen).toEqual(['set_id=10013&only_new=1']);
});

test('a set already in the collection is named, not downloaded again', async ({ page }) => {
  await page.goto('/');
  await add(page, '31099');
  await expect(errors(page)).toHaveText('You already have Propellerflugzeug (31099), so it was not downloaded again.');
  await expect(page.locator('#add-number')).toHaveValue('');
  expect(log()).not.toContain('[lego/31099] looking up');
  // together with a new one: the new one is added, the owned one named
  await add(page, '30640 10002');
  await expect(errors(page)).toHaveText('You already have Cute Pug (30640), so it was not downloaded again.');
  await expect(page.locator('#add-cancel')).toHaveText('Close');
  const reloaded = page.waitForEvent('load');
  await page.locator('#add-cancel').click();
  await reloaded;
  await expect(page.locator('.card[data-id="lego/10002"]')).toHaveClass(/is-new/);
});

test('an unknown set gets a friendly message and the box keeps the number', async ({ page }) => {
  await page.goto('/');
  await add(page, '99999');
  await expect(errors(page)).toHaveText('We could not find set 99999. Check the number on the box.');
  await expect(dialog(page)).toBeVisible();
  await expect(dialog(page)).toHaveAttribute('aria-busy', 'false');
  await expect(page.locator('#add-number')).toHaveValue('99999');
  await expect(page.locator('#add-number')).toBeFocused();
  await expect(page.locator('#add-progress')).toBeHidden();
  expect(exists('sets/lego/99999')).toBe(false);
  // a second try with the right number works from the same box
  await addAndReload(page, '10002');
  await expect(page.locator('.card[data-id="lego/10002"]')).toHaveClass(/is-new/);
});

test('good and bad numbers together: the good ones are added, the bad ones stay in the box', async ({ page }) => {
  await page.goto('/');
  await add(page, '10002, abc, 99999');
  await expect(errors(page).locator('p')).toHaveText([
    '“abc” is not a set number. Set numbers are digits, for example 31099.',
    'We could not find set 99999. Check the number on the box.',
  ]);
  await expect(page.locator('#add-number')).toHaveValue('abc, 99999');
  await expect(page.locator('#add-cancel')).toHaveText('Close');
  expect(exists('sets/lego/10002/set.txt')).toBe(true);
  const reloaded = page.waitForEvent('load');
  await page.locator('#add-cancel').click();
  await reloaded;
  await expect(page.locator('.card[data-id="lego/10002"]')).toHaveClass(/is-new/);
  // the next opening starts fresh
  await page.locator('#add-open').click();
  await expect(page.locator('#add-cancel')).toHaveText('Cancel');
  await expect(errors(page)).toBeEmpty();
});

test('invalid input is refused before anything is fetched', async ({ page }) => {
  await page.goto('/');
  for (const bad of ['1;id', '12/../etc', '123456789', '9-a-b']) {
    await add(page, bad);
    await expect(errors(page)).toHaveText(`“${bad}” is not a set number. Set numbers are digits, for example 31099.`);
  }
  expect(log()).not.toContain('looking up');
});

test('a set that no source has instructions for is kept and says so', async ({ page }) => {
  await page.goto('/');
  await add(page, '10004');
  // advanced mode: the dialog stays and names the switched-off sources (#225); Close shows the set
  await expect(page.locator('#add-dialog [data-other] .other-kept')).toHaveText('Set 10004 is kept with its name and picture, but the sources that are switched on have no instructions for it.');
  const reloaded = page.waitForEvent('load');
  await page.locator('#add-cancel').click();
  await reloaded;
  const card = page.locator('.card[data-id="lego/10004"]');
  await expect(card.locator('.card-title')).toHaveText('Retired Set');
  await expect(card.locator('a.instruction')).toHaveCount(0);
  await expect(page.locator('#status')).toHaveText('Added: 10004 No instructions were found for 10004; the set is kept with its name and picture.');
  expect(readData('sets/lego/10004/set.txt')).toMatch(/^instructions_missing: \d{4}-\d{2}-\d{2}$/m);
  expect(log()).toContain('[lego/10004] no instructions found');
});

test('an old set that lego.com no longer lists comes from archive.org', async ({ page }) => {
  await page.goto('/');
  await addAndReload(page, '6081');
  await expect(page.locator('.card[data-id="lego/6081"] a.instruction')).toHaveCount(1);
  expect(readData('sets/lego/6081/set.txt')).toContain('source: archive.org\n');
  expect(log()).toContain('[lego/6081] ERROR: lego.com: failed to fetch');
});

test('scanned booklets are used only when switched on in config.json', async ({ page }) => {
  await page.goto('/');
  await add(page, '6082');
  await expect(errors(page)).toHaveText('We could not find set 6082. Check the number on the box.');
  expect(log()).toContain('no source knows this set');
  expect(exists('sets/lego/6082')).toBe(false);
  writeFileSync(resolve(DATA, 'config.json'), JSON.stringify({ sources: { brickinstructions: true } }));
  const reloaded = page.waitForEvent('load');
  await page.locator('#add-submit').click();
  await reloaded;
  await expect(page.locator('.card[data-id="lego/6082"] a.instruction')).toHaveCount(1);
  expect(readData('sets/lego/6082/set.txt')).toContain('source: brickinstructions.com\n');
  expect(exists('sets/lego/6082/scans.pdf')).toBe(true);
});

test('a number with several variants is not guessed: the dialog asks which one', async ({ page }) => {
  mkdirSync(resolve(DATA, 'catalog/rebrickable'), { recursive: true });
  writeFileSync(resolve(DATA, 'catalog/rebrickable/sets.csv'),
    'set_num,name,year,theme_id,num_parts,img_url\n6080-1,Old Castle,1984,1,600,\n6080-2,Old Castle Reissue,1990,1,,\n');
  const offered = await (await page.request.get('/api.php?action=variants&set_id=6080')).json();
  expect(offered.ambiguous).toBe(true);
  expect(offered.candidates.map((c) => [c.id, c.name, c.year])).toEqual([['lego/6080-1', 'Old Castle', 1984], ['lego/6080-2', 'Old Castle Reissue', 1990]]);
  await page.goto('/');
  await add(page, '10002 6080');
  const choices = page.locator('#add-choices');
  await expect(choices.locator('.choices-question')).toHaveText('Several sets have the number 6080. Which one is yours?');
  await expect(choices.locator('.choice')).toHaveText(['Old Castle#6080-1 · 1984 · 600 pieces', 'Old Castle Reissue#6080-2 · 1990']);
  await expect(choices.locator('.choice').first()).toBeFocused();
  await expect(errors(page)).toBeEmpty();
  // nothing is queued until the choice is made; the box keeps both numbers
  await expect(page.locator('#add-number')).toHaveValue('10002, 6080');
  expect(exists('sets/lego/6080')).toBe(false);
  expect(exists('sets/lego/10002/set.txt')).toBe(false);
  await axe(page, 'variant choice');
  const reloaded = page.waitForEvent('load');
  await choices.locator('.choice', { hasText: 'Reissue' }).click();
  await reloaded;
  expect(readData('sets/lego/6080-2/set.txt')).toContain('year: 1990\n');
  for (const id of ['10002', '6080-2']) await expect(page.locator(`.card[data-id="lego/${id}"]`)).toHaveClass(/is-new/);
  // the next time the number is owned, the choice says so
  await page.locator('#add-open').click();
  await add(page, '6080');
  await expect(page.locator('#add-choices .choice').nth(1)).toContainText('already in your collection');
});

test('a partly failed download keeps what arrived and says to try again', async ({ page }) => {
  await page.goto('/');
  await add(page, '10003');
  await expect(errors(page)).toHaveText('Set 10003 was added, but some files did not arrive. Try again later to get the rest.');
  await expect(page.locator('#add-cancel')).toHaveText('Close');
  const reloaded = page.waitForEvent('load');
  await page.keyboard.press('Escape');
  await reloaded;
  await expect(page.locator('.card[data-id="lego/10003"]')).toHaveClass(/is-new/);
  await expect(page.locator('.card[data-id="lego/10003"] a.instruction')).toHaveCount(1);
});

test('server and network errors while downloading', async ({ page }) => {
  await page.goto('/');
  await page.route('**/api.php?action=download', (route) => route.fulfill({ status: 500, json: { ok: false } }), { times: 1 });
  await add(page, '10002');
  await expect(errors(page)).toHaveText('Set 10002 could not be downloaded right now. Try again later.');
  await page.route('**/api.php?action=download', (route) => route.abort(), { times: 1 });
  await page.locator('#add-submit').click();
  await expect(errors(page)).toHaveText('Studstash did not answer. Check the connection and try again.');
  await expect(page.locator('#add-submit')).toBeEnabled();
  await page.route('**/api.php?action=download', (route) => route.fulfill({ status: 502, body: '<html>bad gateway</html>' }), { times: 1 });
  await page.locator('#add-submit').click();
  await expect(errors(page)).toHaveText('Studstash did not answer. Check the connection and try again.');
});

test('the dialog counts the files while a set downloads (#57)', async ({ page }) => {
  await page.goto('/');
  // the simulator's slow set: every file takes a moment, the server counts them
  const reloaded = page.waitForEvent('load');
  await add(page, '10021');
  await expect(page.locator('#add-progress-text')).toHaveText(/^Downloading the instructions for 10021: \d+ of \d+ files…$/, { timeout: 10000 });
  await reloaded;
  await expect(page.locator('.card[data-id="lego/10021"]')).toHaveClass(/is-new/);
});

test('progress phases and answers that come too late', async ({ page }) => {
  await page.goto('/');
  let release;
  const gate = new Promise((r) => { release = r; });
  await page.route('**/api.php?action=download', async (route) => { await gate; await route.continue(); }, { times: 1 });
  const answers = [
    { ok: true, active: true, phase: 'lookup', done: 0, total: 0 },
    { ok: true, active: true, phase: 'files', done: 2, total: 5 },
    { ok: true, active: true, phase: 'storing', done: 5, total: 5 },
    { ok: true, active: false, phase: '', done: 0, total: 0 },
  ];
  let n = 0;
  await page.route('**/api.php?action=progress**', (route) => (n < answers.length ? route.fulfill({ json: answers[n++] }) : route.abort()));
  await add(page, '10002');
  await expect(page.locator('#add-progress-text')).toHaveText('Downloading the instructions for 10002: 2 of 5 files…');
  await expect(page.locator('#add-progress-text')).toHaveText('Saving 10002…');
  await expect.poll(() => n).toBe(answers.length);
  // a failing poll changes nothing
  await page.waitForTimeout(400);
  await expect(page.locator('#add-progress-text')).toHaveText('Saving 10002…');
  const reloaded = page.waitForEvent('load');
  release();
  await reloaded;
});

test('a set from the lego.com page of December 2026 gets its booklets in order, the extra booklet last (#211)', async ({ page }) => {
  await page.goto('/');
  await addAndReload(page, '10032');
  const card = page.locator('.card[data-id="lego/10032"]');
  await expect(card.locator('.card-title')).toHaveText('Json Race Car');
  await expect(card.locator('a.instruction')).toHaveCount(3);
  const meta = readData('sets/lego/10032/set.txt');
  expect(meta).toContain('instruction: 6000322.pdf\ninstruction: 6000321.pdf\ninstruction: 6000320.pdf\n');
  expect(meta).toContain('extra_booklet: 6000320.pdf\n');
  expect(log()).toContain("[lego/10032] completed — 7 ok, 0 failed — 'Json Race Car'");

  await page.goto('/set.php?id=lego%2F10032');
  const booklets = page.locator('.set-booklets .booklet');
  await expect(booklets.locator('.booklet-name')).toHaveText(['Booklet 1', 'Booklet 2', 'Extra booklet']);
  await expect(booklets.nth(0).locator('img')).toHaveAttribute('src', /6000322\.png/);
  await booklets.nth(2).click();
  await expect(page).toHaveURL(/viewer\.php\?id=lego%2F10032&doc=3$/);
  await page.locator('#viewer-menu-btn').click();
  await expect(page.locator('.viewer-docs a')).toHaveText(['Booklet 1', 'Booklet 2', 'Extra booklet']);
});

test('a set whose page has no booklets yet is kept without instructions (#211)', async ({ page }) => {
  await page.goto('/');
  await add(page, '10033');
  await expect(page.locator('#add-dialog [data-other]')).toBeVisible();
  const reloaded = page.waitForEvent('load');
  await page.locator('#add-cancel').click();
  await reloaded;
  await expect(page.locator('.card[data-id="lego/10033"] .card-title')).toHaveText('Json Without Booklets');
  expect(readData('sets/lego/10033/set.txt')).toContain('instructions_missing: ');
  expect(log()).toContain('[lego/10033] lego.com: no instructions on the page');
});
