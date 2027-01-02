import { article, drush, event, expect, savedStart, test } from './lib/drupal.js';

// The Drupal module on Claro: entity forms shared as drafts, the others in Navigation's top bar, listings
// refreshed by a save elsewhere, and the bell.
test.describe('an article edited by two editors', () => {
  test('shows who else is on the page, and the field they are in', async ({ editor }) => {
    const id = article('Presence');
    const alice = await editor('alice');
    const bob = await editor('bob');
    await alice.edit(id);
    await bob.edit(id);
    await expect(alice.page.locator('[data-collaborate-presence] [data-user-id]')).toHaveAttribute('title', 'bob');
    await bob.title.click();
    // The item the field is in carries the mark, named after its peer.
    await expect(alice.form.locator('[data-peer-focus-label="bob"]')).toHaveAttribute('data-peer-focus', /.+/);
    // His caret is drawn in it: the content region's selector matches nested elements (`main` holds Claro's
    // `.layout-region--main`), and his page names the field from the root hers finds it from.
    await bob.page.keyboard.press('End');
    await expect(alice.page.locator('[data-collaborate-layer] .collaborate-caret:not([hidden])')).toHaveCount(1);
  });

  test('carries title and rich-text edits both ways', async ({ editor }) => {
    const id = article('Shared');
    const alice = await editor('alice');
    const bob = await editor('bob');
    await alice.edit(id);
    await bob.edit(id);
    await alice.title.click();
    await alice.page.keyboard.press('End');
    await alice.page.keyboard.type(' by Alice');
    await expect(bob.title).toHaveValue('Shared by Alice');
    await bob.body.click();
    await bob.page.keyboard.press('End');
    await bob.page.keyboard.type(' and Bob');
    await expect(alice.body).toContainText('Hello world and Bob');
    await expect(alice.bar).toContainText('Unsaved changes');
  });

  test('tells the other editor of a save, and refreshes the listing a third one has open', async ({ editor }) => {
    const after = `After the save ${Date.now()}`;
    const id = article('Before the save');
    const alice = await editor('alice');
    const bob = await editor('bob');
    const carol = await editor('carol');
    await alice.edit(id);
    await bob.edit(id);
    await carol.page.goto('/admin/content');
    await expect(carol.page.locator('body')).toHaveAttribute('data-collaborate-page', 'node:index');
    await carol.page.evaluate(() => {
      window.beforeTheSave = true;
    });
    await bob.title.fill(after);
    await expect(bob.bar).toContainText('Unsaved changes');
    await Promise.all([
      bob.page.waitForURL(`**/node/${id}`),
      bob.page.locator('[data-collaborate-bar] [data-collaborate-save]').click(),
    ]);
    await expect(alice.bar).toContainText('All changes saved by bob.');
    await expect(alice.title).toHaveValue(after);
    // The listing reloaded: the page's own state is gone, the new title is listed.
    await expect
      .poll(() => carol.page.evaluate(() => window.beforeTheSave ?? null).catch(() => 'reloading'))
      .toBeNull();
    await expect(carol.page.locator('body')).toContainText(after);
  });

  test('saves the page an editor still has open after the other one saved', async ({ editor }) => {
    const id = article('Opened by both');
    const alice = await editor('alice');
    const bob = await editor('bob');
    await alice.edit(id);
    await bob.edit(id);
    await bob.title.fill('Titled by Bob');
    await expect(alice.title).toHaveValue('Titled by Bob');
    await bob.save(id);
    await expect(alice.bar).toContainText('All changes saved by bob.');

    await alice.body.click();
    await alice.page.keyboard.press('End');
    await alice.page.keyboard.type(' and Alice');
    await expect(alice.bar).toContainText('Unsaved changes');
    await alice.save(id);
    await expect(alice.page.locator('body')).toContainText('Titled by Bob');
    await expect(alice.page.locator('body')).toContainText('Hello world and Alice');

    // Nothing is left to review on the page opened next.
    await bob.edit(id);
    await expect(bob.title).toHaveValue('Titled by Bob');
    await expect(bob.body).toContainText('Hello world and Alice');
  });
});

