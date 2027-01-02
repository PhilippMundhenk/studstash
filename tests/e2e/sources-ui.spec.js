// The sources in the page (#52): the source choice in advanced mode, "no instructions found" with
// where to look, and one more copy of an owned set (#29).
import { test, expect, readData, axe, reloadedBy } from './fixtures.js';

const dialog = (page) => page.locator('#add-dialog');

async function add(page, numbers) {
  if (!(await dialog(page).isVisible())) await page.locator('#add-open').click();
  await page.locator('#add-number').fill(numbers);
  await page.locator('#add-submit').click();
}

test('advanced mode offers the enabled sources; a chosen one is used', async ({ page }) => {
  await page.goto('/');
  await page.locator('#add-open').click();
  await expect(page.locator('#add-source option')).toHaveText(['Automatic (every source in turn)', 'lego.com', 'archive.org', 'cobi.eu']);
  await axe(page, 'dialog with the source choice');
  await page.locator('#add-source').selectOption('lego.com');
  await add(page, '6081');
  await expect(page.locator('#add-error')).toHaveText('We could not find set 6081. Check the number on the box.');
  await page.locator('#add-source').selectOption('archive.org');
  await reloadedBy(page, () => page.locator('#add-submit').click());
  expect(readData('sets/lego/6081/set.txt')).toContain('source: archive.org\n');
  // a source that was switched off meanwhile
  await page.locator('#add-open').click();
  await page.locator('#add-source').selectOption('archive.org');
  await page.route('**/api.php?action=download', (route) => route.fulfill({ status: 400, json: { ok: false, error: 'Unknown or disabled source: archive.org', kind: 'source' } }), { times: 1 });
  await add(page, '10002');
  await expect(page.locator('#add-error')).toHaveText('archive.org is switched off in the settings. Choose another source or Automatic.');
});

test('a set without instructions says so and where to look', async ({ page }) => {
  await page.context().addCookies([{ name: 'show_sold', value: '1', url: 'http://127.0.0.1:8864/' }]);
  await page.goto('/');
  await add(page, '10004');
  await expect(page.locator('#add-dialog [data-other]')).toBeVisible();
  await reloadedBy(page, () => page.locator('#add-cancel').click());
  const card = page.locator('.card[data-id="lego/10004"]');
  await expect(card.locator('.missing-badge')).toHaveText('No instructions found');
  await expect(card.locator('.where-to-look a')).toHaveText(['LEGO.com', 'Instructions', 'BrickLink', 'Brickset', 'Rebrickable', 'archive.org', 'brickinstructions.com']);
  await expect(card.locator('.where-to-look a').last()).toHaveAttribute('href', 'https://lego.brickinstructions.com/lego_instructions/set/10004');
  // a set whose folder simply has no PDFs keeps the plain note
  await expect(page.locator('.card[data-id="lego/30699"] .missing-badge')).toHaveCount(0);
  await expect(page.locator('.card[data-id="lego/30699"] .instructions-empty')).toHaveText('No instructions found');
  await axe(page, 'card without instructions');
});

test('one more copy of a set already owned', async ({ page }) => {
  await page.goto('/');
  await add(page, '31099');
  await expect(page.locator('#add-error')).toHaveText('You already have Propellerflugzeug (31099), so it was not downloaded again.');
  const copy = page.locator('#add-copies .add-copy');
  await expect(copy).toHaveText('Add another copy of Propellerflugzeug');
  await copy.click();
  await expect(page.locator('#add-copies .add-copy-note')).toHaveText('Propellerflugzeug: you now have 2 copies.');
  expect(readData('sets/lego/31099/set.txt')).toContain('quantity: 2\n');
  await expect(page.locator('#add-cancel')).toHaveText('Close');
  await reloadedBy(page, () => page.locator('#add-cancel').click());
  await expect(page.locator('.card[data-id="lego/31099"] .copies-badge [aria-hidden]')).toHaveText('×2');
  await expect(page.locator('.card[data-id="lego/31099"]')).toHaveClass(/is-new/);
  // a failure says so
  await add(page, '31099');
  await page.route('**/api.php?action=add_copy', (route) => route.abort(), { times: 1 });
  await page.locator('#add-copies .add-copy').click();
  await expect(page.locator('#add-copies .add-copy-note')).toHaveText('Set 31099 could not be downloaded right now. Try again later.');
  expect(readData('sets/lego/31099/set.txt')).toContain('quantity: 2\n');
});

test.describe('simple mode', () => {
  test.use({ mode: 'simple' });

  test('no source choice, no links; adding a copy still works', async ({ page }) => {
    await page.goto('/');
    await page.locator('#add-open').click();
    await expect(page.locator('#add-source')).toHaveCount(0);
    await reloadedBy(page, () => add(page, '10004'));
    await expect(page.locator('.card[data-id="lego/10004"] .missing-badge')).toBeVisible();
    await expect(page.locator('.card[data-id="lego/10004"] .where-to-look')).toHaveCount(0);
    await add(page, '30640');
    await page.locator('#add-copies .add-copy').click();
    await expect(page.locator('#add-copies .add-copy-note')).toHaveText('Cute Pug: you now have 2 copies.');
  });
});
