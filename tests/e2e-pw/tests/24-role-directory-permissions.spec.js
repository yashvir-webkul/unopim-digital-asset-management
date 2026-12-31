

const { test, expect } = require('../utils/fixtures');

const CUSTOM_ROLE_NAME = 'DAM E2E Custom Role';

async function resolveCustomRoleId(page) {
  const resp = await page.request.get('/admin/settings/roles', {
    headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
  });
  if (!resp.ok()) {
    throw new Error(`roles datagrid endpoint returned ${resp.status()}`);
  }
  const json = await resp.json();
  const records = (json && json.records) || json.data || [];
  const match = records.find((r) => r.name === CUSTOM_ROLE_NAME);
  if (!match || !match.id) {
    throw new Error(`Could not locate "${CUSTOM_ROLE_NAME}" in roles datagrid response`);
  }
  return match.id;
}

async function gotoRoleEdit(page, roleId) {
  await page.goto(`/admin/settings/roles/edit/${roleId}`, {
    waitUntil: 'domcontentloaded',
    timeout: 30000,
  });
  await page.waitForURL(/\/admin\/settings\/roles\/edit\/\d+/, { timeout: 15000 });
}

async function gotoCustomRoleEdit(page) {
  const id = await resolveCustomRoleId(page);
  await gotoRoleEdit(page, id);
  return id;
}

async function toggleDirectory(page, label) {
  const id = await label.locator('input.dam-perm-cb').getAttribute('data-id');
  const hasChildren = await page.locator(`[data-dam-chevron="${id}"]`).isVisible();

  // A leaf updates synchronously and never requests a subtree.
  if (!hasChildren) {
    await label.dispatchEvent('click');
    return;
  }

  const [response] = await Promise.all([
    page.waitForResponse(res => new URL(res.url()).pathname === `/admin/dam/directory/${id}/descendants`),
    label.dispatchEvent('click'),
  ]);
  expect(response.ok()).toBe(true);
}

async function saveAndCapturePayload(page, roleId) {
  const save = page.getByRole('button', { name: /save/i }).first();
  await expect(save).toBeVisible();

  const submission = page.waitForRequest(
    (request) => request.url().includes(`/admin/settings/roles/edit/${roleId}`)
      && request.method() === 'POST',
    { timeout: 20000 }
  );

  await save.click();

  const request = await submission;
  await request.response();
  await page.waitForLoadState('domcontentloaded').catch(() => {});

  return request.postData() || '';
}

function submittedDirectoryIds(payload) {
  const multipart = [...payload.matchAll(/name="directories\[\]"\r?\n\r?\n([^\r\n]+)/g)]
    .map((match) => match[1].trim());

  if (multipart.length) {
    return multipart;
  }

  return [...payload.matchAll(/(?:^|&)directories(?:\[\]|%5B%5D)=([^&]+)/g)]
    .map((match) => decodeURIComponent(match[1]));
}

async function waitForTreeReady(page) {
  const tab = page.locator('#dam-directory-permissions-tab');
  await tab.waitFor({ state: 'visible', timeout: 10000 });

  await page.waitForFunction(
    () => {
      const root = document.querySelector('#dam-perm-tree-root');
      if (!root) return false;
      const text = root.textContent || '';

      return (
        root.querySelector('.dam-perm-tree') !== null ||
        (root.querySelector('p') !== null && !text.includes('Loading'))
      );
    },
    { timeout: 20000 }
  );
}

async function grantDirectoryToRole(page, roleId, directoryId) {

  const html = await page.request.get(`/admin/settings/roles/edit/${roleId}`).then((r) => r.text());
  const match = html.match(/name="_token"\s+value="([^"]+)"/);
  if (!match) throw new Error('Could not find _token on role edit page');

  await page.request.post(`/admin/settings/roles/edit/${roleId}`, {
    form: {
      _token:                   match[1],
      _method:                  'PUT',
      name:                     CUSTOM_ROLE_NAME,
      description:              'Seeded by Playwright',
      permission_type:          'custom',
      dam_directory_grants_managed: '1',
      'directories[]':          String(directoryId),
    },
  });
}

