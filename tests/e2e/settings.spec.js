// The settings page (#90): every key of config.json, saved at once; the admin PIN; read only in
// simple mode and for what the container sets.
import { test, expect, readData, axe, reloadedBy } from './fixtures.js';

const config = () => JSON.parse(readData('config.json'));

test('settings are saved at once and checked', async ({ page }) => {
  await page.goto('/');
  await page.locator('#menu-open').click();
  await page.locator('.drawer-link', { hasText: 'Settings' }).click();
  await expect(page).toHaveURL(/settings\.php$/);
  await axe(page, 'settings');
  const scans = page.locator('#setting-sources-brickinstructions');
  await scans.check();
  await expect(scans.locator('xpath=..').locator('.form-status')).toHaveText('Saved.');
  expect(config().sources.brickinstructions).toBe(true);
  const days = page.locator('#setting-backfill-retry_days');
  await days.fill('14');
  await days.press('Tab');
  await expect(days.locator('xpath=..').locator('.form-status')).toHaveText('Saved.');
  expect(config().backfill.retry_days).toBe(14);
  // set by the environment of the test server: shown, not changeable
  await expect(page.locator('#setting-http-delay_ms')).toHaveAttribute('readonly', '');
  const url = page.locator('#setting-catalog-base_url');
  await url.fill('ftp://example.org');
  await url.press('Tab');
  await expect(url.locator('xpath=..').locator('.form-status')).toHaveText('Must be a web address (http:// or https://)');
  await url.fill('https://example.org/downloads/');
  await url.press('Tab');
  await expect(url).toHaveValue('https://example.org/downloads');
  // the address links to Studbench open (#219): checked, saved, normalized
  const bench = page.locator('#setting-integrations-studbench_url');
  await bench.fill('bench.lan');
  await bench.press('Tab');
  await expect(bench.locator('xpath=..').locator('.form-status')).toContainText('Must be a web address');
  await bench.fill('HTTP://192.168.1.20:8080/');
  await bench.press('Tab');
  await expect(bench).toHaveValue('http://192.168.1.20:8080');
  expect(config().integrations.studbench_url).toBe('http://192.168.1.20:8080');
  // what the container sets cannot be changed here
  await expect(page.locator('#setting-log-file')).toHaveAttribute('readonly', '');
  // the network fails
  await page.route('**/settings-api.php?action=set', (route) => route.abort(), { times: 1 });
  await scans.uncheck();
  await expect(scans.locator('xpath=..').locator('.form-status')).toContainText('Network error:');
});

test('the admin PIN is set, checked and removed', async ({ page }) => {
  await page.goto('/settings.php');
  await expect(page.locator('#pin-current')).toHaveCount(0);
  await page.locator('#pin-new').fill('12');
  await page.locator('#pin-change button').click();
  await expect(page.locator('#pin-status')).toHaveText('A PIN has 4 to 12 digits.');
  await page.locator('#pin-new').fill('2468');
  await reloadedBy(page, () => page.locator('#pin-change button').click());
  expect(config().admin.pin).toBe('2468');
  // this browser stays in advanced mode with the new PIN
  await expect(page.locator('html')).toHaveAttribute('data-mode', 'advanced');
  await expect(page.locator('.mode-switch')).toHaveAttribute('data-pin', '1');
  await page.locator('#pin-current').fill('1111');
  await page.locator('#pin-new').fill('');
  await page.locator('#pin-change button').click();
  await expect(page.locator('#pin-status')).toHaveText('That PIN is not right.');
  await page.locator('#pin-current').fill('2468');
  await reloadedBy(page, () => page.locator('#pin-change button').click());
  expect(config().admin.pin).toBe('');
  await expect(page.locator('#pin-current')).toHaveCount(0);
});

test.describe('simple mode', () => {
  test.use({ mode: 'simple' });

  test('shows the settings without a way to change them', async ({ page }) => {
    await page.goto('/settings.php');
    await expect(page.locator('.page-intro')).toHaveText('These are the settings of this Studstash.');
    await expect(page.locator('#setting-sources-brickinstructions')).toHaveText(/^(On|Off)$/);
    await expect(page.locator('.setting input')).toHaveCount(0);
    await expect(page.locator('#pin-change')).toHaveCount(0);
    await page.locator('#menu-open').click();
    await expect(page.locator('.drawer-link', { hasText: 'Settings' })).toHaveCount(0);
    await axe(page, 'settings simple');
  });
});

test('the label printer token is typed once and never shown again (#179)', async ({ page }) => {
  await page.goto('/settings.php');
  const field = page.locator('#setting-labeler-token');
  await expect(field).toHaveAttribute('type', 'password');
  await field.fill('tok-secret-value-9f3a');
  await field.press('Tab');
  await expect(page.locator('#setting-labeler-token-saved')).toHaveText('A key is saved (ends in 9f3a). Type a new one to replace it.');
  expect(config().labeler.token).toBe('tok-secret-value-9f3a');
  for (const url of ['/settings.php', '/status.php', '/backup.php']) {
    await page.goto(url);
    expect(await page.content()).not.toContain('tok-secret-value-9f3a');
  }
});
