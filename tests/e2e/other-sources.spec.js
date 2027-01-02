// Switched-off sources on the person's click (#225): the add dialog and the card of a set without
// instructions name them; "Look" asks one source about one set, "Download" fetches the set from it
// for this set only, "Switch on" turns it on for every set. Nothing is fetched without the click.
import { mkdirSync, writeFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { test, expect, readData, exists, log, DATA, axe, reloadedBy } from './fixtures.js';

const dialog = (page) => page.locator('#add-dialog');
const panel = (page) => page.locator('#add-dialog [data-other]');
const scans = (root) => root.locator('.other-source[data-source="brickinstructions.com"]');
const config = () => JSON.parse(readData('config.json'));

async function add(page, number) {
  if (!(await dialog(page).isVisible())) await page.locator('#add-open').click();
  await page.locator('#add-number').fill(number);
  await page.locator('#add-submit').click();
}

/** The Rebrickable catalog knows the old set 6093, which lego.com answers with its generic page. */
function catalog() {
  mkdirSync(resolve(DATA, 'catalog/rebrickable'), { recursive: true });
  writeFileSync(resolve(DATA, 'catalog/rebrickable/sets.csv'), 'set_num,name,year,theme_id,num_parts,img_url\n6093-1,Old Saucer,1979,1,45,\n');
}

test('a set no switched-on source knows: the add dialog offers the switched-off one, one click looks, a second downloads', async ({ page }) => {
  await page.goto('/');
  await add(page, '6082');
  await expect(page.locator('#add-error')).toHaveText('We could not find set 6082. Check the number on the box.');
  await expect(panel(page)).toBeVisible();
  await expect(panel(page).locator('.other-kept')).toBeHidden();
  await expect(scans(panel(page)).locator('.other-reason')).toContainText('the site has no terms of use');
  await expect(panel(page).locator('.other-source')).toHaveCount(1);
  expect(log()).not.toContain('brickinstructions');
  await axe(page, 'add dialog with the switched-off sources');

  await scans(panel(page)).locator('.other-look').click();
  await expect(scans(panel(page)).locator('.other-result')).toHaveText('brickinstructions.com has scans for this set (pages: 3).');
  await expect(scans(panel(page)).locator('.other-get')).toBeFocused();
  expect(exists('sets/lego/6082')).toBe(false);
  expect(log()).toContain('[lego/6082] looking on brickinstructions.com for this set only, on request');

  await reloadedBy(page, () => scans(panel(page)).locator('.other-get').click());
  await expect(page.locator('.card[data-id="lego/6082"] a.instruction')).toHaveCount(1);
  expect(readData('sets/lego/6082/set.txt')).toContain('source: brickinstructions.com\n');
  expect(exists('sets/lego/6082/scans.pdf')).toBe(true);
  expect(config().sources.brickinstructions).toBe(false);
  await expect(page.locator('#status')).toHaveText('Added: 6082');
});

test('an old set on lego.com\'s generic page is kept from the catalog; its card looks elsewhere', async ({ page }) => {
  catalog();
  await page.goto('/');
  await add(page, '6093');
  await expect(panel(page).locator('.other-kept')).toHaveText('Set 6093 is kept with its name and picture, but the sources that are switched on have no instructions for it.');
  await expect(page.locator('#add-cancel')).toHaveText('Close');
  expect(readData('sets/lego/6093/set.txt')).toContain('name: Old Saucer\n');
  expect(readData('sets/lego/6093/set.txt')).toMatch(/^instructions_missing: \d{4}-\d{2}-\d{2}$/m);
  expect(log()).toContain('[lego/6093] lego.com: does not know the set');
  expect(log()).not.toContain('brickinstructions');
  await reloadedBy(page, () => page.locator('#add-cancel').click());
  const card = page.locator('.card[data-id="lego/6093"]');
  await expect(card.locator('.card-title')).toHaveText('Old Saucer');
  await expect(page.locator('#status')).toContainText('No instructions were found for 6093');

  await card.locator('.other-open').click();
  const other = page.locator('#other-dialog');
  await expect(other).toBeVisible();
  await expect(page.locator('#other-dialog-title')).toHaveText('Other places for set 6093');
  await expect(scans(other).locator('.other-look')).toBeFocused();
  await axe(page, 'dialog of the switched-off sources');
  await scans(other).locator('.other-look').click();
  await expect(scans(other).locator('.other-result')).toHaveText('brickinstructions.com has scans for this set (pages: 2).');
  await page.locator('#other-close').click();
  await expect(other).toBeHidden();
  // opened again: a fresh start
  await card.locator('.other-open').click();
  await expect(scans(other).locator('.other-result')).toHaveText('');
  await expect(scans(other).locator('.other-get')).toBeHidden();
  await scans(other).locator('.other-look').click();
  await reloadedBy(page, () => scans(other).locator('.other-get').click());
  await expect(page.locator('.card[data-id="lego/6093"] a.instruction')).toHaveCount(1);
  const meta = readData('sets/lego/6093/set.txt');
  expect(meta).toContain('name: Old Saucer\n');
  expect(meta).toContain('instructions_arrived: ');
  expect(meta).not.toContain('instructions_missing');
  await expect(page.locator('.card[data-id="lego/6093"] .other-open')).toHaveCount(0);
});

test('a source with nothing, one that fails, and a network failure say so', async ({ page }) => {
  await page.goto('/');
  await add(page, '6092');
  const item = scans(panel(page));
  await item.locator('.other-look').click();
  await expect(item.locator('.other-result')).toHaveText('brickinstructions.com has nothing for this set.');
  await expect(item.locator('.other-get')).toBeHidden();
  await add(page, '6091');
  await item.locator('.other-look').click();
  await expect(item.locator('.other-result')).toHaveText('brickinstructions.com could not be reached. Try again later.');
  await page.route('**/api.php?action=source_look', (route) => route.abort(), { times: 1 });
  await item.locator('.other-look').click();
  await expect(item.locator('.other-result')).toHaveText('The server could not be reached. Check your connection and try again.');
  await page.route('**/api.php?action=source_look', (route) => route.fulfill({ status: 403, json: { ok: false, kind: 'simple_mode' } }), { times: 1 });
  await item.locator('.other-look').click();
  await expect(item.locator('.other-result')).toHaveText('Could not ask brickinstructions.com.');
  await expect(item.locator('.other-look')).toBeEnabled();

  // the download fails, or the server cannot be reached
  await add(page, '6082');
  await item.locator('.other-look').click();
  await expect(item.locator('.other-get')).toBeVisible();
  await page.route('**/api.php?action=download', (route) => route.fulfill({ status: 500, json: { ok: false, error: 'all downloads failed', kinds: { 'lego/6082': 'failed' } } }), { times: 1 });
  await item.locator('.other-get').click();
  await expect(item.locator('.other-result')).toHaveText('The download from brickinstructions.com did not work.');
  await expect(item.locator('.other-get')).toBeEnabled();
  await page.route('**/api.php?action=download', (route) => route.abort(), { times: 1 });
  await item.locator('.other-get').click();
  await expect(item.locator('.other-result')).toHaveText('The server could not be reached. Check your connection and try again.');
  expect(exists('sets/lego/6082')).toBe(false);
});

test('a source is switched on for every set from the offer', async ({ page }) => {
  await page.goto('/');
  await add(page, '6082');
  const item = scans(panel(page));
  await page.route('**/settings-api.php?action=set', (route) => route.fulfill({ status: 409, json: { ok: false, error: 'Set by the environment of the container', kind: 'environment' } }), { times: 1 });
  await item.locator('.other-enable').click();
  await expect(item.locator('.other-result')).toHaveText('The container\'s environment sets this switch; change it there.');
  await page.route('**/settings-api.php?action=set', (route) => route.fulfill({ status: 500, json: { ok: false, error: 'Could not write config.json' } }), { times: 1 });
  await item.locator('.other-enable').click();
  await expect(item.locator('.other-result')).toHaveText('The setting could not be changed.');
  await page.route('**/settings-api.php?action=set', (route) => route.abort(), { times: 1 });
  await item.locator('.other-enable').click();
  await expect(item.locator('.other-result')).toHaveText('The server could not be reached. Check your connection and try again.');
  expect(config().sources.brickinstructions).toBe(false);
  await item.locator('.other-enable').click();
  await expect(item.locator('.other-result')).toHaveText('brickinstructions.com is now switched on for every set.');
  await expect(item.locator('.other-enable')).toBeHidden();
  expect(config().sources.brickinstructions).toBe(true);
  // switched on, the normal download finds the scans
  await reloadedBy(page, () => page.locator('#add-submit').click());
  expect(readData('sets/lego/6082/set.txt')).toContain('source: brickinstructions.com\n');
});

test('archive.org is offered too when it was switched off', async ({ page }) => {
  writeFileSync(resolve(DATA, 'config.json'), JSON.stringify({ sources: { archive_org: false } }));
  await page.goto('/');
  await add(page, '6081');
  await expect(panel(page).locator('.other-source')).toHaveCount(2);
  const archive = panel(page).locator('.other-source[data-source="archive.org"]');
  await expect(archive.locator('.other-reason')).toContainText('archive.org keeps instruction PDFs that people uploaded');
  await archive.locator('.other-look').click();
  await expect(archive.locator('.other-result')).toHaveText('archive.org has PDF instructions for this set (files: 1).');
  await reloadedBy(page, () => archive.locator('.other-get').click());
  expect(readData('sets/lego/6081/set.txt')).toContain('source: archive.org\n');
});

test.describe('simple mode', () => {
  test.use({ mode: 'simple' });

  test('shows no offer and keeps the old flow', async ({ page }) => {
    catalog();
    await page.goto('/');
    await expect(page.locator('[data-other]')).toHaveCount(0);
    await expect(page.locator('#other-dialog')).toHaveCount(0);
    await add(page, '6082');
    await expect(page.locator('#add-error')).toHaveText('We could not find set 6082. Check the number on the box.');
    await reloadedBy(page, () => add(page, '6093'));
    await expect(page.locator('.card[data-id="lego/6093"] .card-title')).toHaveText('Old Saucer');
    await expect(page.locator('.card[data-id="lego/6093"] .other-open')).toHaveCount(0);
    expect(log()).not.toContain('brickinstructions');
  });
});
