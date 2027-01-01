// @ts-check

// The service worker of web push: a classic script, which PushController serves at `push.worker` after a line
// setting `self.collaborateNotifications = {read, title, body, icon}` (the url that reads a notification, and
// what a push without a payload says).
//
// A push said while a page of the origin has the focus is shown in that page: it is posted it, and its bell
// answers and tells the host (bell.js), which shows a toast. Otherwise -- every page closed, hidden, or behind
// another window, or the one that has the focus without a bell to answer -- the system shows it. Every other open page is told to ask for its list again, without a toast: its
// bell counts the notification at once, whatever the hub told it. A notification is never shown twice: in the
// page while its reader looks at it, else by the system.
//
// It imports nothing and exports nothing, so that it also loads as a module (its tests import it, with a
// stubbed `self`): what a worker scope has it reads through `self`, the standard constructors (URL) aside.

/** @type {CollaborateWorkerScope} */
const worker = /** @type {any} */ (self);

const settings = () => worker.collaborateNotifications || {};

/**
 * What the server pushes, or what a click hands back of it (`data`, the id and the url).
 *
 * @typedef {{ id?: string | number | null, title?: string, body?: string, url?: string | null, icon?: string, tag?: string }} PushPayload
 */

/** @param {CollaborateWindowClient} client */
const sameOrigin = (client) => {
  try {
    return new URL(client.url).origin === worker.location.origin;
  } catch {
    return false;
  }
};

/** The pages of the origin, whether this worker controls them yet or not. */
const windows = async () =>
  (await worker.clients.matchAll({ type: 'window', includeUncontrolled: true })).filter(sameOrigin);

/**
 * What a push says: its payload, or what the server says of a push without one.
 *
 * @param {CollaboratePushEvent} event
 */
function payloadOf(event) {
  const { title, body, icon } = settings();
  /** @type {PushPayload | null} */
  let data = null;
  try {
    data = event.data ? /** @type {PushPayload | null} */ (event.data.json()) : null;
  } catch {
    data = null;
  }
  const given = data && typeof data === 'object' ? data : {};
  return {
    id: given.id ?? null,
    title: given.title || title || '',
    body: given.body || body || '',
    url: given.url ?? null,
    icon: given.icon || icon || undefined,
    tag: given.tag || undefined,
  };
}

// How long the bell of the page that has the focus has to answer, before the system shows the notification.
const ANSWER_TIMEOUT = 1000;

/**
 * Posts a message to pages, and answers whether the bell of one of them has it: a page without a bell (a sign-in
 * page, one of another application of the origin) hears nothing.
 *
 * @param {CollaborateWindowClient[]} clients
 * @param {object} message
 * @returns {Promise<boolean>}
 */
function heardBy(clients, message) {
  return new Promise((resolve) => {
    /** @type {MessagePort[]} */
    const ports = [];
    /** @param {boolean} heard */
    const settle = (heard) => {
      clearTimeout(timer);
      for (const port of ports) port.close();
      resolve(heard);
    };
    const timer = setTimeout(() => settle(false), ANSWER_TIMEOUT);
    for (const client of clients) {
      const { port1, port2 } = new MessageChannel();
      ports.push(port1);
      port1.onmessage = () => settle(true);
      client.postMessage(message, [port2]);
    }
  });
}

/** @param {CollaboratePushEvent} event */
async function received(event) {
  const notification = payloadOf(event);
  const open = await windows();
  const focused = open.filter((client) => client.focused);
  for (const client of open) if (!client.focused) client.postMessage({ type: 'collaborate:notifications-changed' });
  const { id, body, url } = notification;
  if (focused.length > 0 && (await heardBy(focused, { type: 'collaborate:notification', id, body, url }))) return;
  await worker.registration.showNotification(notification.title, {
    body: notification.body,
    icon: notification.icon,
    tag: notification.tag,
    data: { id: notification.id, url: notification.url },
  });
}

/**
 * The page a notification leads to, the home page for one that leads to none (or to what is no page: a script).
 *
 * @param {string | null | undefined} url
 */
function targetOf(url) {
  const { origin } = worker.location;
  try {
    const target = new URL(url || '/', origin);
    if (['http:', 'https:'].includes(target.protocol)) return target.href;
  } catch {
    // No URL at all.
  }
  return new URL('/', origin).href;
}

/**
 * Reads the notification clicked, then shows what it is about: in a page already there, else in a new one.
 *
 * @param {PushPayload} data
 */
async function clicked(data) {
  const read = settings().read;
  if (data.id !== null && data.id !== undefined && read) {
    try {
      await worker.fetch(read, {
        method: 'POST',
        credentials: 'include',
        body: new URLSearchParams({ id: String(data.id) }),
      });
    } catch {
      // Unread still: the page shows it so.
    }
  }
  const target = targetOf(data.url);
  const open = await windows();
  // The pages left open count it read at once, whatever the hub told them.
  for (const client of open) client.postMessage({ type: 'collaborate:notifications-changed' });
  const there = open.find((client) => client.url === target);
  if (there) return there.focus();
  for (const client of open) {
    try {
      // Only a page this worker controls can be navigated; another answers null or throws.
      const navigated = await client.navigate(target);
      if (navigated) return navigated.focus();
    } catch {
      // The next page, or a new one.
    }
  }
  return worker.clients.openWindow(target);
}

worker.addEventListener('install', (event) => {
  event.waitUntil(worker.skipWaiting());
});

worker.addEventListener('activate', (event) => {
  event.waitUntil(worker.clients.claim());
});

worker.addEventListener('push', (event) => {
  event.waitUntil(received(event));
});

worker.addEventListener('notificationclick', (event) => {
  event.notification.close();
  event.waitUntil(clicked(event.notification.data || {}));
});
