// The pictures of a set (#217): adding pictures by choosing, dropping and pasting them, making one
// the main picture by hand, the LEGO shop page link and its address; simple mode shows but changes nothing.
import { test, expect, readData, axe, reloadedBy } from './fixtures.js';

const PNG_B64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
const PNG = Buffer.from(PNG_B64, 'base64');
const SET = '/set.php?id=lego%2F30699';

/** A drag-and-drop or paste of files, as the browser fires it (files built inside the page). */
function fire(page, kind, files) {
  return page.evaluate(([what, list]) => {
    const transfer = new DataTransfer();
    for (const [name, type, b64] of list) {
      transfer.items.add(new File([Uint8Array.from(atob(b64), (c) => c.charCodeAt(0))], name, { type }));
    }
    if (what === 'paste') {
      document.body.dispatchEvent(new ClipboardEvent('paste', { clipboardData: transfer, bubbles: true, cancelable: true }));
      return;
    }
    const drop = document.getElementById('picture-drop');
    drop.dispatchEvent(new DragEvent('dragover', { dataTransfer: transfer, bubbles: true, cancelable: true }));
    drop.dispatchEvent(new DragEvent(what, { dataTransfer: transfer, bubbles: true, cancelable: true }));
  }, [kind, files]);
}

test('pictures are added by choosing, dropping and pasting, and one becomes the main picture', async ({ page }) => {
  await page.goto(SET);
  await expect(page.locator('#set-shop')).toHaveAttribute('href', 'https://www.lego.com/de-de/product/30699');
  await expect(page.locator('#set-shop')).toHaveAttribute('target', '_blank');
  await expect(page.locator('.picture-item')).toHaveCount(1);
  await expect(page.locator('.picture-main-label')).toHaveText('Main picture');
  await axe(page, 'the pictures of a set');

  // not a picture: said at once, nothing sent
  await page.locator('#picture-files').setInputFiles({ name: 'notes.txt', mimeType: 'text/plain', buffer: Buffer.from('x') });
  await expect(page.locator('#picture-status')).toHaveText('Only JPEG and PNG pictures can be added.');

  await reloadedBy(page, () => page.locator('#picture-files').setInputFiles({ name: 'front.png', mimeType: 'image/png', buffer: PNG }));
  await expect(page.locator('.picture-item')).toHaveCount(2);
  await reloadedBy(page, () => fire(page, 'drop', [['dropped.png', 'image/png', PNG_B64]]));
  await expect(page.locator('.picture-item')).toHaveCount(3);
  // a picture copied from the LEGO shop page and pasted anywhere on the page
  await reloadedBy(page, () => fire(page, 'paste', [['image.png', 'image/png', PNG_B64]]));
  await expect(page.locator('.picture-item')).toHaveCount(4);
  await expect(page.locator('.picture-note')).toHaveText(['Added by hand', 'Added by hand', 'Added by hand']);
  expect(readData('sets/lego/30699/set.txt').match(/^added_picture: added-\d{8}-\d{6}-\d+\.png$/gm)).toHaveLength(3);

  // the choice by hand: the main picture moves and set.txt remembers it
  const file = await page.locator('.picture-use').first().getAttribute('data-file');
  await reloadedBy(page, () => page.locator('.picture-use').first().click());
  await expect(page.locator('.picture-item--main .picture-use')).toHaveCount(0);
  expect(readData('sets/lego/30699/set.txt')).toContain(`image: ${file}\n`);
  expect(readData('sets/lego/30699/set.txt')).toMatch(/^image_chosen: \d{4}-\d{2}-\d{2}$/m);
  await expect(page.locator('.set-picture')).toHaveAttribute('src', new RegExp(`${file}$`));
});

test('adding pictures and choosing the main picture say why they failed', async ({ page }) => {
  await page.goto(SET);
  // the server refuses what only looks like a picture
  await page.locator('#picture-files').setInputFiles({ name: 'fake.png', mimeType: 'image/png', buffer: Buffer.from('not a picture') });
  await expect(page.locator('#picture-status')).toHaveText('Could not add the pictures: fake.png is not a JPEG or PNG picture');
  await expect(page.locator('#picture-status')).toHaveClass(/err/);
  // a drag that leaves again changes nothing
  await page.evaluate(() => {
    const drop = document.getElementById('picture-drop');
    drop.dispatchEvent(new DragEvent('dragover', { bubbles: true, cancelable: true }));
    drop.dispatchEvent(new DragEvent('dragleave', { bubbles: true }));
  });
  await expect(page.locator('#picture-drop')).not.toHaveClass(/picture-drop--over/);
  // pasting text, or into a field, is no picture
  await page.evaluate(() => {
    const transfer = new DataTransfer();
    transfer.setData('text/plain', 'hello');
    document.body.dispatchEvent(new ClipboardEvent('paste', { clipboardData: transfer, bubbles: true }));
    document.getElementById('shop-url').dispatchEvent(new ClipboardEvent('paste', { clipboardData: transfer, bubbles: true }));
  });
  await expect(page.locator('#picture-status')).toHaveText('Could not add the pictures: fake.png is not a JPEG or PNG picture');
  // the network fails
  await page.route(/action=add_pictures/, (route) => route.abort());
  await fire(page, 'drop', [['a.png', 'image/png', PNG_B64]]);
  await expect(page.locator('#picture-status')).toContainText('Network error');
  await page.unroute(/action=add_pictures/);

  // the main picture: a gallery needs two pictures
  await reloadedBy(page, () => page.locator('#picture-files').setInputFiles({ name: 'front.png', mimeType: 'image/png', buffer: PNG }));
  await page.route(/action=main_picture/, (route) => route.fulfill({ json: { ok: false, error: 'Not a picture of this set' } }));
  await page.locator('.picture-use').first().click();
  await expect(page.locator('#picture-status')).toHaveText('Could not change the main picture: Not a picture of this set');
});

test('the address of the LEGO shop page can be replaced', async ({ page }) => {
  await page.goto(SET);
  const full = 'https://www.lego.com/de-de/product/hedgehog-habitat-30699';
  await page.locator('#shop-url').fill(full);
  await page.locator('#shop-form button[type="submit"]').click();
  await expect(page.locator('#shop-status')).toHaveText('Saved.');
  await expect(page.locator('#set-shop')).toHaveAttribute('href', full);
  expect(readData('sets/lego/30699/set.txt')).toContain(`shop_url: ${full}\n`);

  await page.locator('#shop-url').fill('https://evil.example/');
  await page.locator('#shop-form button[type="submit"]').click();
  await expect(page.locator('#shop-status')).toHaveText('Could not save: The address must be a page on lego.com');
  await expect(page.locator('#set-shop')).toHaveAttribute('href', full);

  // empty: the usual address again
  await page.locator('#shop-url').fill('');
  await page.locator('#shop-form button[type="submit"]').click();
  await expect(page.locator('#shop-url')).toHaveValue('https://www.lego.com/de-de/product/30699');
});

test.describe('simple mode', () => {
  test.use({ mode: 'simple' });

  test('shows the shop link and the pictures but nothing that changes them', async ({ page }) => {
    await page.goto(SET);
    await expect(page.locator('#set-shop')).toBeVisible();
    await expect(page.locator('#set-gallery')).toHaveCount(0);
    await expect(page.locator('#picture-files')).toHaveCount(0);
    await expect(page.locator('#shop-form')).toHaveCount(0);
    const refused = await page.request.post('/api.php?action=main_picture', { headers: { 'X-Studstash': '1' }, form: { set_id: 'lego/30699', file: '30699_Prod.png' } });
    expect(refused.status()).toBe(403);
  });
});
