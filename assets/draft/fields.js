// @ts-check
import { bridge } from '../bridge.js';
import { textChange } from '../ckeditor5/text-change.js';
import { TextAdapter } from './text-adapter.js';
import { splitsPair } from './text-utils.js';

// The journal's label length (`config.labelLength`), in code points: a split surrogate pair is not valid JSON for PHP.
const LABEL_LENGTH = 255;

/**
 * The adapters of the form's own text controls: one whose control a host rendered again is gone at once, and what it
 * held goes to the next. (An editor replaced may still be typed in until it goes.)
 *
 * @type {WeakSet<object>}
 */
export const controlAdapters = new WeakSet();

/**
 * A peer's label as an autocomplete that inserts its items' HTML may show it: its text, escaped, or the id of a
 * choice whose label has none (an image alone, markup cut at the label's length). The server checks a label's
 * length, not its markup, so the markup of an option this page never rendered itself is not taken.
 *
 * @param {string} label
 * @param {string} id
 */
function escapedText(label, id) {
  const element = document.createElement('span');
  // Parsed in a document of its own, which loads and runs nothing.
  element.textContent = new DOMParser().parseFromString(label, 'text/html').body.textContent.trim() || id;
  return element.innerHTML;
}

/** @typedef {import('./session.js').DraftSession} DraftSession */
/** @typedef {import('./session.js').DraftEvent} DraftEvent */

/**
 * A value field's control other than a radio or checkbox group: an input or a select, read through whichever
 * of these properties its tag has; `tomselect` is the TomSelect instance an autocomplete attaches.
 *
 * @typedef {HTMLInputElement & Pick<HTMLSelectElement, 'options' | 'selectedOptions' | 'add'> & { tomselect?: any }}
 *   SingleControl
 */

/** @typedef {{ id: string, kind: string, value: any }} PendingValue */

/**
 * @typedef {object} ValueAdapter
 * @property {() => object | null} next
 * @property {(event: DraftEvent & { version: number }) => void} receive a value event names the version it was made on
 * @property {(value: unknown, extra?: object) => void} send
 * @property {() => boolean} withheld whether it holds a value its grant does not let the field have
 * @property {() => PendingValue | null | undefined} unsent its user's value, the draft given it or not
 * @property {() => boolean} [skipped] whether the draft's value is not shown, its user not offered it
 * @property {() => unknown} [made] the value its control was made from, or showed last
 * @property {() => boolean} [undoes] whether the form, saved, would undo the draft's value, which it does not show
 * @property {(state: { value?: any, version?: number | null }) => void} [sync] takes the draft's state of it, and shows
 *   what a renewed grant offers
 * @property {(value: any) => boolean | void} [adopt]
 * @property {() => void} [destroy] stops listening to the field's control
 */

/**
 * @param {DraftSession} session
 * @param {HTMLInputElement | HTMLTextAreaElement} control
 * @param {string} name
 * @param {import('./session.js').DraftField} state
 */
export function initializeText(session, control, name, state) {
  const buffer = new TextAdapter(state.initial || '', () => session.schedule());
  const value = () => buffer.value;
  // A script may have written the control without an event: its selection is of another text than the draft's.
  /** @param {number} offset */
  const within = (offset) => {
    const inside = Math.min(offset, buffer.value.length);
    return splitsPair(buffer.value, inside) ? inside - 1 : inside;
  };
  const receive = buffer.receive.bind(buffer);
  buffer.receive = (event) => {
    const focused = document.activeElement === control;
    const start = control.selectionStart;
    const end = control.selectionEnd;
    const range = focused && start !== null && end !== null ? buffer.track(within(start), within(end)) : null;
    try {
      receive(event);
      // Tagify dispatches change while it reloads the value; that is not a local edit.
      session.withApplying(() => {
        control.value = value();
        /** @type {any} */ (control).__tagify?.loadOriginalValues(control.value);
        if (range) control.setSelectionRange(range.start, range.end);
        control.dispatchEvent(new Event('input', { bubbles: true }));
        control.dispatchEvent(new Event('change', { bubbles: true }));
      });
    } finally {
      range?.detach();
    }
  };
  controlAdapters.add(buffer);
  session.register(name, buffer);
  control.value = value();
  const input = () => {
    // A field that left the draft is the page's alone.
    if (session.applying || session.left.has(name)) return;
    const before = value();
    const after = control.value;
    if (before === after) return;
    const { prefix, end, inserted } = textChange(before, after);
    buffer.transact([{ start: prefix, end, text: inserted }]);
  };
  buffer.adopt = (text) => {
    control.value = text;
    input();
  };
  control.addEventListener('input', input);
  control.addEventListener('change', input);
  // A slug widget (EasyAdmin's) writes its field, without an event, when its target is typed in or its lock
  // clicked: that write is this page's edit. A peer's edit of the target is applied here with an input
  // event too; the peer shares the slug its own widget computed, so this one must not rewrite the field.
  const { slug } = bridge();
  const owner = slug && control.matches(slug) ? control.form : null;
  const follow = () => {
    if (!session.applying) input();
    else if (control.value !== value()) control.value = value();
  };
  owner?.addEventListener('input', follow);
  owner?.addEventListener('click', follow);
  const destroy = buffer.destroy.bind(buffer);
  buffer.destroy = () => {
    control.removeEventListener('input', input);
    control.removeEventListener('change', input);
    owner?.removeEventListener('input', follow);
    owner?.removeEventListener('click', follow);
    destroy();
  };
  session.addRemover(() => buffer.destroy());
}

