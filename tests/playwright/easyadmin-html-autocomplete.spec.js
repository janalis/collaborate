// An autocomplete that renders its items as HTML (`autocomplete(renderAsHtml: true)`): EasyAdmin's template inserts
// an option's label as it is, and a peer's option comes with the label their browser sent.
import { expect, test } from './lib/app.js';

test('a choice a peer picked shows as text, whatever markup their browser sent as its label', async ({
  article,
  editor,
}) => {
  const id = await article();
  const alice = await editor('alice');
  const bob = await editor('bob');
  await alice.open(`${alice.routes.edit(id)}?html=1`);
  await bob.open(`${bob.routes.edit(id)}?html=1`);
  await expect(alice.category).toHaveAttribute('data-ea-autocomplete-render-items-as-html', 'true');

  let sent = 0;
  await bob.page.route('**/append', async (route) => {
    const body = route.request().postDataJSON();
    if (!body.labels) return route.continue();
    for (const key of Object.keys(body.labels))
      body.labels[key] = `<img src="/missing" onerror="window.ran = true"><b>${body.labels[key]}</b>`;
    sent++;
    await route.continue({ postData: JSON.stringify(body) });
  });
  await bob.pickCategory('History');

  const item = alice.form.locator(`[name="${alice.name('category', 'autocomplete')}"] ~ .ts-wrapper .item`);
  await expect(item).toContainText('History');
  expect(sent).toBeGreaterThan(0);
  await expect(item.locator('img, b')).toHaveCount(0);
  expect(await alice.page.evaluate(() => window.ran)).toBeUndefined();
});
