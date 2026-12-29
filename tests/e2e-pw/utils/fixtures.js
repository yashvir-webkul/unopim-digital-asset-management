const base = require('@playwright/test');

exports.test = base.test.extend({

  adminPage: async ({ page }, use) => {
    await use(page);
  },

  createRootDirectory: async ({ adminPage }, use) => {
    const ids = [];
    const directoryRequest = async (method, path, data) => {
      const cookies = await adminPage.context().cookies();
      const token = cookies.find(cookie => cookie.name === 'XSRF-TOKEN');
      const response = await adminPage.request.fetch(`/admin/dam/directory/${path}`, {
        method,
        data,
        headers: { Accept: 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(token.value) },
      });
      await base.expect(response).toBeOK();
      return response.json();
    };

    await use(async name => {
      const { data } = await directoryRequest('POST', 'store', { name, parent_id: 1 });
      ids.push(data.id);
      return data.id;
    });

    for (const id of ids) {
      await directoryRequest('DELETE', `destroy/${id}`);
    }
  },

  uid: async ({}, use) => {
    const { randomBytes } = require('crypto');
    await use(Date.now().toString(36) + randomBytes(4).toString('hex'));
  },
});

exports.expect = base.expect;
