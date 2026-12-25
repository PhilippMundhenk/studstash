// One set's page: copies owned (#29) multiply its parts in the library; its parts list.
import { writeFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { test, expect, readData, DATA, API_HEADERS, axe } from './fixtures.js';
import { SIM_PORT } from '../../playwright.config.js';

async function withCatalog(page) {
  writeFileSync(resolve(DATA, 'config.json'), JSON.stringify({ catalog: { base_url: `http://127.0.0.1:${SIM_PORT}/media/downloads` } }));
  const res = await page.request.post('/api.php?action=catalog_refresh', { headers: API_HEADERS });
  expect((await res.json()).result).toBe('updated');
}

test('two copies of a set count twice in the parts library', async ({ page }) => {
  await withCatalog(page);
  await page.goto('/parts.php');
  await expect(page.locator('#parts-summary')).toHaveText('6 different parts, 17 pieces');
  await page.locator('.part-row', { hasText: '3003' }).getByRole('link', { name: '30640' }).click();
  await expect(page).toHaveURL(/set\.php\?id=lego%2F30640$/);
  await expect(page.locator('.set-title')).toHaveText('Cute Pug');
  await expect(page.locator('#counted')).toHaveText('Per copy; the parts library counts them 1 times.');
  await expect(page.locator('.part-row')).toHaveCount(1);
  await page.locator('#quantity').fill('2');
  await page.getByRole('button', { name: 'Save', exact: true }).click();
  await expect(page.locator('#quantity-status')).toHaveText('Saved: 2 copies.');
  await expect(page.locator('#counted')).toHaveText('Per copy; the parts library counts them 2 times.');
  expect(readData('sets/lego/30640/set.txt')).toContain('quantity: 2\n');
  // goto, not a click: the coverage of this page's script is collected before a goto
  await expect(page.getByRole('link', { name: 'Show in the parts library' })).toHaveAttribute('href', 'parts.php?set=lego%2F30640');
  await page.goto('/parts.php?set=lego%2F30640');
  await expect(page.locator('#parts-set')).toHaveValue('lego/30640');
  await expect(page.locator('.part-row:visible .qty')).toHaveText('6');
  await page.locator('#parts-set').selectOption('');
  await expect(page.locator('#parts-summary')).toHaveText('6 different parts, 20 pieces');
});

test('errors while saving are shown', async ({ page }) => {
  await page.goto('/set.php?id=lego/7696');
  await expect(page.locator('.empty')).toContainText('No parts list yet');
  await page.route(/action=quantity/, (route) => route.fulfill({ status: 400, json: { ok: false, error: 'Quantity must be a whole number from 1 to 999' } }));
  await page.getByRole('button', { name: 'Save', exact: true }).click();
  await expect(page.locator('#quantity-status')).toHaveText('Could not save: Quantity must be a whole number from 1 to 999');
  await expect(page.locator('#quantity-status')).toHaveClass(/err/);
  await page.unroute(/action=quantity/);
  await page.route(/action=quantity/, (route) => route.abort());
  await page.getByRole('button', { name: 'Save', exact: true }).click();
  await expect(page.locator('#quantity-status')).toHaveText(/^Network error/);
  // the server refuses what the form would not send
  const res = await page.request.post('/api.php?action=quantity', { headers: API_HEADERS, form: { set_id: 'lego/7696', quantity: '0' } });
  expect(res.status()).toBe(400);
});

test('a set that does not exist', async ({ page }) => {
  const res = await page.goto('/set.php?id=lego/99999');
  expect(res.status()).toBe(404);
  await expect(page.locator('.empty')).toHaveText('This set does not exist.');
});

for (const theme of ['light', 'dark']) {
  test(`set page is accessible: ${theme}`, async ({ page }) => {
    await withCatalog(page);
    await page.emulateMedia({ colorScheme: theme });
    await page.goto('/set.php?id=lego/31099');
    await axe(page, `set ${theme}`);
  });
}

test('the set page belongs to Sets and leads back to where it was opened (#120)', async ({ page }) => {
  await page.goto('/');
  await page.locator('.card[data-id="lego/30640"] .card-link').click();
  await expect(page.locator('.nav-link[aria-current="page"]')).toHaveText('Sets');
  await expect(page.locator('#set-back')).toHaveAttribute('href', '/');
  await page.goto('/tags.php');
  await page.goto('/set.php?id=lego/30640', { referer: 'http://127.0.0.1:8864/parts.php?set=lego%2F30640' });
  await expect(page.locator('#set-back')).toHaveAttribute('href', '/parts.php?set=lego%2F30640');
  // opened directly: back to the collection
  await page.goto('/set.php?id=lego/30640', { referer: '' });
  await expect(page.locator('#set-back')).toHaveAttribute('href', './');
  // from another site: back to the collection too
  await page.goto('/set.php?id=lego/30640', { referer: 'https://elsewhere.example/' });
  await expect(page.locator('#set-back')).toHaveAttribute('href', './');
});

test('the set page shows the booklet covers with their names (#128)', async ({ page }) => {
  await page.goto('/set.php?id=lego%2F31099');
  const booklets = page.locator('.set-booklets .booklet');
  await expect(booklets).toHaveCount(2);
  await expect(booklets.locator('.booklet-name')).toHaveText(['Booklet 1', 'Booklet 2']);
  await expect(booklets.nth(0).locator('img')).toHaveAttribute('src', /1100001\.png/);
  await expect(booklets.nth(1).locator('img')).toHaveAttribute('src', /1100002\.png/);
  const box = await booklets.nth(0).locator('.booklet-cover').boundingBox();
  expect(box.height).toBeGreaterThan(100);
  await expect(page.getByRole('link', { name: 'Open instructions 1' })).toHaveCount(0);
  await booklets.nth(1).click();
  await expect(page).toHaveURL(/viewer\.php\?id=lego%2F31099&doc=2$/);
});
