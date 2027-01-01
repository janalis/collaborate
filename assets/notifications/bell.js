// @ts-check
// The bell of the notifications (templates/notifications/bell.html.twig), on every page that renders it.
//
// The server renders the latest notifications in the bell's menu, and tells the hub when the user's list
// changed -- never what: the bell asks for its list again (`settings.src`), counts what is unread, and tells
// the host of each notification newer than what it had shown (`collaborate:notification`, which the host
// shows as it shows its toasts). The service worker of web push tells an open page the same way.
//
// The page of all notifications (page.js) and the bell tell each other through the document:
// `collaborate:notifications-changed`, whose `origin` says who changed something. The page's (`origin:
// 'page'`) gives the bell the count it was answered; the bell's (`origin: 'bell'`) tells the host the
// counts after any change, and the page whether the list changed elsewhere (`heard`).

import { backgroundFetch, isAccepted, postJson } from '../http.js';
import { hubFor } from '../hub.js';
import { popoverMenu } from '../popover-menu.js';
import { fetchFragment, formatDates, isWebUrl, leaves, parseFragment, postChange, settingsOf } from './shared.js';

// The page and the topics list read these from shared.js: importing bell.js starts the bells.
export { fetchFragment, formatDates, leaves, parseFragment, postChange, settingsOf };

// Notices of the hub arriving together ask for the list once.
export const REFRESH_DELAY = 250;

// Above which the bell stops counting, unless the settings say otherwise.
export const MAX_COUNT = 99;

const ITEM = '.collaborate-notification';
const UNREAD = `${ITEM}[data-unread="true"]`;
const HEADER = '.collaborate-notifications__header';

// The notifications the host was told of, once each whatever told the page (hub, service worker, bells).
/** @type {Set<string | undefined>} */
const told = new Set();
// Those of them a page without the focus said nothing of, left to the system.
/** @type {Set<string | undefined>} */
const left = new Set();

/**
 * A web push public key, base64url as the server gives it, as the bytes `pushManager.subscribe()` takes.
 *
 * @param {string} value
 */
export function decodeKey(value) {
  const base64 = value.replace(/-/g, '+').replace(/_/g, '/');
  return Uint8Array.from(atob(base64.padEnd(Math.ceil(base64.length / 4) * 4, '=')), (char) => char.charCodeAt(0));
}

/**
 * Whether a subscription was made with these key bytes: one made with a key since rotated is not.
 *
 * @param {ArrayBuffer | null | undefined} buffer
 * @param {Uint8Array} key
 */
export function sameKey(buffer, key) {
  if (!buffer) return false;
  const bytes = new Uint8Array(buffer);
  return bytes.length === key.length && bytes.every((byte, index) => byte === key[index]);
}

/** The encoding of the payloads this browser decrypts, the standard one if it has it. */
export function pushEncoding(encodings = globalThis.PushManager?.supportedContentEncodings) {
  const known = Array.isArray(encodings) ? encodings : [];
  return known.includes('aes128gcm') ? 'aes128gcm' : (known[0] ?? 'aes128gcm');
}

/**
 * Whether this browser can be sent web pushes, and the server sends them.
 *
 * @param {Record<string, any>} settings
 */
export const pushSupported = (settings) =>
  Boolean(
    settings.push &&
      'serviceWorker' in navigator &&
      'PushManager' in window &&
      typeof globalThis.Notification === 'function'
  );

/**
 * Counts the notifications of a bell, keeps them told of what the hub and the service worker say, marks them
 * read, and switches web push on this device.
 *
 * @param {HTMLElement} root
 * @param {{
 *   hub?: import('../hub.js').CollaborateHub | null,
 *   fetcher?: typeof fetch,
 *   navigate?: (url: string) => void,
 *   serviceWorker?: ServiceWorkerContainer | null,
 *   announced?: Set<string | undefined>,
 *   unsaid?: Set<string | undefined>,
 * }} [options]
 */