test.describe('an event edited by two editors', () => {
  test('keeps its stored date and time, and shares a change of its date', async ({ editor }) => {
    const id = event('Launch', '2027-05-14T12:30:00');
    const alice = await editor('alice');
    const bob = await editor('bob');
    const [date, time] = ['date', 'time'].map((part) => `input[name="field_starts[0][value][${part}]"]`);
    for (const person of [alice, bob]) {
      await person.edit(id);
      // The draft is joined, and has written its values into the page.
      await expect(person.page.locator(date)).toHaveValue('2027-05-14');
      await expect(person.page.locator(time)).toHaveValue(/^\d\d:30:00$|^\d\d:30$/);
    }
    await alice.title.fill('Launch party');
    await expect(bob.title).toHaveValue('Launch party');
    await bob.save(id);
    expect(savedStart(id)).toBe('2027-05-14T12:30:00');

    // Alice stays on the page she had open.
    await expect(alice.bar).toContainText('All changes saved by bob.');
    await bob.edit(id);
    await expect(bob.page.locator(date)).toHaveValue('2027-05-14');
    await bob.page.locator(date).fill('2027-06-01');
    await expect(alice.page.locator(date)).toHaveValue('2027-06-01');
    await alice.save(id);
    expect(savedStart(id)).toBe('2027-06-01T12:30:00');
  });
});

test.describe('a new article', () => {
  test('is drafted together through its invitation link, and created once', async ({ editor }) => {
    const alice = await editor('alice');
    const bob = await editor('bob');
    await alice.page.goto('/node/add/article');
    await expect(alice.form).toHaveAttribute('data-collaborate-state', 'saved');
    const invitation = JSON.parse((await alice.form.getAttribute('data-collaborate')) ?? '{}').invitation;
    expect(invitation).toMatch(/draft=[a-f0-9]{32}/);
    await bob.page.goto(invitation);
    await expect(bob.form).toHaveAttribute('data-collaborate-state', 'saved');
    const title = `Drafted together ${Date.now()}`;
    await alice.title.fill(title);
    await expect(bob.title).toHaveValue(title);
    await Promise.all([
      alice.page.waitForURL(/\/node\/\d+$/),
      alice.page.locator('[data-collaborate-bar] [data-collaborate-save]').click(),
    ]);
    await expect(bob.page.locator('[data-collaborate-bar]')).toContainText('created');
    expect(
      Number(
        drush(
          `echo count(\\Drupal::entityQuery('node')->accessCheck(FALSE)->condition('title', ${JSON.stringify(title)})->execute());`
        )
      )
    ).toBe(1);
  });

  test('is saved by the editor invited to its draft', async ({ editor }) => {
    const alice = await editor('alice');
    const bob = await editor('bob');
    // Opened from a listing, which the save goes back to.
    await alice.page.goto('/node/add/article?destination=/admin/content');
    await expect(alice.form).toHaveAttribute('data-collaborate-state', 'saved');
    await bob.page.goto(JSON.parse((await alice.form.getAttribute('data-collaborate')) ?? '{}').invitation);
    await expect(bob.form).toHaveAttribute('data-collaborate-state', 'saved');
    const title = `Saved by the invited editor ${Date.now()}`;
    await alice.title.fill(title);
    await expect(bob.title).toHaveValue(title);
    await Promise.all([
      bob.page.waitForURL('**/admin/content'),
      bob.page.locator('[data-collaborate-bar] [data-collaborate-save]').click(),
    ]);
    await expect(bob.page.locator('main')).toContainText(title);
    await expect(alice.bar).toContainText('created');
  });
});

test.describe('notifications', () => {
  test('ring the bell of their reader, and list on their page', async ({ editor }) => {
    const alice = await editor('alice');
    await alice.page.goto('/admin/content');
    const bell = alice.page.locator('.collaborate-notifications');
    await expect(bell).toBeVisible();
    const id = drush(`echo user_load_by_name('alice')->id();`);
    drush(
      `\\Drupal::service('Janalis\\Collaborate\\Notification\\Notifier')->notify(${id}, 'saved', ['%name%' => 'bob', '%title%' => 'The bell'], '/admin/content');`
    );
    execRun();
    await expect(bell).toContainText(/\d/);
    await alice.page.goto('/admin/notifications/all');
    await expect(alice.page.locator('.collaborate-notifications-page')).toContainText('bob saved The bell.');
  });
});

/** Works through the queue the module sends notifications to, as cron does. */
function execRun() {
  drush(
    `\\Drupal::service('plugin.manager.queue_worker')->createInstance('collaborate'); $queue = \\Drupal::queue('collaborate'); $worker = \\Drupal::service('plugin.manager.queue_worker')->createInstance('collaborate'); while ($item = $queue->claimItem()) { $worker->processItem($item->data); $queue->deleteItem($item); }`
  );
}
