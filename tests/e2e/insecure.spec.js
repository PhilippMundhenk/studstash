// Plain http on a LAN-like address (#196): the page is not a secure context there (no crypto.subtle,
// no service worker, no clipboard), so every base function must work without them. Runs in the
// "insecure-origin" project: http://studstash.test:PORT mapped to 127.0.0.1 by Chromium.
// The fixture fails a test on any script error of the page.
import { writeFileSync, readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { test, expect, DATA, API_HEADERS, axe } from './fixtures.js';
import { SIM_PORT, INSECURE_HOST } from '../../playwright.config.js';

/** A request from inside the page: Playwright's own request client does not use the browser's host mapping. */
const fetched = (page, url, init = {}) => page.evaluate(async ([u, i]) => {
  const r = await fetch(u, i);
  return { status: r.status, type: r.headers.get('content-type'), text: r.headers.get('content-type') === 'application/zip' ? '' : await r.text() };
}, [url, init]);

const consoleErrors = [];
test.beforeEach(async ({ page }) => {
  consoleErrors.length = 0;
  page.on('console', (m) => { if (m.type() === 'error') consoleErrors.push(m.text()); });
});
test.afterEach(() => {
  expect(consoleErrors, 'no console errors').toEqual([]);
});

test('the origin really is insecure', async ({ page }) => {
  await page.goto('/');
  expect(new URL(page.url()).hostname).toBe(INSECURE_HOST);
  const secure = await page.evaluate(() => ({ secure: window.isSecureContext, subtle: typeof crypto.subtle, worker: 'serviceWorker' in navigator, caches: 'caches' in window, uuid: typeof crypto.randomUUID, clipboard: typeof navigator.clipboard, wake: 'wakeLock' in navigator }));
  expect(secure.secure).toBe(false);
  expect(secure.subtle).toBe('undefined');
  expect(secure.worker).toBe(false);
});

test('adds a set, opens its page and the viewer', async ({ page }) => {
  await page.goto('/');
  await page.locator('#add-open').click();
  await page.locator('#add-number').fill('10001');
  const reloaded = page.waitForEvent('load');
  await page.locator('#add-submit').click();
  await reloaded;
  await expect(page.locator('.card', { hasText: '10001' }).first()).toBeVisible();
  await axe(page, 'the sets page on plain http');
  await page.goto(`/viewer.php?id=${encodeURIComponent('lego/10001')}`);
  await expect(page.locator('#viewer-canvas')).toBeVisible();
  await expect(page.locator('#viewer-message')).toBeHidden();
  // full screen and wake lock are not there or refused: the buttons must not throw
  await page.mouse.move(10, 300);
  await page.locator('#viewer-menu-btn').click();
  await expect(page.locator('#viewer-menu-panel')).toBeVisible();
  await page.keyboard.press('ArrowRight');
  await expect(page.locator('#viewer-canvas')).toBeVisible();
});

test('the parts library, the exports and the backup', async ({ page }) => {
  writeFileSync(resolve(DATA, 'config.json'), JSON.stringify({ catalog: { base_url: `http://127.0.0.1:${SIM_PORT}/media/downloads` } }));
  await page.goto('/');
  const res = await fetched(page, '/api.php?action=catalog_refresh', { method: 'POST', headers: API_HEADERS });
  expect(JSON.parse(res.text).result).toBe('updated');
  await page.goto('/parts.php');
  await expect(page).toHaveTitle('Parts · Studstash');
  await expect(page.locator('#parts-summary')).toHaveText('6 different parts, 17 pieces');
  await axe(page, 'the parts page on plain http');
  const csv = await fetched(page, '/parts-export.php?format=rebrickable');
  expect(csv.text).toContain('Part,Color,Quantity');
  const backup = await fetched(page, '/backup-download.php');
  expect([backup.status, backup.type]).toEqual([200, 'application/zip']);
  await page.goto('/backup.php');
  await expect(page.locator('main')).toBeVisible();
});

test('the settings are saved', async ({ page }) => {
  await page.goto('/settings.php');
  await axe(page, 'settings on plain http');
  const days = page.locator('#setting-backfill-retry_days');
  await days.fill('14');
  await days.press('Tab');
  await expect(days.locator('xpath=..').locator('.form-status')).toHaveText('Saved.');
});

test('3D models: the import by hand and the Studbench link work on plain http (#203)', async ({ page }) => {
  const bench = 'http://192.168.1.20:8080';
  writeFileSync(resolve(DATA, 'config.json'), JSON.stringify({ omr: { enabled: true }, integrations: { studbench_origins: [bench] } }));
  await page.goto('/');
  const added = await fetched(page, '/api.php?action=download', { method: 'POST', headers: { ...API_HEADERS, 'Content-Type': 'application/x-www-form-urlencoded' }, body: 'set_id=10001' });
  expect(JSON.parse(added.text).ok).toBe(true);
  await page.goto('/set.php?id=lego/10001');
  await expect(page.getByRole('link', { name: 'Find the 3D model on LDraw.org' })).toHaveAttribute('href', 'https://library.ldraw.org/omr/set/10001-1');
  await page.locator('#model-upload input[type=file]').setInputFiles(resolve(import.meta.dirname, '../fixtures/omr/10001-1 - Sample Plane.mpd'));
  const reloaded = page.waitForEvent('load');
  await page.locator('#model-upload').getByRole('button', { name: 'Add', exact: true }).click();
  await reloaded;
  await expect(page.locator('.model-row')).toHaveCount(1);
  const file = `${new URL(page.url()).origin}/model-api.php?action=file&id=lego%2F10001&n=1`;
  expect(new URL(file).hostname).toBe(INSECURE_HOST);
  await expect(page.getByRole('link', { name: 'Open in Studbench' })).toHaveAttribute('href', `${bench}/?open=${encodeURIComponent(file)}`);
  await axe(page, 'the 3D models of a set on plain http');
});

test('a picture pasted on the set page is added without the clipboard API (#217)', async ({ page }) => {
  await page.goto('/set.php?id=lego%2F30699');
  await page.evaluate(() => {
    const png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
    const transfer = new DataTransfer();
    transfer.items.add(new File([Uint8Array.from(atob(png), (c) => c.charCodeAt(0))], 'image.png', { type: 'image/png' }));
    document.body.dispatchEvent(new ClipboardEvent('paste', { clipboardData: transfer, bubbles: true, cancelable: true }));
  });
  await expect.poll(() => readFileSync(resolve(DATA, 'sets/lego/30699/set.txt'), 'utf8'), { timeout: 10000 }).toMatch(/^added_picture: added-/m);
  await expect(page.locator('.picture-item')).toHaveCount(2);
});
