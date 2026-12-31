const path = require('path');
const { test, expect } = require('../utils/fixtures');
const { navigateTo, dismissUploadPanel } = require('../utils/helpers');

function row(page, id) {
  return page.locator(`.tree-container [data-dir-id="${id}"]`);
}

function image(page, name) {
  return page.locator(`.image-card img[alt="${name}"]`);
}

async function openFolder(page, id, name) {
  await row(page, id).click();
  await expect(page.locator('nav button').getByText(name, { exact: true })).toBeVisible();
}

async function copy(page, item) {
  await item.hover();
  await item.locator('.dam-ctx-trigger').click();
  await page.getByText('Copy', { exact: true }).click();
  await expect(page.getByText(/Ready to paste/)).toBeVisible();
}

async function paste(page, item, destination) {
  await copy(page, item);
  await openFolder(page, destination.id, destination.name);
  await page.keyboard.press('Control+v');
}

async function transfer(page, action, destination, beforeConfirm) {
  await page.locator('button:has-text("Select Action")').click();
  await page.locator('li:visible').filter({ hasText: action + ' to' }).click();

  const picker = page.locator('[data-folder-picker]');
  await picker.getByText(destination.name, { exact: true }).click();
  if (beforeConfirm) await beforeConfirm();
  const [response] = await Promise.all([
    page.waitForResponse(res => new URL(res.url()).pathname === '/admin/dam/explorer/mass-' + action.toLowerCase()),
    picker.getByText('Select Here', { exact: true }).click(),
  ]);
  expect(response.ok()).toBe(true);
  const payload = response.request().postDataJSON();
  expect(payload.asset_ids).toHaveLength(1);
  expect(payload.target_directory_id).toBe(destination.id);
  await expect(picker).toBeHidden();
}

test.describe('DAM Explorer transfers', () => {
  test.beforeEach(async ({ adminPage }) => {
    await adminPage.addInitScript(() => localStorage.setItem('dam_explorer_view_mode', 'grid'));
    await navigateTo(adminPage, 'dam');
    test.skip(!await adminPage.locator('#v-dam-explorer-template').count(), 'Explorer is disabled');
  });

  async function setup(page, createRootDirectory, uid) {
    const source = { name: 'Source-' + uid };
    const destination = { name: 'Destination-' + uid };
    source.id = await createRootDirectory(source.name);
    destination.id = await createRootDirectory(destination.name);

    await navigateTo(page, 'dam');
    await openFolder(page, source.id, source.name);
    await page.locator('input[id^="explorer-upload-"]').setInputFiles(path.resolve(__dirname, '../assets/dotted.png'));
    await expect(image(page, 'dotted.png')).toBeVisible({ timeout: 30000 });
    await expect(row(page, source.id).locator('[data-asset-total-count]')).toHaveText('(1)');
    await dismissUploadPanel(page);
    return { source, destination };
  }

  test('pasting an image updates the tree and preserves the original on repeated paste', async ({ adminPage: page, createRootDirectory, uid }) => {
    const { source, destination } = await setup(page, createRootDirectory, uid);
    const count = row(page, destination.id).locator('[data-asset-total-count]');
    await paste(page, page.locator('[draggable="true"]').filter({ has: image(page, 'dotted.png') }), destination);
    await expect(image(page, 'dotted.png')).toBeVisible();
    await expect(count).toHaveText('(1)');
    await page.keyboard.press('Control+v');
    await expect(image(page, 'dotted (copy).png')).toBeVisible();
    await expect(count).toHaveText('(2)');
    await openFolder(page, source.id, source.name);
    await expect(image(page, 'dotted.png')).toBeVisible();
    await expect(image(page, 'dotted (copy).png')).toHaveCount(0);
  });

  test('copying a folder refreshes the destination count and keeps its files accessible', async ({ adminPage: page, createRootDirectory, uid }) => {
    const { source, destination } = await setup(page, createRootDirectory, uid);
    await page.locator('nav button').getByText('Root', { exact: true }).click();
    await paste(page, page.locator(`[draggable="true"][data-dir-id="${source.id}"]`), destination);
    await expect(row(page, destination.id).locator('[data-asset-total-count]')).toHaveText('(1)');
    await page.locator('[draggable="true"][data-dir-id]').filter({ hasText: source.name }).click();
    await expect(image(page, 'dotted.png')).toBeVisible();
    await expect.poll(() => image(page, 'dotted.png').evaluate(img => img.naturalWidth)).toBeGreaterThan(0);
  });

  test('a delayed sidebar refresh preserves the image selected in the destination picker', async ({ adminPage: page, createRootDirectory, uid }) => {
    const { source, destination } = await setup(page, createRootDirectory, uid);
    const original = page.locator('[draggable="true"]').filter({ has: image(page, 'dotted.png') });
    await copy(page, original);

    let release;
    const delay = new Promise(resolve => { release = resolve; });
    await page.route('**/admin/dam/directory', async route => {
      const response = await route.fetch();
      await delay;
      await route.fulfill({ response });
    }, { times: 1 });

    try {
      await page.keyboard.press('Control+v');
      await expect(image(page, 'dotted (copy).png')).toBeVisible();
      await original.hover();
      await original.locator('label').click();
      await transfer(page, 'Copy', destination, async () => {
        release();
        await expect(row(page, source.id).locator('[data-asset-total-count]')).toHaveText('(2)');
        await expect(page.getByText('1 selected', { exact: true })).toBeVisible();
      });
      await expect(row(page, destination.id).locator('[data-asset-total-count]')).toHaveText('(1)');
      await openFolder(page, destination.id, destination.name);
      await expect(image(page, 'dotted.png')).toBeVisible();
      await expect(image(page, 'dotted (copy).png')).toHaveCount(0);
    } finally {
      release();
    }
  });

  test('bulk copy retains the source and bulk move clears it without overwriting the copy', async ({ adminPage: page, createRootDirectory, uid }) => {
    const { source, destination } = await setup(page, createRootDirectory, uid);
    const count = row(page, destination.id).locator('[data-asset-total-count]');
    await page.locator('[data-select-all]').click();
    await transfer(page, 'Copy', destination);
    await expect(count).toHaveText('(1)');
    await expect(image(page, 'dotted.png')).toBeVisible();

    await page.locator('[data-select-all]').click();
    await transfer(page, 'Move', destination);
    await expect(count).toHaveText('(2)');
    await expect(row(page, source.id).locator('[data-asset-total-count]')).toHaveText('(0)');
    await expect(image(page, 'dotted.png')).toHaveCount(0);

    await openFolder(page, destination.id, destination.name);
    for (const name of ['dotted.png', 'dotted (copy).png']) {
      await expect(image(page, name)).toBeVisible();
      await expect.poll(() => image(page, name).evaluate(img => img.naturalWidth)).toBeGreaterThan(0);
    }
  });
});