export function initBell(
  root,
  {
    hub = hubFor(),
    fetcher = backgroundFetch,
    navigate = (url) => location.assign(url),
    serviceWorker = 'serviceWorker' in navigator ? navigator.serviceWorker : null,
    announced = told,
    unsaid = left,
  } = {}
) {
  const settings = settingsOf(root, 'data-collaborate-notifications');
  // Typed as found: a bell without either does not start, which the line below checks.
  const toggle = /** @type {HTMLElement} */ (root.querySelector('.collaborate-notifications__toggle'));
  const menu = /** @type {HTMLElement} */ (root.querySelector('.collaborate-notifications__menu'));
  const badge = /** @type {HTMLElement | null} */ (root.querySelector('.collaborate-notifications__count'));
  if (!toggle || !menu || !settings.src) return null;
  const maxCount = Number.isInteger(settings.maxCount) ? settings.maxCount : MAX_COUNT;
  // The name of the bell without its count, which the count is added to.
  const label = toggle.dataset.label ?? '';
  const unreadLabel = unreadPattern();

  /** @type {ReturnType<typeof setTimeout> | null} */
  let timer = null;
  /** @type {(() => void) | null} */
  let leave = null;
  let stopped = false;
  // The page's grant was refused: another one entered without loading (`collaborate:enter`) joins again.
  let refused = false;
  // A notice came while the menu was open: the list is asked for once it is closed.
  let owed = false;
  // The list is asked for because of what happened elsewhere, rather than on this very page.
  let heard = false;
  // The requests for the list, numbered: an answer older than the list shown is not news.
  let asked = 0;
  let shown = 0;
  // The newest notification the bell has shown: one newer than it, unread, is news.
  let newest = newestShown();

  /**
   * How the bell says how many are unread, `%count%` standing for the number: the template's own (`data-
   * unread-label`), or the one its server-rendered name shows, or English.
   */
  function unreadPattern() {
    if (toggle.dataset.unreadLabel) return toggle.dataset.unreadLabel;
    const name = toggle.getAttribute('aria-label') ?? '';
    const count = badge?.textContent.trim() ?? '';
    const prefix = `${label}, `;
    if (count && name.startsWith(prefix) && name.includes(count, prefix.length))
      return name.slice(prefix.length).replace(count, '%count%');
    return '%count% unread';
  }

  function newestShown() {
    return Math.max(
      0,
      ...[.../** @type {NodeListOf<HTMLElement>} */ (menu.querySelectorAll(ITEM))].map(
        (item) => Number(item.dataset.id) || 0
      )
    );
  }

  const isOpen = () => toggle.getAttribute('aria-expanded') === 'true';
  const unread = () => [.../** @type {NodeListOf<HTMLElement>} */ (menu.querySelectorAll(UNREAD))];
  const header = () => /** @type {HTMLElement | null} */ (menu.querySelector(HEADER));

  /** @param {number} count */
  function showCount(count) {
    const text = count > maxCount ? `${maxCount}+` : String(count);
    if (badge) {
      badge.textContent = text;
      badge.hidden = count === 0;
    }
    toggle.setAttribute('aria-label', count === 0 ? label : `${label}, ${unreadLabel.replace('%count%', text)}`);
  }

  /** How many the list says are unread: what its header counts, never less than what it shows. */
  function counted() {
    const value = Number.parseInt(header()?.dataset.unreadCount ?? '', 10);
    return Math.max(Number.isInteger(value) ? value : 0, unread().length);
  }

  function total() {
    const value = Number.parseInt(header()?.dataset.totalCount ?? '', 10);
    return Number.isInteger(value) ? value : null;
  }

  /** Nothing is left to mark as read: its button goes, the focus it had moving to the next item of the menu. */
  function dropReadAll() {
    const button = menu.querySelector('.collaborate-notifications__read-all');
    const focused = button !== null && button === document.activeElement;
    button?.remove();
    if (focused) /** @type {HTMLElement | null} */ (menu.querySelector('[role^="menuitem"]:not([hidden])'))?.focus();
  }

  /** Shows what is left unread: as the server counted it when it answered, as the list tells it otherwise. */
  /** @param {{ unread: number, total?: number | null } | null} [answer] */
  function settle(answer = null) {
    const counts = answer && Number.isInteger(answer.unread) ? answer : null;
    const head = header();
    if (head && counts) {
      head.dataset.unreadCount = String(counts.unread);
      if (Number.isInteger(counts.total)) head.dataset.totalCount = String(counts.total);
    }
    const count = counts ? counts.unread : counted();
    if (count === 0) dropReadAll();
    showCount(count);
    const reported = answer?.total;
    return { unread: count, total: Number.isInteger(reported) ? reported : total() };
  }

  /**
   * @param {{ unread: number, total: number | null | undefined }} counts
   * @param {boolean} [wasHeard]
   */
  function changed(counts, wasHeard = false) {
    document.dispatchEvent(
      new CustomEvent('collaborate:notifications-changed', {
        detail: { ...counts, origin: 'bell', heard: wasHeard },
      })
    );
  }

  /**
   * A page without the focus says nothing on a device web push reaches: the system shows it there, and a toast
   * nobody looks at would show it twice.
   */
  const silent = () => subscription !== null && !document.hasFocus();

  /**
   * Tells the host of a notification, once whatever told the page of it, unless the system shows it.
   *
   * @param {string | undefined} id
   * @param {string} text
   * @param {string | null} url
   */
  function announce(id, text, url) {
    if (announced.has(id)) return;
    announced.add(id);
    if (silent()) {
      unsaid.add(id);
      return;
    }
    // A host follows the url: it is given none that is no page.
    const target = url !== null && isWebUrl(url) ? url : null;
    document.dispatchEvent(new CustomEvent('collaborate:notification', { detail: { id, text, url: target } }));
  }

  /**
   * Marks notifications read once the server knows; a request that failed leaves them as they are.
   *
   * @param {HTMLElement[]} items
   * @param {string | null} [id]
   */
  async function markRead(items, id = null) {
    const answer = await postChange(settings.read, id, fetcher);
    if (!answer || stopped) return false;
    for (const item of items) item.dataset.unread = 'false';
    changed(settle(answer));
    return true;
  }

  // A function declaration: ask and refresh name each other.
  function ask() {
    if (stopped) return;
    timer ??= setTimeout(refresh, REFRESH_DELAY);
  }

  async function refresh() {
    timer = null;
    // A list never moves under the pointer.
    if (isOpen()) {
      owed = true;
      return;
    }
    const number = ++asked;
    const html = await fetchFragment(settings.src, fetcher);
    if (stopped || html === null || number < shown) return;
    const nodes = parseFragment(html);
    // An expired session answers the sign-in page: the list is left as it is.
    if (!nodes.some((node) => node instanceof Element && node.matches(HEADER))) return;
    // The menu was opened while the list was asked for.
    if (isOpen()) {
      owed = true;
      return;
    }
    shown = number;
    const before = newest;
    menu.replaceChildren(...nodes);
    formatDates(menu);
    renderPush();
    newest = Math.max(before, newestShown());
    const counts = settle();
    const wasHeard = heard;
    heard = false;
    // What came since, oldest first: the list is the newest first.
    for (const item of unread()
      .filter((entry) => Number(entry.dataset.id) > before)
      .reverse()) {
      announce(
        item.dataset.id,
        item.querySelector('.collaborate-notification__text')?.textContent.trim() ?? '',
        item.getAttribute('href')
      );
    }
    changed(counts, wasHeard);
  }

  /** Asks for the list because something happened elsewhere: another page, another device, the server. */
  function hear() {
    heard = true;
    ask();
  }

  // Once the menu closes, a list a notice asked for while it was open is asked for.
  function closed() {
    if (owed) {
      owed = false;
      ask();
    }
  }

  /** @param {MouseEvent} event */
  function click(event) {
    if (/** @type {Element} */ (event.target).closest('.collaborate-notifications__read-all')) {
      markRead(unread());
      return;
    }
    if (/** @type {Element} */ (event.target).closest('.collaborate-notifications__push')) {
      switchPush();
      return;
    }
    const link = /** @type {Element} */ (event.target).closest(`${ITEM}[href]`);
    const followed = link !== null && isWebUrl(/** @type {string} */ (link.getAttribute('href')));
    if (link && !followed) event.preventDefault();
    const item = /** @type {HTMLElement | null} */ (/** @type {Element} */ (event.target).closest(UNREAD));
    if (!item || !menu.contains(item)) return;
    if (followed && leaves(event)) {
      // Followed once the server knows it read: the page it leads to then counts it read, which a beacon
      // racing that page's own request could not promise. Followed all the same when the server was not told.
      event.preventDefault();
      markRead([item], item.dataset.id).then(() => {
        if (!stopped) navigate(/** @type {string} */ (item.getAttribute('href')));
      });
      return;
    }
    // What stays on the page, the link opened elsewhere included, hears the server's answer.
    markRead([item], item.dataset.id);
  }

  // The page of all notifications read, unread or cleared some: the bell shows the count it was answered.
  /** @param {Event} event the page's `collaborate:notifications-changed` */
  function pageChanged(event) {
    if (/** @type {CustomEvent} */ (event).detail?.origin !== 'page') return;
    if (Number.isInteger(/** @type {CustomEvent} */ (event).detail.unread))
      settle(/** @type {CustomEvent} */ (event).detail);
    ask();
  }

  // The service worker was pushed a notification while this page is open: the page says it, the hub may not.
  /** @param {MessageEvent} event */
  function pushed(event) {
    const data = event.data;
    // A page without the focus is told to count what the system shows: its list again, without a word.
    if (data?.type === 'collaborate:notifications-changed') {
      hear();
      return;
    }
    if (data?.type !== 'collaborate:notification') return;
    // Unanswered, as by a page without a bell, one that just lost the focus, or one that had not got it back when its
    // list brought this notification, the worker has the system show it.
    if (!silent() && !unsaid.has(String(data.id))) event.ports[0]?.postMessage(true);
    hear();
    if (data.id !== undefined && data.id !== null)
      announce(String(data.id), typeof data.body === 'string' ? data.body : '', data.url ?? null);
  }

  // Web push on this device: the switch of the menu, which a new list draws again.
  const push = pushSupported(settings) ? settings.push : null;
  const pushKey = push ? decodeKey(push.key) : null;
  /** @type {PushSubscription | null} */
  let subscription = null;
  let denied = false;
  let switching = false;

  function renderPush() {
    const button = /** @type {HTMLElement | null} */ (menu.querySelector('.collaborate-notifications__push'));
    const note = /** @type {HTMLElement | null} */ (menu.querySelector('.collaborate-notifications__push-denied'));
    if (button) {
      button.hidden = !push;
      button.setAttribute('aria-checked', String(subscription !== null));
      // Still reached by the keys, which a disabled button is not: the note under it says why.
      if (denied) button.setAttribute('aria-disabled', 'true');
      else button.removeAttribute('aria-disabled');
    }
    if (note) note.hidden = !denied;
  }

  /**
   * @param {string} url
   * @param {object} data
   */
  async function postPush(url, data) {
    try {
      return isAccepted(await postJson(fetcher, url, push.token, data));
    } catch {
      return false;
    }
  }

  /**
   * Attaches a subscription of this browser to the signed-in user; one the server refused is dropped.
   *
   * @param {PushSubscription} current
   */
  async function attach(current) {
    const { endpoint, keys } = current.toJSON();
    if (await postPush(push.subscribe, { endpoint, keys, encoding: pushEncoding() })) return current;
    await current.unsubscribe();
    return null;
  }

  /** @param {ServiceWorkerRegistration} registration */
  async function subscribe(registration) {
    return attach(await registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: pushKey }));
  }

  // Subscribed through the worker once it is active: a worker just registered is still installing the first time,
  // and a push service refuses a subscription without an active one.
  // Push starts only where the browser has service workers.
  const register = async () => {
    const workers = /** @type {ServiceWorkerContainer} */ (serviceWorker);
    await workers.register(push.worker, { scope: '/' });
    return workers.ready;
  };

  async function startPush() {
    renderPush();
    if (Notification.permission === 'denied') {
      denied = true;
      renderPush();
      return;
    }
    if (Notification.permission !== 'granted') return;
    try {
      const registration = await register();
      const existing = await registration.pushManager.getSubscription();
      if (!existing) subscription = null;
      else if (sameKey(existing.options?.applicationServerKey, /** @type {Uint8Array} */ (pushKey)))
        // Idempotent: attaches the device again to whoever is signed in now.
        subscription = await attach(existing);
      else {
        // The server's keys were rotated: what the old key encrypts no longer reaches this device.
        await existing.unsubscribe();
        await postPush(push.unsubscribe, { endpoint: existing.endpoint });
        subscription = await subscribe(registration);
      }
    } catch {
      subscription = null;
    }
    if (!stopped) renderPush();
  }

  async function switchPush() {
    if (switching || denied) return;
    switching = true;
    try {
      if (subscription) {
        const { endpoint } = subscription;
        await subscription.unsubscribe();
        subscription = null;
        await postPush(push.unsubscribe, { endpoint });
      } else {
        // Asked from this click alone: a browser refuses a prompt nobody asked for.
        const permission = await Notification.requestPermission();
        if (permission === 'granted') subscription = await subscribe(await register());
        else if (permission === 'denied') denied = true;
      }
    } catch {
      // Nothing changed on the device: the switch says what is.
    }
    switching = false;
    if (!stopped) renderPush();
  }

  function join() {
    if (!hub) return;
    let streamed = false;
    let lost = false;
    refused = false;
    leave = hub.join({
      channel: 'notifications',
      receive: () => hear(),
      // The hub keeps no history: what was published while the stream was lost is asked for.
      // Says on the bell whether its stream is open, as the cursors' layer does.
      opened: () => {
        streamed = true;
        root.dataset.connected = 'true';
        if (!lost) return;
        lost = false;
        hear();
      },
      closed: () => {
        lost = streamed;
        root.dataset.connected = 'false';
      },
      denied: () => {
        leave = null;
        refused = true;
        root.dataset.connected = 'false';
      },
    });
  }

  /** Leaves the hub: the bell's stream is no longer open. */
  function part() {
    leave?.();
    leave = null;
    root.dataset.connected = 'false';
  }

  // Joined while the page is hidden: a notification still comes to a tab nobody looks at. A page kept in the
  // back/forward cache leaves, and asks again on its return.
  /** @param {PageTransitionEvent} event */
  function hide(event) {
    part();
    if (!event.persisted) stop();
  }

  /** @param {PageTransitionEvent} event */
  function show(event) {
    if (!event.persisted || stopped || leave) return;
    join();
    hear();
  }

  /** @param {Event} event the host's `collaborate:enter`, whose grant the hub has taken */
  function enter(event) {
    if (!refused || typeof (/** @type {CustomEvent} */ (event).detail?.grant) !== 'string') return;
    join();
    // The hub keeps no history: what was published since the refusal is asked for.
    hear();
  }

  function stop() {
    stopped = true;
    clearTimeout(/** @type {number} */ (timer));
    part();
    menu.removeEventListener('click', click);
    unbindMenu();
    document.removeEventListener('collaborate:notifications-changed', pageChanged);
    document.removeEventListener('collaborate:enter', enter);
    serviceWorker?.removeEventListener('message', pushed);
    window.removeEventListener('pagehide', hide);
    window.removeEventListener('pageshow', show);
  }

  menu.addEventListener('click', click);
  const unbindMenu = popoverMenu(toggle, menu, { closed });
  document.addEventListener('collaborate:notifications-changed', pageChanged);
  document.addEventListener('collaborate:enter', enter);
  serviceWorker?.addEventListener('message', pushed);
  window.addEventListener('pagehide', hide);
  window.addEventListener('pageshow', show);
  formatDates(menu);
  settle();
  join();
  const pushing = push ? startPush() : Promise.resolve();

  return { stop, refresh, hear, pushing };
}

const started = new WeakSet();

/** Starts every bell of the page that has not started yet. */
export function startBells() {
  for (const root of /** @type {NodeListOf<HTMLElement>} */ (
    document.querySelectorAll('[data-collaborate-notifications]')
  )) {
    if (started.has(root)) continue;
    started.add(root);
    initBell(root);
  }
}

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', startBells);
else startBells();