async function resolveRootDirectoryId(page) {
  const resp = await page.request.get('/admin/dam/directory', {
    headers: { Accept: 'application/json' },
  });
  if (!resp.ok()) throw new Error(`directory index returned ${resp.status()}`);
  const json = await resp.json();
  const dirs = (json && json.data) || [];

  const root = dirs.find((d) => d.parent_id === null || d.parent_id === undefined) || dirs[0];
  if (!root) throw new Error('Could not resolve root directory');
  return root.id;
}

test.describe('Role Edit — Lazy-loading Directory Permission Tree', () => {

  test('checked directory is pre-selected on page load', async ({ adminPage }) => {
    const roleId = await resolveCustomRoleId(adminPage);
    const rootId = await resolveRootDirectoryId(adminPage);

    await grantDirectoryToRole(adminPage, roleId, rootId);

    await gotoCustomRoleEdit(adminPage);
    await waitForTreeReady(adminPage);

    const rootCheckbox = adminPage.locator(`input.dam-perm-cb[data-id="${rootId}"]`);
    await rootCheckbox.waitFor({ state: 'attached', timeout: 10000 });
    await expect(rootCheckbox).toBeChecked();
  });

  test('granted directory node is visible in the tree after load', async ({ adminPage }) => {
    const roleId = await resolveCustomRoleId(adminPage);
    const rootId = await resolveRootDirectoryId(adminPage);

    await grantDirectoryToRole(adminPage, roleId, rootId);
    await gotoCustomRoleEdit(adminPage);
    await waitForTreeReady(adminPage);

    const rootItem = adminPage.locator(`.v-tree-item[data-id="${rootId}"]`);
    await rootItem.waitFor({ state: 'attached', timeout: 10000 });
    await expect(rootItem).toBeVisible();
  });

  test('clicking a chevron expands the node and reveals children', async ({ adminPage }) => {
    const rootId = await resolveRootDirectoryId(adminPage);
    await gotoCustomRoleEdit(adminPage);
    await waitForTreeReady(adminPage);

    const rootItem = adminPage.locator(`.v-tree-item[data-id="${rootId}"]`);
    await rootItem.waitFor({ state: 'attached', timeout: 10000 });

    const chevron = adminPage.locator(`[data-dam-chevron="${rootId}"]`);
    test.skip(!await chevron.isVisible(), 'Root has no child directories.');

    // Children may already be present in the initial directory response.
    await chevron.click();

    const parentItem = adminPage.locator(`.v-tree-item[data-id="${rootId}"]`);
    await expect(parentItem).toHaveClass(/active/, { timeout: 10000 });

    await expect(
      parentItem.locator(':scope > .v-tree-item').first()
    ).toBeAttached({ timeout: 10000 });
  });

  test('checking and unchecking a directory checkbox toggles its checked state', async ({ adminPage }) => {
    const rootId = await resolveRootDirectoryId(adminPage);
    await gotoCustomRoleEdit(adminPage);
    await waitForTreeReady(adminPage);

    const checkbox = adminPage.locator(`input.dam-perm-cb[data-id="${rootId}"]`);
    await checkbox.waitFor({ state: 'attached', timeout: 10000 });

    const toggleCheckbox = (el, checked) => {
      el.checked = checked;
      el.dispatchEvent(new Event('change', { bubbles: true }));
    };

    const wasChecked = await checkbox.isChecked();
    if (wasChecked) {
      await checkbox.evaluate(toggleCheckbox, false);
      await expect(checkbox).not.toBeChecked();
    }

    await checkbox.evaluate(toggleCheckbox, true);
    await expect(checkbox).toBeChecked();

    await checkbox.evaluate(toggleCheckbox, false);
    await expect(checkbox).not.toBeChecked();
  });

  test('retrying a failed grant lookup keeps changes made before the retry', async ({ adminPage }) => {
    const roleId = await resolveCustomRoleId(adminPage);
    const rootId = await resolveRootDirectoryId(adminPage);
    await grantDirectoryToRole(adminPage, roleId, rootId);

    await adminPage.route('**/admin/dam/directory/paths', route => route.fulfill({ status: 503 }), { times: 1 });
    await gotoRoleEdit(adminPage, roleId);
    const retry = adminPage.locator('.dam-perm-retry-grants');
    await expect(retry).toBeVisible();
    const root = adminPage.locator(`input.dam-perm-cb[data-id="${rootId}"]`);
    await expect(root).toBeChecked();
    await toggleDirectory(adminPage, root.locator('..'));
    await expect(root).not.toBeChecked();

    const [response] = await Promise.all([
      adminPage.waitForResponse(res => new URL(res.url()).pathname === '/admin/dam/directory/paths'),
      retry.click(),
    ]);
    expect(response.ok()).toBe(true);
    const payload = await saveAndCapturePayload(adminPage, roleId);
    expect(submittedDirectoryIds(payload)).not.toContain(String(rootId));
  });

  test('blocks role submission until failed subtree loading succeeds on retry', async ({ adminPage }) => {
    const roleId = await resolveCustomRoleId(adminPage);
    const rootId = await resolveRootDirectoryId(adminPage);
    await grantDirectoryToRole(adminPage, roleId, rootId);

    await adminPage.route(/\/admin\/dam\/directory(\?.*)?$/, route => route.fulfill({
      json: { data: [{ id: rootId, name: 'Root', parent_id: null, has_children: true }] },
    }));

    let release;
    const delay = new Promise(resolve => { release = resolve; });
    let first = true;
    await adminPage.route('**/directory/*/descendants?tree=1', async route => {
      if (first) {
        first = false;
        await delay;
        return route.fulfill({ status: 503 });
      }

      return route.fulfill({ json: { data: [] } });
    });

    await gotoRoleEdit(adminPage, roleId);
    await waitForTreeReady(adminPage);
    const root = adminPage.locator('input.dam-perm-cb[data-id="' + rootId + '"]');
    await expect(root).toBeChecked();
    await root.locator('..').dispatchEvent('click');

    const progress = adminPage.locator('#dam-perm-progress');
    const submitBlocked = () => root.evaluate(input => {
      const event = new Event('submit', { bubbles: true, cancelable: true });
      let reachedForm = false;
      const listener = e => {
        reachedForm = true;
        e.preventDefault();
        e.stopImmediatePropagation();
      };
      input.form.addEventListener('submit', listener, true);
      input.form.dispatchEvent(event);
      input.form.removeEventListener('submit', listener, true);
      return event.defaultPrevented && !reachedForm;
    });

    await expect(progress).toBeVisible();
    expect(await submitBlocked()).toBe(true);
    release();
    const retry = adminPage.locator('.dam-perm-retry-grants');
    await expect(retry).toBeVisible();
    expect(await submitBlocked()).toBe(true);
    await retry.click();
    await expect(progress).toBeHidden();
    await expect(retry).toHaveCount(0);
    const payload = await saveAndCapturePayload(adminPage, roleId);
    expect(submittedDirectoryIds(payload)).not.toContain(String(rootId));
  });

  test('checked directory remains checked after saving the role', async ({ adminPage }) => {
    const roleId = await resolveCustomRoleId(adminPage);
    const rootId = await resolveRootDirectoryId(adminPage);

    await grantDirectoryToRole(adminPage, roleId, rootId);

    await gotoRoleEdit(adminPage, roleId);
    await waitForTreeReady(adminPage);

    const rootCb = () => adminPage.locator(`input.dam-perm-cb[data-id="${rootId}"]`);
    const rootLabel = () => adminPage.locator(`label:has(input.dam-perm-cb[data-id="${rootId}"])`);

    await rootCb().waitFor({ state: 'attached', timeout: 10000 });
    await expect(rootCb()).toBeChecked();

    await toggleDirectory(adminPage, rootLabel());
    await expect(rootCb()).not.toBeChecked();

    await toggleDirectory(adminPage, rootLabel());
    await expect(rootCb()).toBeChecked();

    // Rechecking a leaf restores its original value, so make a real edit before saving.
    await adminPage.locator('#description').fill('Updated by the directory permission test');

    const payload = await saveAndCapturePayload(adminPage, roleId);

    expect(payload).toContain('dam_directory_grants_managed');
    expect(submittedDirectoryIds(payload)).toContain(String(rootId));

    await gotoRoleEdit(adminPage, roleId);
    await waitForTreeReady(adminPage);
    await rootCb().waitFor({ state: 'attached', timeout: 10000 });
    await expect(rootCb()).toBeChecked();
  });

  test('clearing every directory falls back to the root grant', async ({ adminPage }) => {
    const roleId = await resolveCustomRoleId(adminPage);
    const rootId = await resolveRootDirectoryId(adminPage);

    await grantDirectoryToRole(adminPage, roleId, rootId);

    await gotoRoleEdit(adminPage, roleId);
    await waitForTreeReady(adminPage);

    const rootCb = () => adminPage.locator(`input.dam-perm-cb[data-id="${rootId}"]`);
    const rootLabel = () => adminPage.locator(`label:has(input.dam-perm-cb[data-id="${rootId}"])`);

    await rootCb().waitFor({ state: 'attached', timeout: 10000 });
    await expect(rootCb()).toBeChecked();

    await toggleDirectory(adminPage, rootLabel());
    await expect(rootCb()).not.toBeChecked();
    await expect(adminPage.locator('#dam-directory-selection')).toHaveValue('');

    const payload = await saveAndCapturePayload(adminPage, roleId);

    expect(submittedDirectoryIds(payload)).toHaveLength(0);

    await gotoRoleEdit(adminPage, roleId);
    await waitForTreeReady(adminPage);
    await rootCb().waitFor({ state: 'attached', timeout: 10000 });
    await expect(rootCb()).toBeChecked();
  });

});

