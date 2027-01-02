// The status page and the health check (#36): facts, problems with a repair per set, the backfill
// button, simple mode and accessibility. Repairs download from the source simulator.
import { mkdirSync, writeFileSync, readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { execFileSync } from 'node:child_process';
import { test, expect, readData, DATA, LOG, axe, API_HEADERS, log, reloadedBy } from './fixtures.js';

function put(relative, content = '') {
  const path = resolve(DATA, relative);
  mkdirSync(resolve(path, '..'), { recursive: true });
  writeFileSync(path, content);
}

/** Opens the status page with disk use and problems measured already (#123: else they are measured in the background first). */
async function openStatus(page) {
  expect((await page.request.get('/api.php?action=status')).status()).toBe(200);
  await page.goto('/status.php');
}

const row = (page, id, kind) => page.locator(`.health-problem[data-id="${id}"][data-kind="${kind}"]`);

test('the health check answers for monitoring', async ({ page }) => {
  const res = await page.request.get('/api.php?action=health');
  expect(res.status()).toBe(200);
  expect(await res.json()).toEqual({ ok: true, version: 'dev', data: 'ok' });
});

test('the status page shows the facts and the sets with problems', async ({ page }) => {
  put('sets/lego/10002/set.txt', 'name: Broken Car\ninstruction: 6000011.pdf\n');
  put('sets/lego/10002/6000011.pdf', '');
  put('sets/lego/10009/.keep', '');
  put('source-check.txt', 'checked: 2026-12-01T06:00:00Z\nok\tlego.com\t10001\t\nFAIL\tarchive.org\t6080\t\tfirst PDF is not a real file of its kind\n');
  await page.request.get('/api.php?action=status');
  await page.goto('/');
  await page.locator('#menu-open').click();
  await page.locator('#drawer .drawer-link', { hasText: 'Status' }).click();
  await expect(page).toHaveTitle('Status · Studstash');
  const facts = page.locator('#health-facts');
  await expect(facts.locator('[data-field="version"]')).toHaveText('dev');
  await expect(facts.locator('[data-field="folder"]')).toContainText('writable');
  await expect(facts.locator('[data-field="disk"]')).toContainText('sets');
  await expect(facts.locator('[data-field="catalog"]')).toHaveText('Not downloaded');
  await expect(page.locator('[data-field="backfill"]')).toContainText('Not running');
  await expect(page.locator('#health-checks li')).toHaveCount(2);
  await expect(page.locator('#health-checks li.err')).toContainText('archive.org 6080: fails (first PDF is not a real file of its kind)');
  await expect(row(page, 'lego/30699', 'no_instructions')).toContainText('No instructions yet.');
  await expect(row(page, 'lego/10002', 'broken')).toContainText('6000011.pdf');
  await expect(row(page, 'lego/10009', 'empty')).toContainText('Empty folder');
  await expect(page.locator('#health-log-lines')).toBeVisible();
});

test('repair downloads a broken set again and keeps its name', async ({ page }) => {
  put('sets/lego/10002/set.txt', 'name: My Name\ninstruction: 6000011.pdf\n');
  put('sets/lego/10002/6000011.pdf', '');
  await openStatus(page);
  const item = row(page, 'lego/10002', 'broken');
  await item.getByRole('button', { name: 'Download again' }).click();
  await expect(item.locator('.health-result')).toHaveText('Repaired 10002', { timeout: 20000 });
  await expect(item.getByRole('button', { name: 'Download again' })).toBeHidden();
  expect(readFileSync(resolve(DATA, 'sets/lego/10002/6000011.pdf'), 'utf8').startsWith('%PDF')).toBe(true);
  expect(readData('sets/lego/10002/set.txt')).toContain('name: My Name\n');
  expect(log()).toContain('repair: removed the broken file 6000011.pdf');
  await page.reload();
  await expect(row(page, 'lego/10002', 'broken')).toHaveCount(0);
});

test('a set without instructions online can be ignored, is listed apart, and the mark can be taken away', async ({ page }) => {
  await openStatus(page);
  const item = row(page, 'lego/30699', 'no_instructions');
  await expect(item.getByRole('link', { name: 'Set page' })).toHaveAttribute('href', 'set.php?id=lego%2F30699');
  await expect(item.getByRole('link', { name: 'Rebrickable' })).toHaveAttribute('rel', 'noopener noreferrer');
  await expect(item).not.toContainText('lego/30699');
  await reloadedBy(page, () => item.getByRole('button', { name: 'Ignore' }).click());
  expect(readData('sets/lego/30699/set.txt')).toContain('instructions_ignored: ');
  const ignored = page.locator('#health-ignored-list .health-problem[data-id="lego/30699"]');
  await expect(ignored).toBeVisible({ timeout: 30000 });
  await expect(row(page, 'lego/30699', 'no_instructions')).toHaveCount(0);
  await reloadedBy(page, () => ignored.getByRole('button', { name: 'Stop ignoring' }).click());
  expect(readData('sets/lego/30699/set.txt')).not.toContain('instructions_ignored');
  await expect(row(page, 'lego/30699', 'no_instructions')).toBeVisible({ timeout: 30000 });
});

test('ignoring that fails says so and can be tried again', async ({ page }) => {
  await openStatus(page);
  const item = row(page, 'lego/30699', 'no_instructions');
  await page.route(/action=ignore/, (route) => route.fulfill({ status: 500, json: { ok: false, error: 'disk full' } }));
  await item.getByRole('button', { name: 'Ignore' }).click();
  await expect(item.locator('.health-result')).toContainText('Could not ignore the set: disk full');
  await page.unroute(/action=ignore/);
  await page.route(/action=ignore/, (route) => route.abort());
  await item.getByRole('button', { name: 'Ignore' }).click();
  await expect(item.locator('.health-result')).toContainText('Network error');
  await expect(item.getByRole('button', { name: 'Ignore' })).toBeEnabled();
});

test('a repair that fails says why and can be tried again; network errors too', async ({ page }) => {
  await openStatus(page);
  const item = row(page, 'lego/30699', 'no_instructions');
  const button = item.getByRole('button', { name: 'Download again' });
  await button.click();
  await expect(item.locator('.health-result')).toContainText('Could not repair: Download failed.', { timeout: 20000 });
  await expect(item.locator('.health-result')).toHaveClass(/err/);
  await expect(button).toBeEnabled();
  await page.route(/action=repair/, (route) => route.abort());
  await button.click();
  await expect(item.locator('.health-result')).toContainText('Network error');
  await expect(button).toBeEnabled();
});

test('problems that cannot be repaired have no button', async ({ page }) => {
  put('sets/custom/mine/note.txt', 'no set.txt');
  put('sets/lego/not-a-number/set.txt', 'x');
  await openStatus(page);
  await expect(row(page, 'custom/mine', 'broken')).toContainText('This brand has no online source.');
  await expect(row(page, 'lego/not-a-number', 'invalid_name').locator('button')).toHaveCount(0);
  const res = await page.request.post('/api.php?action=repair', { form: { set_id: 'custom/mine' }, headers: API_HEADERS });
  expect(res.status()).toBe(400);
  expect((await res.json()).kind).toBe('no_source');
});

test('the backfill button starts it and reports a refusal or a network error', async ({ page }) => {
  await openStatus(page);
  const note = page.locator('#health-backfill-status');
  const button = page.getByRole('button', { name: 'Run now' });
  await page.route(/action=backfill/, (route) => route.fulfill({ json: { ok: true, started: true } }));
  await button.click();
  await expect(note).toHaveText('Started. It runs in the background.');
  await page.unroute(/action=backfill/);
  await page.route(/action=backfill/, (route) => route.fulfill({ json: { ok: true, started: false } }));
  await button.click();
  await expect(note).toHaveText('Running');
  await page.unroute(/action=backfill/);
  await page.route(/action=backfill/, (route) => route.fulfill({ status: 500, json: { ok: false, error: 'boom' } }));
  await button.click();
  await expect(note).toHaveText('Could not start it: boom');
  await expect(note).toHaveClass(/err/);
  await page.unroute(/action=backfill/);
  await page.route(/action=backfill/, (route) => route.abort());
  await button.click();
  await expect(note).toContainText('Network error');
  await expect(button).toBeEnabled();
});

test('without problems the page says so and the source check was never run', async ({ page }) => {
  put('sets/lego/10002/set.txt', 'name: Fine\ninstruction: a.pdf\n');
  put('sets/lego/10002/a.pdf', '%PDF-1.4');
  put('sets/lego/30699/a.pdf', '%PDF-1.4');
  put('sets/lego/7696/a.pdf', '%PDF-1.4');
  put('sets/lego/30640/a.pdf', '%PDF-1.4');
  put('sets/lego/31099/a.pdf', '%PDF-1.4');
  await openStatus(page);
  await expect(page.locator('#health-no-problems, #health-problems-list')).toHaveCount(1);
  await expect(page.locator('#health-source-never')).toContainText('bin/source-check.php --record');
});

test('a source whose every lookup failed lately is warned about at the top (#211)', async ({ page }) => {
  const at = (msAgo) => new Date(Date.now() - msAgo).toISOString().replace(/\.\d{3}Z$/, 'Z');
  put('source-lookups.tsv', [
    `${at(20 * 86400000)}\tlego.com\tlego/90001\tok`,
    `${at(3600000)}\tlego.com\tlego/90002\tnone`,
    `${at(60000)}\tlego.com\tlego/90003\tfail`,
    `${at(60000)}\tarchive.org\tlego/90003\tok`,
    '',
  ].join('\n'));
  await openStatus(page);
  const warning = page.locator('.health-warning');
  await expect(warning).toHaveCount(1);
  await expect(warning).toHaveAttribute('data-source', 'lego.com');
  await expect(warning).toHaveAttribute('role', 'alert');
  await expect(warning).toContainText('lego.com found no instructions for any of the 2 sets looked up in the last 7 days.');
  await expect(warning).toContainText(`It last found instructions on ${at(20 * 86400000).slice(0, 10)}.`);
  await axe(page);
  // a lookup that finds instructions again ends the warning
  put('source-lookups.tsv', readData('source-lookups.tsv') + `${at(0)}\tlego.com\tlego/90004\tok\n`);
  await page.reload();
  await expect(page.locator('.health-warning')).toHaveCount(0);
});

/** bin/recheck.php as the hourly loop of start.sh runs it (#212); it only queues, the app's worker downloads. */
function recheckRun() {
  const env = { ...process.env, STUDSTASH_DATA_DIR: DATA, STUDSTASH_LOG_FILE: LOG, STUDSTASH_QUEUE_AUTOSTART: '0' };
  execFileSync('php', [resolve(import.meta.dirname, '../../bin/recheck.php'), DATA], { env });
}

const day = (offset = 0) => new Date(Date.now() + offset * 86400000).toISOString().slice(0, 10);

test('sets without instructions are listed with their next check; a later check brings the instructions (#212)', async ({ page }) => {
  // added before, when lego.com had no PDFs for it yet
  put('sets/lego/10002/set.txt', `name: Tiny Car\nadded: ${day()}\ninstructions_missing: ${day()}\n`);
  recheckRun();
  expect(log()).toContain('[recheck] migration: 1 LEGO sets without instructions since 2026-12-01 are checked again');
  expect(log()).toContain('[lego/10002] queued (recheck)');
  await openStatus(page);
  const item = page.locator('#health-recheck-list li[data-id="lego/10002"]');
  await expect(item).toContainText('Tiny Car (10002)');
  await expect(item).toContainText(`last checked ${day()}, next check ${day(1)}`);
  await axe(page);
  // the button: the worker of the app asks the simulator, which has the PDF now
  await item.locator('.health-recheck').click();
  await expect(item.locator('.health-result')).toHaveText('Added to the downloads; it is checked in the background.');
  await expect(item.locator('.health-recheck')).toBeDisabled();
  await expect.poll(() => readData('sets/lego/10002/set.txt'), { timeout: 20000 }).toContain('instruction: 6000011.pdf');
  expect(readData('sets/lego/10002/set.txt')).toContain(`instructions_arrived: ${day()}`);
  expect(log()).toContain('[lego/10002] new instructions arrived from lego.com');
  await page.goto('/');
  // #228: no "New instructions" badge on the card
  await expect(page.locator('.card[data-id="lego/10002"]')).toBeVisible();
  await expect(page.locator('.card[data-id="lego/10002"]')).not.toContainText('New instructions');
  await page.goto('/set.php?id=lego%2F10002');
  // #217: the sentence is gone from the set page
  await expect(page.locator('.set-title')).toHaveText('Tiny Car');
  await expect(page.locator('#set-new-instructions')).toHaveCount(0);
  // the next run drops it from the list
  recheckRun();
  await openStatus(page);
  await expect(page.locator('#health-recheck-none')).toBeVisible();
});

test('Check again now says when it could not be done (#212)', async ({ page }) => {
  put('sets/lego/10004/set.txt', 'name: Retired Set\ninstructions_missing: 2026-11-01\n');
  put('recheck.tsv', 'id\tsince\tlast\tnext\tchecks\nlego/10004\t2026-11-01\t2026-12-01\t2026-12-31\t3\n');
  await openStatus(page);
  const item = page.locator('#health-recheck-list li[data-id="lego/10004"]');
  await expect(item).toContainText('last checked 2026-12-01, next check 2026-12-31');
  await page.route('**/api.php?action=recheck', (route) => route.fulfill({ json: { ok: false, error: 'boom' } }));
  await item.locator('.health-recheck').click();
  await expect(item.locator('.health-result')).toHaveText('Could not check again: boom');
  await expect(item.locator('.health-recheck')).toBeEnabled();
  await page.unroute('**/api.php?action=recheck');
  await page.route('**/api.php?action=recheck', (route) => route.abort());
  await item.locator('.health-recheck').click();
  await expect(item.locator('.health-result')).toHaveClass(/err/);
  await expect(item.locator('.health-recheck')).toBeEnabled();
});

test.describe('simple mode', () => {
  test.use({ mode: 'simple' });

  test('shows nothing of the server and refuses the API', async ({ page }) => {
    await page.goto('/status.php');  // simple mode: nothing is measured
    await expect(page.locator('#health-simple')).toBeVisible();
    await expect(page.locator('#health-facts')).toHaveCount(0);
    await expect(page.locator('#drawer .drawer-link', { hasText: 'Status' })).toHaveCount(0);
    const status = await page.request.get('/api.php?action=status');
    expect(status.status()).toBe(403);
    expect((await status.json()).kind).toBe('simple_mode');
    const repair = await page.request.post('/api.php?action=repair', { form: { set_id: '30699' }, headers: API_HEADERS });
    expect(repair.status()).toBe(403);
    expect((await repair.json()).kind).toBe('simple_mode');
    const recheck = await page.request.post('/api.php?action=recheck', { form: { set_id: '30699' }, headers: API_HEADERS });
    expect(recheck.status()).toBe(403);
    expect((await recheck.json()).kind).toBe('simple_mode');
  });
});

for (const theme of ['light', 'dark']) {
  test(`status page is accessible: ${theme}`, async ({ page }) => {
    put('sets/lego/10009/.keep', '');
    put('source-check.txt', 'checked: 2026-12-01T06:00:00Z\nFAIL\tarchive.org\t6080\t\tproblem\n');
    await page.emulateMedia({ colorScheme: theme });
    await openStatus(page);
    await axe(page, `status ${theme}`);
  });
}

test('disk use and problems are measured in the background, the page reloads itself (#123)', async ({ page }) => {
  put('sets/lego/10009/.keep', '');
  await page.goto('/status.php');
  await expect(page.locator('#health-measured')).toHaveAttribute('data-measuring', '1');
  await expect(page.locator('#health-problems-pending')).toHaveText('Being measured …');
  await expect(page.locator('[data-field="disk"]')).toContainText('Being measured');
  await reloadedBy(page, async () => {});
  await expect(page.locator('#health-measured')).toHaveAttribute('data-measuring', '0');
  await expect(page.locator('#health-measured')).toContainText('Disk use and problems as measured at');
  await expect(row(page, 'lego/10009', 'empty')).toBeVisible();
  // a new set folder makes the measurement old
  put('sets/lego/10010/.keep', '');
  await page.reload();
  await expect(page.locator('#health-measured')).toHaveAttribute('data-measuring', '1');
  // a look that fails stops asking; the next visit shows what was measured
  await page.route(/measured=1/, (route) => route.abort());
  await page.waitForTimeout(1500);
});
