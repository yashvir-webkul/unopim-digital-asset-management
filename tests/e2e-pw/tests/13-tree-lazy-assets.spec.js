const { test, expect } = require('../utils/fixtures');
const { navigateTo } = require('../utils/helpers');
const path = require('path');

const SHOW_ASSETS_ON = ['1', 'true', 'yes', 'on']
  .includes(String(process.env.DAM_TREE_SHOW_ASSETS ?? '').toLowerCase());
const REQUIRES_SHOW_ASSETS_ON = 'requires DAM_TREE_SHOW_ASSETS=true';

function directoryRow(page, name) {
  return page.locator('.tree-container-details > [data-dir-id]').filter({ hasText: name });
}

async function clickAndWaitForGet(page, row, pathname) {
  const [response] = await Promise.all([
    page.waitForResponse(res => new URL(res.url()).pathname === pathname && res.request().method() === 'GET'),
    row.click(),
  ]);
  expect(response.ok()).toBe(true);
}

async function uploadAndReturnToRoot(page, name) {
  await clickAndWaitForGet(page, directoryRow(page, name), '/admin/dam/assets');
  await uploadIntoSelectedDirectory(page, path.resolve(__dirname, '../assets/floral.jpg'));
  await clickAndWaitForGet(page, page.locator('.tree-container > [data-dir-id]'), '/admin/dam/assets');
  await navigateTo(page, 'dam');
}

async function uploadIntoSelectedDirectory(page, filePath) {
  const fileInput = page.locator('input[type="file"][name="files[]"]');
  await fileInput.waitFor({ state: 'attached', timeout: 15000 });
  const [response] = await Promise.all([
    page.waitForResponse(res => new URL(res.url()).pathname === '/admin/dam/assets/upload' && res.request().method() === 'POST'),
    fileInput.setInputFiles(filePath),
  ]);
  expect(response.ok()).toBe(true);
  expect((await response.json()).success).not.toBe(false);
  await expect(page.locator('.image-card').first()).toBeVisible();
}

test.describe('DAM Tree — Lazy Asset Load', () => {

  test('initial tree render does NOT include nested-directory asset nodes', async ({ adminPage }) => {
    await navigateTo(adminPage, 'dam');
    await adminPage.waitForTimeout(1500);

    const nestedAssetRows = adminPage.locator(
      '.tree-container-details .tree-container-assets-details'
    );
    expect(await nestedAssetRows.count()).toBe(0);

    await expect(adminPage.locator('#app').getByText('Root').first()).toBeVisible();
  });

  test('expanding a child directory fires a GET to directory-assets endpoint', async ({ adminPage, createRootDirectory, uid }) => {
    test.skip(! SHOW_ASSETS_ON, REQUIRES_SHOW_ASSETS_ON);
    test.setTimeout(60000);
    const dirName = `lazy_fire_${uid}`;

    await createRootDirectory(dirName);
    await navigateTo(adminPage, 'dam');

    await uploadAndReturnToRoot(adminPage, dirName);

    const row = directoryRow(adminPage, dirName);
    await expect(row).toBeVisible();
    const id = await row.getAttribute('data-dir-id');
    await clickAndWaitForGet(adminPage, row, `/admin/dam/directory/directory-assets/${id}`);
  });

  test('expanded directory renders asset rows', async ({ adminPage, createRootDirectory, uid }) => {
    test.skip(! SHOW_ASSETS_ON, REQUIRES_SHOW_ASSETS_ON);
    test.setTimeout(60000);
    const dirName = `lazy_${uid}`;

    await createRootDirectory(dirName);
    await navigateTo(adminPage, 'dam');

    await uploadAndReturnToRoot(adminPage, dirName);
    await directoryRow(adminPage, dirName).click();

    const assetRows = adminPage.locator('.tree-container-details')
      .filter({ hasText: dirName }).first()
      .locator('.tree-container-assets-details');
    await expect(assetRows.first()).toBeVisible({ timeout: 10000 });
  });

  test('collapse then re-expand does not refetch (cache hit)', async ({ adminPage, createRootDirectory, uid }) => {
    test.skip(!SHOW_ASSETS_ON, REQUIRES_SHOW_ASSETS_ON);
    const name = `cache_${uid}`;
    const id = await createRootDirectory(name);
    await navigateTo(adminPage, 'dam');
    await uploadAndReturnToRoot(adminPage, name);

    const row = directoryRow(adminPage, name);
    const asset = row.locator('..').locator('.tree-container-assets-details').first();
    const endpoint = `/admin/dam/directory/directory-assets/${id}`;
    const calls = [];
    adminPage.on('request', request => {
      if (new URL(request.url()).pathname === endpoint) calls.push(request.url());
    });

    await clickAndWaitForGet(adminPage, row, endpoint);
    await expect(asset).toBeVisible();
    await row.click();
    await expect(asset).toBeHidden();
    await row.click();
    await expect(asset).toBeVisible();
    expect(calls).toHaveLength(1);
  });

  test('asset upload into open directory invalidates cache and shows asset', async ({ adminPage, createRootDirectory, uid }) => {
    test.skip(! SHOW_ASSETS_ON, REQUIRES_SHOW_ASSETS_ON);
    test.setTimeout(60000);
    const dirName = `upload_cache_${uid}`;

    await createRootDirectory(dirName);
    await navigateTo(adminPage, 'dam');

    const dirRow = directoryRow(adminPage, dirName);
    await dirRow.click({ force: true });
    await adminPage.waitForTimeout(500);

    await dirRow.click({ force: true });
    await adminPage.waitForTimeout(800);
    await dirRow.click({ force: true });

    await uploadIntoSelectedDirectory(adminPage, path.resolve(__dirname, '../assets/floral.jpg'));

    const assetRows = adminPage.locator('.tree-container-details')
      .filter({ hasText: dirName }).first()
      .locator('.tree-container-assets-details');
    await expect(assetRows.first()).toBeVisible({ timeout: 15000 });
  });

  test('drop zones mount on both source and target after expand', async ({ adminPage, createRootDirectory, uid }) => {
    test.skip(! SHOW_ASSETS_ON, REQUIRES_SHOW_ASSETS_ON);
    test.setTimeout(90000);
    const srcName = `dz_src_${uid}`;
    const dstName = `dz_dst_${uid}`;

    await createRootDirectory(srcName);
    await createRootDirectory(dstName);
    await navigateTo(adminPage, 'dam');

    await uploadAndReturnToRoot(adminPage, srcName);
    await directoryRow(adminPage, srcName).click();
    await directoryRow(adminPage, dstName).click();

    const srcAssets = adminPage.locator('.tree-container-details').filter({ hasText: srcName }).first()
      .locator('.tree-container-assets-details');
    await expect(srcAssets.first()).toBeVisible({ timeout: 10000 });

    const dstWrapper = adminPage.locator('.tree-container-details').filter({ hasText: dstName }).first();
    const dstDropZone = dstWrapper.locator('#assets-items');
    await expect(dstDropZone).toBeAttached();
  });
});