/**
 * A value field's model: one version, at most one unsent value, which replaces whatever a peer sent.
 * `show(event, pending)` renders a received value; `drops(event)` names a received value that cancels the unsent one;
 * `offered(value)` tells one the grant lets the field hold.
 *
 * @param {DraftSession} session
 * @param {(event: DraftEvent, pending: PendingValue | null | undefined) => void} show
 * @param {(event: DraftEvent) => boolean} [drops]
 * @param {(value: any) => boolean} [offered]
 * @returns {ValueAdapter}
 */
export function valueAdapter(session, show, drops = () => false, offered = () => true) {
  let version = 0;
  /** @type {PendingValue | null | undefined} */
  let pending;
  // The server would refuse it, and stop the draft: the page's own until the record holds it.
  const withheld = () => Boolean(pending) && !offered(pending?.value);
  return {
    next: () => (pending && !withheld() ? { ...pending, version } : null),
    withheld,
    unsent: () => pending,
    receive(event) {
      if (event.version < version) return;
      version = event.version + 1;
      const saved = withheld() && JSON.stringify(event.value) === JSON.stringify(pending?.value);
      if (pending?.id === event.id || saved || drops(event)) pending = null;
      show(event, pending);
    },
    /**
     * @param {unknown} value
     * @param {object} [extra]
     */
    send(value, extra = {}) {
      pending = { id: crypto.randomUUID(), kind: 'value', value, ...extra };
      session.schedule();
    },
  };
}

/**
 * @param {DraftSession} session
 * @param {RadioNodeList | SingleControl} control
 * @param {string} name
 * @param {import('./session.js').DraftField} state
 */
