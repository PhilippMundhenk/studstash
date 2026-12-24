// COBI sets (#62, #207) through the real API against the simulator (tools/source-sim/CobiSim.php):
// names and pictures from the shop on cobi.com, manuals only when switched on (they are not online
// since December 2026), the instructions added by hand meanwhile.
import { writeFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { test, expect, API_HEADERS, readData, exists, DATA, reloadedBy, axe } from './fixtures.js';

const PDF = Buffer.from('%PDF-1.4\n% synthetic booklet\n%%EOF\n');
const download = async (page, id) => (await page.request.post('/api.php?action=download', { headers: API_HEADERS, form: { set_id: id } })).json();

test('a COBI set gets its name and picture from the shop; the instructions are added by hand', async ({ page }) => {
  const data = await download(page, 'cobi/9001');
  expect(data.ok, JSON.stringify(data)).toBe(true);
  expect(data.sources).toEqual({ 'cobi/9001': 'cobi.eu' });
  const meta = readData('sets/cobi/9001/set.txt');
  expect(meta).toContain('name: Sample Tank\n');
  expect(meta).toContain('image: 9001-box-front.png\n');
  expect(meta).toContain('instructions_missing: ');
  expect(exists('sets/cobi/9001/publication.pdf')).toBe(false);

  await page.goto('/set.php?id=cobi%2F9001');
  await expect(page.locator('#set-no-cobi-manuals')).toContainText('COBI offers no building instructions online at the moment.');
  await expect(page.locator('#set-no-cobi-manuals')).toContainText('brand COBI, number 9001.');
  await axe(page, 'COBI set without manuals');

  // as the note says: + then "Add by hand", brand COBI, number 9001
  await page.goto('/');
  await page.locator('#add-open').click();
  await page.locator('.brand-chip[data-brand="custom"]').click();
  await page.locator('#manual-brand').selectOption('cobi');
  await page.locator('#manual-name').fill('Sample Tank');
  await page.locator('#manual-number').fill('9001');
  await page.locator('#manual-files').setInputFiles([{ name: 'tank.pdf', mimeType: 'application/pdf', buffer: PDF }]);
  await reloadedBy(page, () => page.locator('#manual-submit').click());
  const after = readData('sets/cobi/9001/set.txt');
  expect(after).toContain('instruction: instruction-1.pdf\n');
  expect(after).not.toContain('instructions_missing');
  await expect(page.locator('.card[data-id="cobi/9001"] a.instruction')).toHaveCount(1);
  await page.goto('/set.php?id=cobi%2F9001');
  await expect(page.locator('#set-no-cobi-manuals')).toHaveCount(0);

  // a set neither the shop nor (switched off) the manuals know
  const gone = await download(page, 'cobi/9003');
  expect(gone.ok).toBe(false);
  expect(exists('sets/cobi/9003')).toBe(false);
});

test('switched on, the manuals come with the shop\'s picture', async ({ page }) => {
  writeFileSync(resolve(DATA, 'config.json'), JSON.stringify({ sources: { cobi_manuals: true } }));
  const data = await download(page, 'cobi/9001');
  expect(data.ok, JSON.stringify(data)).toBe(true);
  expect(exists('sets/cobi/9001/publication.pdf')).toBe(true);
  expect(exists('sets/cobi/9001/2-publication.pdf')).toBe(true);
  expect(exists('sets/cobi/9001/9001-box-front.png')).toBe(true);
  expect(readData('sets/cobi/9001/set.txt')).toContain('name: Sample Tank\n');
  await page.goto('/');
  const card = page.locator('.card[data-id="cobi/9001"]');
  await expect(card).toContainText('Sample Tank');
  await expect(card.locator('a.instruction')).toHaveCount(2);
  await page.goto('/set.php?id=cobi%2F9001');
  await expect(page.locator('#set-no-cobi-manuals')).toHaveCount(0);

  const gone = await download(page, 'cobi/9003');
  expect(gone.ok).toBe(false);
  expect(exists('sets/cobi/9003')).toBe(false);
});
