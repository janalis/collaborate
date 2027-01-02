// @ts-check
// The page of all notifications (templates/notifications/_page.html.twig).
//
// The server renders the newest rows and, when older ones exist, a last row naming where they are
// (`.collaborate-notification-more[data-next]`, holding a button): the script asks for them when that row
// comes into view or its button is pressed, and puts them in its place. It tells the server what the reader
// marks read, unread or clears, one row or all of them, and tells the bell (bell.js) through the document
// (`collaborate:notifications-changed`, `origin: 'page'`), which tells it in return when the hub said the
// list changed elsewhere (`origin: 'bell'`, `heard`).
import { backgroundFetch } from '../http.js';
import { fetchFragment, formatDates, isWebUrl, leaves, parseFragment, postChange, settingsOf } from './shared.js';

const ROW = '.collaborate-notification-row';
const MORE = '.collaborate-notification-more';

// How far under the window the older notifications are asked for.
export const MARGIN = '0px 0px 200px 0px';

// What a button of the toolbar tells the server, without an id.
/** @type {Record<string, string>} */
const ALL = { readAll: 'read', unreadAll: 'unread', clearAll: 'clear' };
const ONE = ['read', 'unread', 'clear'];

/**
 * @param {string[]} names
 * @param {string} [within]
 */
const buttons = (names, within = '') => names.map((name) => `${within}[data-action="${name}"]`).join(', ');

/**
 * The rows a fragment holds, with the row naming the next ones -- or null for anything else (a sign-in page).
 *
 * @param {string | null} html
 */
export function parseRows(html) {
  if (typeof html !== 'string') return null;
  const nodes = parseFragment(html);
  /** @param {ChildNode} node */
  const isRow = (node) =>
    node instanceof Element ? node.matches(`${ROW}, ${MORE}`) : /** @type {string} */ (node.textContent).trim() === '';
  return nodes.every(isRow) ? nodes.filter((node) => node instanceof Element) : null;
}

/**
 * Whether the reader confirms clearing them all, as the button asks (`data-confirm`): the host answers it
 * when it listens to `collaborate:notifications-confirm` and sets `detail.answer` (a boolean or a promise of
 * one), the browser's own dialog does otherwise. A button that asks nothing is not confirmed.
 *
 * @param {HTMLElement} button
 */
export async function confirmed(button) {
  const message = button.dataset.confirm;
  if (!message) return true;
  /** @type {{ message: string, answer: boolean | Promise<boolean> | undefined }} */
  const detail = { message, answer: undefined };
  document.dispatchEvent(new CustomEvent('collaborate:notifications-confirm', { detail }));
  if (detail.answer !== undefined) return Boolean(await detail.answer);
  return window.confirm(message);
}

/**
 * Loads the older notifications as the reader scrolls, and marks them read, unread or cleared.
 *
 * @param {HTMLElement} root
 * @param {{
 *   fetcher?: typeof fetch,
 *   navigate?: (url: string) => void,
 *   Observer?: typeof IntersectionObserver | undefined,
 * }} [options]
 */