export function initializeValue(session, control, name, state) {
  /** @type {string | undefined} */
  let observed;
  const controls = control instanceof RadioNodeList ? Array.from(control) : [control];
  const singleMultipleChoice =
    /** @type {SingleControl} */ (control).type === 'checkbox' && Array.isArray(state.initial);
  const read = () => {
    if (control instanceof RadioNodeList) {
      if (controls.every((element) => element.type === 'checkbox'))
        return controls.filter((element) => element.checked).map((element) => element.value);
      return control.value;
    }
    if (singleMultipleChoice) return control.checked ? [control.value] : [];
    if (control.type === 'checkbox') return control.checked;
    if (control.multiple) return Array.from(control.selectedOptions, (option) => option.value);
    return control.value;
  };
  // A choice names its ids: a peer's autocomplete renders only the options it already selected.
  const labels = () => {
    if (/** @type {SingleControl} */ (control).tagName !== 'SELECT') return {};
    const selected = Array.from(/** @type {SingleControl} */ (control).selectedOptions)
      .filter((option) => option.value)
      .map((option) => [
        option.value,
        Array.from(option.textContent)
          .slice(0, session.configuration?.config?.labelLength ?? LABEL_LENGTH)
          .join(''),
      ]);
    return selected.length ? { labels: Object.fromEntries(selected) } : {};
  };
  /**
   * @param {any} value
   * @param {Record<string, string>} [names]
   */
  const render = (value, names = {}) => {
    if (control instanceof RadioNodeList) {
      if (controls.every((element) => element.type === 'checkbox')) {
        for (const element of controls) element.checked = value.includes(element.value);
      } else control.value = value;
      observed = JSON.stringify(read());
      return;
    }
    if (control.tagName === 'SELECT') {
      const values = Array.isArray(value) ? value : [value];
      const { valueField = 'value', labelField = 'text' } = control.tomselect?.settings || {};
      for (const id of values) {
        if (id && !Array.from(control.options).some((option) => option.value === String(id))) {
          const { htmlOptions } = bridge();
          const named = names[id] ?? String(id);
          const label = htmlOptions && control.matches(htmlOptions) ? escapedText(named, String(id)) : named;
          control.add(new Option(label, String(id)));
          control.tomselect?.addOption({ [valueField]: String(id), [labelField]: label });
        }
      }
    }
    if (control.tomselect) control.tomselect.setValue(value, true);
    else if (singleMultipleChoice) control.checked = value.includes(control.value);
    else if (control.type === 'checkbox') control.checked = Boolean(value);
    else if (control.multiple) {
      for (const option of control.options) option.selected = value.includes(option.value);
    } else control.value = value ?? '';
    observed = JSON.stringify(read());
  };
  // Several choices have no order: the record's is the one they were saved in, the browser's that of its options.
  /** @param {unknown} value */
  const identity = (value) => JSON.stringify(Array.isArray(value) ? [...value].sort() : value);
  /** @param {unknown} a @param {unknown} b */
  const same = (a, b) => identity(a) === identity(b);
  /**
   * Whether the grant lets this field hold a value: one of the options its control was built with, when it names
   * them. A field a renewed grant leaves out holds none. Another is refused by the server, and is not this user's to
   * choose, nor to show as theirs.
   *
   * @param {any} value
   */
  const offered = (value) => {
    const definition = session.definition(name);
    if (!definition) return false;
    const { options } = definition;
    return !options || [value ?? []].flat().every((choice) => options.includes(String(choice)));
  };
  const rendered = read();
  const prior = /** @type {ValueAdapter | undefined} */ (session.adapters.get(name));
  // The draft's value, whether its control shows it, and the one its control was made from: the record's, as the grant
  // tells it, then each the page showed. A Save that would undo another's choice is one where the last two differ.
  /** @type {Pick<DraftEvent, 'value' | 'labels'>} */
  let latest = { value: state.initial };
  let shown = false;
  let made = prior?.made ? prior.made() : session.definition(name)?.initial;
  const follow = () => {
    if (adapter.unsent()) return;
    // What its user is not offered stays out of the control, which is as the server built it, or as they left it.
    shown = offered(latest.value) || same(latest.value, read());
    if (!shown) return;
    made = latest.value;
    if (offered(latest.value)) render(latest.value, latest.labels);
  };
  // A received value fires no input or change: EasyAdmin's widgets would take it for the user's edit. Code that
  // derives one field from others listens for `collaborate:applied` instead.
  const applied = () => controls[0].dispatchEvent(new Event('collaborate:applied', { bubbles: true }));
  const adapter = valueAdapter(
    session,
    (event, pending) => {
      latest = event;
      shown = false;
      follow();
      if (!pending && shown) applied();
    },
    undefined,
    offered
  );
  observed = JSON.stringify(rendered);
  if (!session.history?.get(name)) follow();
  // A control a host rendered again: what was picked in the one before and not sent yet. One the grant does not name
  // stays the page's while the host renders it chosen.
  const held = prior?.withheld?.() ? prior.unsent() : null;
  const unsent = /** @type {PendingValue & { labels?: Record<string, string> } | null | undefined} */ (
    held && same(held.value, rendered) ? held : prior?.next()
  );
  prior?.destroy?.();
  session.register(name, adapter);
  if (unsent) {
    const { id, value, labels: names } = unsent;
    render(value, names);
    // Under its own id: the batch may be under way.
    adapter.send(value, { id, ...(names && { labels: names }) });
  }
  adapter.made = () => made;
  adapter.skipped = () => !shown && !adapter.unsent();
  adapter.undoes = () => Boolean(adapter.skipped?.()) && !same(latest.value, made);
  adapter.sync = ({ value, version }) => {
    // No event tells what was made of a field while the grant left it out. One as old as the adapter's is ignored.
    if (version) adapter.receive(/** @type {DraftEvent & { version: number }} */ ({ value, version: version - 1 }));
    if (shown) return;
    follow();
    if (shown) applied();
  };
  /** @param {unknown} value */
  adapter.adopt = (value) => {
    if (!offered(value)) return false;
    render(value);
    adapter.send(value, labels());
    return true;
  };
  const changed = () => {
    if (session.applying) return;
    const value = read();
    const current = JSON.stringify(value);
    if (current === observed) return;
    observed = current;
    adapter.send(value, labels());
  };
  for (const element of controls) {
    element.addEventListener('input', changed);
    element.addEventListener('change', changed);
  }
  adapter.destroy = () => {
    for (const element of controls) {
      element.removeEventListener('input', changed);
      element.removeEventListener('change', changed);
    }
  };
  session.addRemover(adapter.destroy);
}
