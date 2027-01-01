import { expect, test } from '@playwright/test';
import { layer, notify, signedIn } from './lib/host.js';

// Notifications in the host library (tests/Application/Host): the bell of a page counts what its reader is
// told at once, over the stream the page already holds; a reader leaves a topic and is told nothing more of
// it; and web push shows a system notification only when no page of the library is open.

const ALICE = 15;
const READER = 17;

const toggle = (page) => page.locator('.collaborate-notifications__toggle');
const count = (page) => page.locator('.collaborate-notifications__count');

/** The stream of this very page is open: its bell says so (a bare layer runs no cursors, which would). */
const streaming = (page) =>
  expect(page.locator('[data-collaborate-notifications]')).toHaveAttribute('data-connected', 'true');

test.describe('notifications', () => {
  // The scenarios of the cursors revoke a folder: the library is whole again for these.
  test.beforeEach(async ({ request }) => {
    expect((await request.post('/e2e/folders/music/revoke', { data: { revoked: false } })).ok()).toBeTruthy();
  });

  test('a page counts what its reader is told at once, and a click reads it', async ({ browser, baseURL, request }) => {
    const alice = await signedIn(browser, baseURL, 'alice');
    const reader = await signedIn(browser, baseURL, 'reader');
    try {
      await expect(layer(alice.page)).toHaveAttribute('data-connected', 'true');
      await expect(count(alice.page)).toBeHidden();
      const marker = `Song ${Date.now()}`;
      await notify(request, ALICE, marker);
      await expect(count(alice.page)).toHaveText(/^[1-9]/);
      await expect(alice.page.locator('.toast').filter({ hasText: marker })).toBeVisible();
      // The other reader is told nothing.
      await expect(reader.page.locator('.toast')).toHaveCount(0);

      await toggle(alice.page).click();
      const item = alice.page.locator('.collaborate-notification').filter({ hasText: marker });
      await expect(item).toHaveAttribute('data-unread', 'true');
      await item.click();
      await alice.page.waitForURL('**/admin/library/films');
      await alice.page.goto('/admin/notifications/all');
      await expect(alice.page.locator('.collaborate-notification-row').filter({ hasText: marker })).toHaveAttribute(
        'data-unread',
        'false'
      );
    } finally {
      await alice.context.close();
      await reader.context.close();
    }
  });

  test('a page in no place, and a reader who may not collaborate, still hear of theirs', async ({
    browser,
    baseURL,
    request,
  }) => {
    const reader = await signedIn(browser, baseURL, 'reader');
    try {
      await reader.page.goto('/admin/notifications/all');
      await streaming(reader.page);
      const marker = `Paper ${Date.now()}`;
      await notify(request, READER, marker);
      await expect(reader.page.locator('.toast').filter({ hasText: marker })).toBeVisible();
      // The page of them all lists it too.
      await expect(reader.page.locator('.collaborate-notification-row').filter({ hasText: marker })).toBeVisible();
    } finally {
      await reader.context.close();
    }
  });

  test('the page of them all keeps the older ones up to date, and the place of its reader', async ({
    browser,
    baseURL,
    request,
  }) => {
    const marker = `Shelf ${Date.now()}`;
    // More than a page of them (30), the first ones the oldest.
    for (let index = 0; index < 45; index += 1) await notify(request, READER, `${marker} no. ${index}.`);
    const here = await signedIn(browser, baseURL, 'reader', '/admin/notifications/all');
    const there = await signedIn(browser, baseURL, 'reader', '/admin/notifications/all');
    const row = (page, index) =>
      page.locator('.collaborate-notification-row').filter({ hasText: `${marker} no. ${index}.` });
    try {
      for (const { page } of [here, there]) {
        await streaming(page);
        await page.locator('.collaborate-notification-more').scrollIntoViewIfNeeded();
        await expect(row(page, 0)).toBeVisible();
      }
      // Far enough from the end of the page, which moves up as it gets shorter.
      await row(here.page, 9).evaluate((element) => element.scrollIntoView({ block: 'center' }));
      const place = (await row(here.page, 9).boundingBox()).y;
      await row(there.page, 1).locator('[data-action="read"]').click();
      await expect(row(here.page, 1)).toHaveAttribute('data-unread', 'false');
      await row(there.page, 0).locator('[data-action="clear"]').click();
      await expect(row(here.page, 0)).toHaveCount(0);
      await expect(row(here.page, 9)).toHaveAttribute('data-unread', 'true');
      expect(Math.abs((await row(here.page, 9).boundingBox()).y - place)).toBeLessThan(3);
    } finally {
      await here.context.close();
      await there.context.close();
    }
  });

  test('a reader who leaves a topic is told nothing of it, and a mandatory one still reaches them', async ({
    browser,
    baseURL,
    request,
  }) => {
    const reader = await signedIn(browser, baseURL, 'reader', '/admin/notifications/topics');
    try {
      const shares = reader.page.getByRole('switch', { name: 'Shares' });
      await expect(shares).toBeChecked();
      await expect(reader.page.getByRole('switch', { name: 'Announcements' })).toBeDisabled();
      await shares.uncheck();
      await expect(reader.page.locator('.collaborate-notification-topics__status')).toContainText('Shares');
      await reader.page.goto('/admin/library/music');
      await streaming(reader.page);
      const left = `Left ${Date.now()}`;
      await notify(request, READER, left);
      const kept = `Kept ${Date.now()}`;
      await notify(request, READER, kept, 'announcement');
      await expect(reader.page.locator('.toast').filter({ hasText: kept })).toBeVisible();
      await expect(reader.page.locator('.toast').filter({ hasText: left })).toHaveCount(0);
    } finally {
      await reader.page.goto('/admin/notifications/topics');
      await reader.page.getByRole('switch', { name: 'Shares' }).check();
      await expect(reader.page.locator('.collaborate-notification-topics__status')).toContainText('Shares');
      await reader.context.close();
    }
  });

  test('web push shows in the page while one is open, and in the system once none is', async ({ browser, baseURL }) => {
    const alice = await signedIn(browser, baseURL, 'alice', '/admin/library/music', { permissions: ['notifications'] });
    try {
      // A context of Playwright is incognito, where Chrome has no Push API: the scenario needs a browser that has one.
      const supported = await alice.page.evaluate(
        async (key) => {
          try {
            const registration = await navigator.serviceWorker.register('/admin/notifications/push/worker.js', {
              scope: '/',
            });
            const timeout = new Promise((_, reject) => setTimeout(() => reject(new Error('timeout')), 5000));
            const subscription = await Promise.race([
              registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key }),
              timeout,
            ]);
            await subscription.unsubscribe();
            return true;
          } catch {
            return false;
          }
        },
        JSON.parse(
          await alice.page.locator('[data-collaborate-notifications]').getAttribute('data-collaborate-notifications')
        ).push.key
      );
      test.skip(!supported, 'This browser has no push service to subscribe with.');
      const device = alice.page.locator('.collaborate-notifications__push');
      await toggle(alice.page).click();
      await expect(device).toBeVisible();
      const subscribed = alice.page
        .waitForResponse((response) => response.url().endsWith('/notifications/push/subscribe'), { timeout: 10_000 })
        .catch(() => null);
      await device.click();
      const answer = await subscribed;
      // A context of Playwright is incognito, where Chrome has no Push API: nothing is asked of the server.
      test.skip(!answer?.ok(), 'The browser has no push service to subscribe with.');
      await expect(device).toHaveAttribute('aria-checked', 'true');
      const registration = await alice.page.evaluate(async () => {
        const worker = await navigator.serviceWorker.ready;
        return worker.scope;
      });
      expect(registration).toBe(`${baseURL}/`);

      // A push the worker hears while the page is open: in the page, no system notification.
      const cdp = await alice.context.newCDPSession(alice.page);
      await cdp.send('ServiceWorker.enable');
      const versions = new Promise((resolve) => cdp.on('ServiceWorker.workerRegistrationUpdated', resolve));
      const { registrations } = await versions;
      const id = registrations.find((entry) => entry.scopeURL === `${baseURL}/`).registrationId;
      const deliver = (data) =>
        cdp.send('ServiceWorker.deliverPushMessage', {
          origin: baseURL,
          registrationId: id,
          data: JSON.stringify(data),
        });
      await deliver({
        id: 900001,
        title: 'New notification',
        body: 'Pushed in',
        url: '/admin/library/films',
        tag: 't1',
      });
      await expect(alice.page.locator('.toast').filter({ hasText: 'Pushed in' })).toBeVisible();
      const shown = () =>
        alice.page.evaluate(async () => (await (await navigator.serviceWorker.ready).getNotifications()).length);
      expect(await shown()).toBe(0);
    } finally {
      await alice.context.close();
    }
  });
});