export function initPage(
  root,
  { fetcher = backgroundFetch, navigate = (url) => location.assign(url), Observer = window.IntersectionObserver } = {}
) {
  const settings = settingsOf(root, 'data-collaborate-notifications-page');
  // Typed as found: a page without it does not start, which the line below checks.
  const list = /** @type {HTMLElement} */ (root.querySelector('.collaborate-notification-list'));
  if (!list) return null;
  const empty = /** @type {HTMLElement | null} */ (root.querySelector('.collaborate-notifications__empty'));
  // Where the keys go on from when what they were on is gone (tabindex="-1" in the template).
  const heading = /** @type {HTMLElement | null} */ (root.querySelector('.collaborate-notifications-page__title'));
  /** @type {Record<string, string>} */
  const hrefs = { read: settings.read, unread: settings.unread, clear: settings.clear };
  let stopped = false;

  // The requests of the page the server has not answered: the listings, and what the reader did.
  let loads = 0;
  let posts = 0;
  // The listing asked for last: an older one answered after it is dropped.
  let turn = 0;
  // What the bell heard while the page waited for the server: the listing is asked for once it answered.
  /** @type {{ unread?: number } | null} */
  let owed = null;

  /** Whether the listing holds the unread notifications only: one that is read leaves it. */
  const isUnreadOnly = () =>
    new URL(/** @type {string} */ (list.dataset.src), location.href).searchParams.get('unread') === '1';

  // Nothing is said to be missing while older notifications are still to be asked for.
  function showEmpty() {
    if (empty) empty.hidden = list.querySelector(`${ROW}, ${MORE}`) !== null;
  }

  /** Gives the focus to a row: to its button of an action when it shows one, to the first thing it offers otherwise -- or to the title. */
  /**
   * @param {Element | null | undefined} row
   * @param {string | null} [action]
   */
  function focusRow(row, action = null) {
    const control =
      (action ? row?.querySelector(`[data-action="${action}"]:not([hidden])`) : null) ??
      row?.querySelector('a, button:not([hidden])');
    /** @type {HTMLElement | null | undefined} */ (control ?? heading)?.focus();
  }

  /** Remembers what holds the focus in the list, and answers what gives it back once the rows were written again. */
  function keepFocus() {
    const focused = /** @type {HTMLElement} */ (document.activeElement);
    const row = /** @type {HTMLElement | null} */ (focused.closest(ROW));
    if (!row || !list.contains(row)) return () => {};
    return () => {
      const again = [.../** @type {NodeListOf<HTMLElement>} */ (list.querySelectorAll(ROW))].find(
        // The row itself, or the one after it where it is gone: the newest are first.
        (candidate) => Number(candidate.dataset.id) <= Number(row.dataset.id)
      );
      focusRow(again, focused.dataset.action);
    };
  }

  /** @param {string} url */
  async function fetchRows(url) {
    loads += 1;
    try {
      return parseRows(await fetchFragment(url, fetcher));
    } finally {
      loads -= 1;
      settled();
    }
  }

  /**
   * @param {string} url
   * @param {string | null} [id]
   */
  async function post(url, id = null) {
    posts += 1;
    try {
      return await postChange(url, id, fetcher, url === hrefs.clear ? settings.clearToken : null);
    } finally {
      posts -= 1;
      settled();
    }
  }

  // Once what asked went on: marking them all asks for the listing itself.
  function settled() {
    if (owed) setTimeout(catchUp);
  }

  /** Asks for the listing again for what the bell heard, unless the page still waits for the server. */
  function catchUp() {
    if (owed && !stopped && loads + posts === 0) reload(owed);
  }

  /**
   * Tells the bell and the host what is left.
   *
   * @param {{ unread: number, total?: number | null }} answer
   */
  function tell(answer) {
    document.dispatchEvent(
      new CustomEvent('collaborate:notifications-changed', {
        detail: { unread: answer.unread, total: answer.total ?? null, origin: 'page', heard: false },
      })
    );
  }

  // A function declaration: watch and loadMore name each other.
  async function loadMore() {
    const sentinel = /** @type {HTMLElement | null} */ (list.querySelector(MORE));
    // One listing at a time.
    if (!sentinel || loads > 0) return;
    const rows = await fetchRows(/** @type {string} */ (sentinel.dataset.next));
    // A failure leaves the row where it is: scrolling to it again asks again.
    if (!rows || stopped || !sentinel.isConnected) return;
    // The keys were on the button that leaves: they go on from the first of the rows it brought.
    const focused = sentinel.contains(document.activeElement);
    sentinel.replaceWith(...rows);
    formatDates(list);
    if (focused) focusRow(rows[0]);
    showEmpty();
    watch();
  }

  const observer = Observer
    ? new Observer(
        (entries) => {
          if (entries.some((entry) => entry.isIntersecting)) loadMore();
        },
        { rootMargin: MARGIN }
      )
    : null;

  /** Watches the row naming the next notifications; its button asks where a browser cannot. */
  function watch() {
    observer?.disconnect();
    const sentinel = list.querySelector(MORE);
    if (sentinel) observer?.observe(sentinel);
  }

  /**
   * The rows older than the ones the server just listed, which the reader had loaded, with the row naming the next
   * ones. None when the first rows are all there is, or when others may lie between.
   *
   * @param {Element[]} rows
   * @returns {HTMLElement[]}
   */
  function olderThan(rows) {
    const [oldest, more] = rows.slice(-2);
    if (!more?.matches(MORE)) return [];
    /** @param {Element} row */
    const idOf = (row) => Number(/** @type {HTMLElement} */ (row).dataset.id);
    const current = /** @type {HTMLElement[]} */ ([...list.children]);
    const last = idOf(oldest);
    const from = current.findIndex((row) => idOf(row) < last);
    // The newest row shown is older than the last one listed: what came between was never shown.
    return from > 0 ? current.slice(from) : [];
  }

  /**
   * Asks for the first notifications of the listing again, and shows them in place of the list; for what the bell
   * heard, with the older ones as far as the reader scrolled, which change in place.
   *
   * @param {{ unread?: number } | null} [told]
   */
  async function reload(told = null) {
    owed = null;
    turn += 1;
    const mine = turn;
    let rows = await fetchRows(/** @type {string} */ (list.dataset.src));
    if (!rows || stopped || mine !== turn) return;
    const first = rows.filter((row) => row.matches(ROW)).length;
    let older = told ? olderThan(rows) : [];
    while (older.length > 0) {
      const more = /** @type {HTMLElement} */ (rows.at(-1));
      const next = await fetchRows(/** @type {string} */ (more.dataset.next));
      if (stopped || mine !== turn) return;
      // Not listed this time: the rows left stay as they are.
      if (!next) break;
      rows = [...rows.slice(0, -1), ...next];
      older = olderThan(rows);
    }
    const restore = keepFocus();
    if (told?.unread === 0) for (const row of older) if (row.matches(ROW)) show(row, false);
    // The older ones are left in place rather than written again: the scroll and the focus stay where they are.
    const written = (older.length > 0 ? rows.slice(0, -1) : rows).map((row, index) =>
      inPlace(row, !told || index < first)
    );
    const kept = new Set([...written, ...older]);
    for (const row of [...list.children]) if (!kept.has(row)) row.remove();
    let at = list.firstElementChild;
    for (const row of written) {
      if (row === at) at = at.nextElementSibling;
      else list.insertBefore(row, at);
    }
    formatDates(list);
    restore();
    showEmpty();
    watch();
  }

  /**
   * Shows a row read or unread, and answers the button it then offers.
   *
   * @param {HTMLElement} row
   * @param {boolean} unread
   */
  function show(row, unread) {
    const offered = /** @type {HTMLElement} */ (row.querySelector(buttons([unread ? 'read' : 'unread'])));
    row.dataset.unread = String(unread);
    /** @type {HTMLElement} */ (row.querySelector(buttons([unread ? 'unread' : 'read']))).hidden = true;
    offered.hidden = false;
    return offered;
  }

  /**
   * The row to show for one the server listed: the one shown already, made as the server has it, unless it is written
   * anew. So is the row naming the next ones, whose button may have the focus.
   *
   * @param {Element} listed
   * @param {boolean} anew
   */
  function inPlace(listed, anew) {
    const { id, unread, next } = /** @type {HTMLElement} */ (listed).dataset;
    const row = /** @type {HTMLElement | null} */ (list.querySelector(next ? MORE : `${ROW}[data-id="${id}"]`));
    if (anew || !row) return listed;
    if (next) row.dataset.next = next;
    else show(row, unread === 'true');
    return row;
  }

  /** @param {HTMLElement} row */
  function drop(row) {
    // The button that was pressed leaves with its row: the keys go on from the same button of the row that
    // follows, of the one before when it was the last.
    if (row.contains(document.activeElement)) {
      const neighbour = [row.nextElementSibling, row.previousElementSibling].find((sibling) => sibling?.matches(ROW));
      focusRow(neighbour, /** @type {HTMLElement} */ (document.activeElement).dataset.action);
    }
    row.remove();
    showEmpty();
    // The older ones, when the last row shown left.
    if (!list.querySelector(ROW)) loadMore();
  }

  /**
   * Marks a notification read or unread, or clears it, once the server knows.
   *
   * @param {string} action
   * @param {HTMLElement} row
   */
  async function actOnRow(action, row) {
    const answer = await post(hrefs[action], row.dataset.id);
    if (!answer || stopped) return;
    if (action === 'clear' || (action === 'read' && isUnreadOnly())) drop(row);
    // The button that was pressed is gone.
    else show(row, action === 'unread').focus();
    tell(answer);
  }

  /**
   * Marks every notification of the reader read or unread, or clears them all once confirmed.
   *
   * @param {string} action
   * @param {HTMLElement} button
   */
  async function actOnAll(action, button) {
    if (action === 'clearAll' && !(await confirmed(button))) return;
    const answer = await post(hrefs[ALL[action]]);
    if (!answer || stopped) return;
    tell(answer);
    if (action === 'clearAll') {
      // An older listing still to be answered is dropped.
      turn += 1;
      list.replaceChildren();
      showEmpty();
      watch();
      return;
    }
    await reload();
  }

  /**
   * Keeps a button from being pressed again while the server is told. It is not disabled, which would take the
   * focus away from it: it says so (aria-disabled), and answers nothing meanwhile.
   *
   * @param {HTMLElement} button
   * @param {() => Promise<void>} work
   */
  async function press(button, work) {
    if (button.getAttribute('aria-disabled') === 'true') return;
    button.setAttribute('aria-disabled', 'true');
    try {
      await work();
    } finally {
      button.removeAttribute('aria-disabled');
    }
  }

  /**
   * Follows the link of an unread row once the server knows it read, as the bell does.
   *
   * @param {Element} link
   * @param {HTMLElement} row
   */
  async function follow(link, row) {
    await post(hrefs.read, row.dataset.id);
    if (!stopped) navigate(/** @type {string} */ (link.getAttribute('href')));
  }

  /** @param {MouseEvent} event */
  function click(event) {
    const one = /** @type {HTMLElement | null} */ (
      /** @type {Element} */ (event.target).closest(buttons(ONE, `${ROW} `))
    );
    if (one && list.contains(one)) {
      press(one, () =>
        actOnRow(/** @type {string} */ (one.dataset.action), /** @type {HTMLElement} */ (one.closest(ROW)))
      );
      return;
    }
    const all = /** @type {HTMLElement | null} */ (
      /** @type {Element} */ (event.target).closest(buttons(Object.keys(ALL)))
    );
    if (all) {
      press(all, () => actOnAll(/** @type {string} */ (all.dataset.action), all));
      return;
    }
    // Also where the row is watched: a listing that failed is asked for again.
    if (/** @type {Element} */ (event.target).closest(MORE)) {
      loadMore();
      return;
    }
    const link = /** @type {Element} */ (event.target).closest(`${ROW} a[href]`);
    if (!link) return;
    const row = /** @type {HTMLElement} */ (link.closest(ROW));
    if (!isWebUrl(/** @type {string} */ (link.getAttribute('href')))) event.preventDefault();
    else if (row.dataset.unread === 'true' && leaves(event)) {
      event.preventDefault();
      follow(link, row);
    }
  }

  // The bell was told by the hub: the reader did something on another page, or was told something.
  /** @param {Event} event */
  function heard(event) {
    const { detail } = /** @type {CustomEvent} */ (event);
    if (detail?.origin !== 'bell' || !detail.heard) return;
    owed = detail;
    catchUp();
  }

  function stop() {
    stopped = true;
    observer?.disconnect();
    root.removeEventListener('click', click);
    document.removeEventListener('collaborate:notifications-changed', heard);
  }

  root.addEventListener('click', click);
  document.addEventListener('collaborate:notifications-changed', heard);
  formatDates(list);
  showEmpty();
  watch();

  return { stop, reload: () => reload(), loadMore };
}

const started = new WeakSet();

/** Starts every page of notifications that has not started yet. */
export function startPages() {
  for (const root of document.querySelectorAll('[data-collaborate-notifications-page]')) {
    if (started.has(root)) continue;
    started.add(root);
    initPage(/** @type {HTMLElement} */ (root));
  }
}

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', startPages);
else startPages();