for (const [form, url] of [
  ['Create Role', '/admin/settings/roles/create'],
  ['New Integration', '/admin/configuration/integrations/create'],
]) {
  test(`${form} expands selected directories and keeps manual grants when inheritance is disabled`, async ({ adminPage }) => {
    const respond = data => route => route.fulfill({ json: { data } });
    await adminPage.route('**/admin/dam/directory', respond([
      { id: 11, name: 'Audio', has_children: true },
      { id: 21, name: 'Documents', has_children: true },
    ]));
    await adminPage.route('**/admin/dam/directory/11/descendants?tree=1', respond([
      { id: 12, parent_id: 11, name: 'Podcasts' },
      { id: 13, parent_id: 11, name: 'Sound Logos' },
      { id: 14, parent_id: 12, name: 'New Podcasts' },
      { id: 15, parent_id: 14, name: 'Episodes' },
    ]));
    await adminPage.route('**/admin/dam/directory/children-directory/21', respond([
      { id: 22, parent_id: 21, name: 'Contracts' },
    ]));
    await adminPage.route('**/admin/dam/directory/12/descendants?tree=1', respond([
      { id: 14, parent_id: 12, name: 'New Podcasts' },
      { id: 15, parent_id: 14, name: 'Episodes' },
    ]));

    await adminPage.goto(url);
    const all = adminPage.locator('#dam-all-directories-toggle');
    if (await all.isChecked()) await all.locator('..').click();

    const tree = adminPage.locator('#dam-perm-tree-root');
    await tree.getByText('Audio', { exact: true }).click();
    await expect(tree.getByText('Episodes')).toBeVisible();
    for (const id of [12, 13, 14, 15]) {
      await expect(tree.locator(`input[data-id="${id}"]`)).toBeChecked();
    }

    const inherit = adminPage.locator('#dam-inherit-children-label');
    await inherit.click();
    await tree.getByText('Podcasts', { exact: true }).click();
    for (const id of [12, 14, 15]) {
      await expect(tree.locator(`input[data-id="${id}"]`)).not.toBeChecked();
    }
    await expect(tree.locator('input[data-id="13"]')).toBeChecked();
    const excluded = await tree.evaluate(el => {
      const form = el.closest('form');
      form.addEventListener('submit', e => { e.preventDefault(); e.stopImmediatePropagation(); }, { capture: true, once: true });
      form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
      return new FormData(form).getAll('excluded_directories[]');
    });
    expect(excluded).toEqual(['12']);
    await expect(adminPage.locator('#dam-directory-selection')).toHaveValue('11,13,!12');
    await expect(tree.locator('input[data-id="15"]')).toBeDisabled();

    await tree.locator('[data-dam-chevron="21"]').click();
    await tree.getByText('Contracts', { exact: true }).click();
    await inherit.click();

    await expect(tree.locator('input[data-id="21"]')).not.toBeChecked();
    await expect(tree.locator('input[data-id="22"]')).toBeChecked();
    await expect(adminPage.locator('#dam-directory-selection')).toHaveValue('11,13,22');
  });
}
