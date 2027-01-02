// @ts-check

import { bridge } from '../bridge.js';
import { hasPendingUpload } from '../ckeditor5/source.js';
import { backgroundFetch, HttpError, NetworkError, postJson, statusOf } from '../http.js';
import { hubFor } from '../hub.js';
import { CollaborateBar, confirmAction, STATES } from './bar.js';
import { initializeCollections } from './collections.js';
import { renderConflicts } from './conflicts.js';
import { controlAdapters, initializeText, initializeValue, valueAdapter } from './fields.js';
import { DraftHistory } from './history.js';
import { grantScope, refreshRecord, renewGrant, request, wireGrant } from './transport.js';

// How long a page whose form was posted may take to be left, in milliseconds: an edit sent while its Save is under
// way would fail it, so longer than any answer should take.
const POSTED_LIMIT = 60_000;

/**
 * Whether a submission's answer replaces this page, rather than showing in another window or a frame.
 *
 * @param {SubmitEvent} submission
 */
function navigates({ submitter, target: form }) {
  const target =
    submitter?.getAttribute('formtarget') ||
    /** @type {HTMLFormElement} */ (form).getAttribute('target') ||
    document.querySelector('base[target]')?.getAttribute('target') ||
    '';
  return ['', '_self', '_top', '_parent'].includes(target.toLowerCase()) || target === window.name;
}

/**
 * What a form's `data-collaborate` attribute holds (FormDraft's Configuration).
 *
 * @typedef {object} DraftConfiguration
 * @property {string} grant
 * @property {string} url
 * @property {string} csrf
 * @property {Record<string, string>} messages
 * @property {boolean} isNew
 * @property {string} editUrl
 * @property {string | null} invitation
 * @property {Record<string, number>} config
 */

/**
 * A field's state in the draft, as Join and Replay answer it, or as the grant's schema defines a field added since.
 *
 * @typedef {object} DraftField
 * @property {string} type text, value, rich, member or collection
 * @property {any} initial
 * @property {any} value
 * @property {any} [saved]
 * @property {number | null} [version]
 * @property {number | null} [savedVersion]
 * @property {number} [initialVersion]
 * @property {string} [schema]
 * @property {string} [formName]
 */

/**
 * What Join answers: the draft at its current revision.
 *
 * @typedef {object} DraftState
 * @property {Record<string, DraftField>} fields
 * @property {DraftEvent[]} events
 * @property {number} generation
 * @property {number} revision
 * @property {number} savedRevision
 * @property {Actor | null} [savedBy]
 * @property {string} [digest]
 * @property {string} [stamp]
 * @property {string | number | null} [recordId]
 * @property {Record<string, unknown>} [conflicts]
 */

/**
 * A journal event, or a hub notice of one: a field's value or model operations, a Discard, a record saved.
 *
 * @typedef {object} DraftEvent
 * @property {string} kind
 * @property {string} field
 * @property {number} revision
 * @property {number} [generation]
 * @property {number} [version]
 * @property {string} [id]
 * @property {any} [value]
 * @property {Record<string, string>} [labels]
 */

/** @typedef {{ label?: string, userId?: string | number } | null | undefined} Actor */

/** @typedef {import('./adapter.js').Adapter} Adapter */
/** @typedef {import('../ckeditor5/operation-buffer.js').Held} Held */

/**
 * @typedef {{ ready: boolean, claimed?: boolean, grace?: ReturnType<typeof setTimeout>, resolve: () => void,
 *   promise: Promise<void> }} EditorWaiter
 */
/**
 * What `editorConfiguration()` hands one editor of a field, as `collaborate`: the `Collaborate` plugin follows the
 * draft only while `current` answers `true`, and calls `ready` once it does; the host calls `failed` when the editor
 * cannot be created or wired, or `release` when the field leaves the form without one. Each settles this editor's
 * wait only, and nothing once a later editor of the field or the field's removal replaced it.
 *
 * @typedef {object} EditorHandle
 * @property {() => DraftSession} getSession
 * @property {string} field
 * @property {() => boolean} current
 * @property {() => void} ready
 * @property {() => void} failed
 * @property {() => void} release
 */

/** @type {WeakMap<HTMLFormElement, DraftSession>} */
const sessions = new WeakMap();

// How many times a field's editor may be asked for, none ready since, before the draft takes the host for one
// re-creating it in a loop: enough for slow plugin loading and a few rebuilds of a widget meanwhile.
const EDITOR_ASKS = 10;

/** How long a notice stored as the page reloads stays for the reload to say, in milliseconds. */
const NOTICE_AGE = 60_000;

/** @param {unknown} error */
const messageOf = (error) => (error instanceof Error ? error.message : String(error));
/** @param {string} text */
const escapePattern = (text) => text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
const matchers = new WeakMap();
/**
 * Compiled once per grant schema: every form mutation looks each control up again.
 *
 * @param {Record<string, any>} schema the grant's field definitions, by pattern
 */
const matcher = (schema) => {
  if (!matchers.has(schema)) {
    const entries = Object.entries(schema);
    matchers.set(schema, {
      definitions: entries.map(([pattern, definition]) => [
        pattern,
        definition,
        new RegExp(
          `^${escapePattern(pattern)
            .replaceAll('__name__', '[a-zA-Z0-9_-]{1,80}')
            .replaceAll('__member__', '@[a-zA-Z0-9_-]{1,80}')}$`
        ),
      ]),
      keys: entries.map(([key, field]) => {
        const physical = field.formName || key;
        return [
          key,
          physical,
          new RegExp(`^${escapePattern(physical).replaceAll('__name__', '[a-zA-Z0-9_-]{1,80}')}$`),
        ];
      }),
      fieldKeys: new Map(),
    });
  }
  return matchers.get(schema);
};

/**
 * The fields of a schema a control may follow: its own name, or the keys of the definitions whose form name matches
 * it. Several for an entry a page adds, whose kinds may each have a field of that name (Drupal: paragraph types whose
 * texts start in formats of their own).
 *
 * @param {Record<string, any>} schema
 * @param {string} name
 * @returns {string[]}
 */
const keysIn = (schema, name) => {
  if (schema[name]) return [name];
  const { keys, fieldKeys } = matcher(schema);
  if (!fieldKeys.has(name)) {
    /** @type {[string, string, RegExp][]} the logical key, its form name, and the pattern of that name */
    const matches = keys.filter(
      /** @param {[string, string, RegExp]} key */
      ([, , expression]) => expression.test(name)
    );
    const own = matches.find(([, form]) => form === name);
    const names = (own ? [own] : matches).map(([key, form]) => key.slice(0, key.length - form.length) + name);
    fieldKeys.set(name, names.length ? names : [name]);
  }
  return fieldKeys.get(name);
};

/** A form owns one ordered network queue; individual fields own their model versions. */
export class DraftSession {
  /**
   * @param {HTMLFormElement} form
   * @param {DraftConfiguration} configuration
   * @param {typeof fetch} [fetcher]
   * @param {import('../hub.js').CollaborateHub | null} [hub]
   */
  constructor(form, configuration, fetcher = backgroundFetch, hub = hubFor()) {
    this.form = form;
    this.configuration = configuration;
    this.fetcher = fetcher;
    this.hub = hub;
    /** @type {Map<string, Adapter>} */
    this.adapters = new Map();
    this.history = new DraftHistory();
    /** @type {Set<string>} */
    this.reported = new Set();
    // What editors gone held unsent (a format switched, their last ~150 ms), until the field's next editor takes it
    // over.
    /** @type {{ field: string, held: Held }[]} */
    this.retiring = [];
    // How many times each field was removed: an editor going after its field was removed keeps nothing of it.
    /** @type {Map<string, number>} */
    this.removals = new Map();
    // Editors a later one of their field replaced, not gone yet: what they hold is unsent until they go.
    /** @type {{ field: string, adapter: Adapter }[]} */
    this.replaced = [];
    // The failures said in the console: the network failing again and again says so once.
    /** @type {Set<string>} */
    this.said = new Set();
    // Typed Markdown source not yet applied to its editor's model: flush() applies it before sending.
    /** @type {Map<string, () => void>} */
    this.sources = new Map();
    this.revision = 0;
    // The draft's as this page joined it.
    this.joined = 0;
    // The fields a Save was held for: others' choices its user is not offered.
    /** @type {string[]} */
    this.undoing = [];
    this.generation = 0;
    // How many flushes failed in a row: each waits longer than the one before to be tried again.
    this.failures = 0;
    // The form was posted, and this page is being left.
    this.posted = false;
    /** @type {ReturnType<typeof setTimeout> | null} */
    this.postedTimer = null;
    // The highest revision a notice announced while a replay was under way (Infinity: unknown).
    this.awaited = 0;
    this.abort = new AbortController();
    /** @type {string | null} the grant the server verified: requests send its signature alone */
    this.acknowledged = null;
    /** @type {Promise<boolean> | null} the renewal of a refused grant every request it failed awaits */
    this.renewal = null;
    /** @type {(() => void)[]} */
    this.removers = [];
    /** @type {HTMLInputElement[]} the save fields this session added to the form */
    this.added = [];
    /** @type {Map<string, number>} how many times each field's editor was given its time, none ready since */
    this.asked = new Map();
    // Settled once the draft stops: a save awaiting editors then waits no more. One rejection serves every save.
    /** @type {(value: unknown) => void} */
    let end;
    this.stopping = new Promise((resolve) => {
      end = resolve;
    }).then(() => {
      throw new Error('Collaborate draft stopped.');
    });
    this.stopping.catch(() => {});
    this.ended = () => end(undefined);
    // The adapter each control of the form feeds, and of which field.
    /** @type {WeakMap<Element, { name: string, adapter: unknown }>} */
    this.bound = new WeakMap();
    // Set by the modules sharing the session: a received value being written to a control (fields.js and the
    // CKEditor plugin), the scan of the form's collection rows (collections.js), the conflicts the review shows
    // (conflicts.js, once the join answered).
    this.applying = false;
    /** @type {(() => void) | null} */
    this.scanCollections = null;
    /** @type {Record<string, unknown> | undefined} */
    this.conflicts = undefined;
    // Join answers it before anything reads it: start() waits for the join.
    this.state = /** @type {DraftState} */ (/** @type {unknown} */ (undefined));
    // When the last replay answered: none yet.
    this.pulled = 0;
    /** @type {Map<string, EditorWaiter>} */
    this.editorWaiters = new Map();
    // The fields this page keeps to itself (the bridge's `kept`), each with the record's value as it left the draft.
    /** @type {Map<string, string>} */
    this.left = new Map();
    this.schema = grantScope(configuration.grant).fields;
    // Lock existing content, not the live status/recovery controls added below.
    // Inert leaves Symfony/widget disabled and readonly settings untouched.
    // Widgets clone individual controls while booting. Lock their containers
    // so those clones cannot inherit a temporary inert attribute.
    this.startupControls = Array.from(
      new Set([...form.children, ...Array.from(form.elements).filter((element) => !form.contains(element))])
    ).filter((element) => !element.hasAttribute('inert'));
    for (const element of this.startupControls) element.setAttribute('inert', '');
    this.bar = new CollaborateBar(
      configuration.messages,
      () => this.discardDraft(),
      () => this.saveFromBar()
    );
    this.discard = this.bar.discard;
    form.prepend(this.bar.element);
    this.setStatus('connecting');
    this.conflictPanel = document.createElement('section');
    this.conflictPanel.className = 'collaborate-conflicts alert alert-warning';
    this.conflictPanel.hidden = true;
    this.conflictPanel.dataset.collaborateConflicts = '';
    this.bar.element.after(this.conflictPanel);
    /** @param {Event} event */
    this.earlySubmit = (event) => {
      event.preventDefault();
      event.stopImmediatePropagation();
    };
    form.addEventListener('submit', this.earlySubmit, true);
    this.ready = this.start();
    this.compositionStart = () => {
      this.composing = true;
    };
    this.compositionEnd = () => {
      this.composing = false;
      this.schedule();
    };
    form.addEventListener('compositionstart', this.compositionStart);
    form.addEventListener('compositionend', this.compositionEnd);
    /** @param {PageTransitionEvent} event */
    this.unload = (event) => (event.persisted ? this.suspend() : this.stop());
    /** @param {PageTransitionEvent} event */
    this.restore = (event) => {
      if (event.persisted) this.resume();
    };
    window.addEventListener('pagehide', this.unload);
    window.addEventListener('pageshow', this.restore);
    // Another form posted with a save field of this draft a host moved into it would post this draft's grant and
    // revision: taken out first. Kept as long as the page, a stopped draft keeping its save fields.
    window.addEventListener(
      'submit',
      (event) => {
        if (event.target === this.form) return;
        for (const added of this.added) if (added.form === event.target) added.remove();
      },
      true
    );
  }

  /**
   * A timing or size the form's `config` sets, or its default.
   *
   * @param {string} name
   * @param {number} fallback
   */
  setting(name, fallback) {
    return this.configuration.config?.[name] ?? fallback;
  }

  /**
   * Shows a state; `name`, another editor's, takes the message that names who did it.
   *
   * @param {string} key
   * @param {string | null} [name]
   */
  setStatus(key, name = null) {
    // A draft back on its feet says the next failure of its network again.
    if (key === 'saved' || key === 'draft') this.said.clear();
    this.form.dataset.collaborateState = key;
    this.bar.setState(key, this.message(key, name));
  }

  /**
   * @param {string} key
   * @param {string | null} [name]
   */
  message(key, name = null) {
    const messages = this.configuration.messages;
    if (name && messages[`${key}By`]) return messages[`${key}By`].replace('%name%', () => name);
    // A state may say another's message (a Save the stopped draft could not post says any such Save's).
    const text = STATES[key]?.message ?? key;
    return messages[text] || text;
  }

  /**
   * The other editor who did what `actor` names, or nobody: this account's own sessions are no one else.
   *
   * @param {Actor} actor
   * @returns {string | null}
   */
  peerName(actor) {
    return actor?.label && actor.userId && actor.userId !== grantScope(this.configuration.grant).userId
      ? actor.label
      : null;
  }

  /** Saved or unsaved, naming the other editor whose Save the draft holds. */
  settled() {
    // What a field kept to this page holds is unsaved, whatever the draft says of it.
    if (this.revision === this.state.savedRevision && !this.local())
      this.setStatus('saved', this.peerName(this.state.savedBy));
    else this.setStatus('draft');
  }

  /**
   * What a failed action tells the editor: a lost connection waits, a refusal does not.
   *
   * @param {any} error whatever the action threw: an HttpError, an AbortError, a network failure
   */
  failed(error) {
    if (this.stopped || this.suspended || error?.name === 'AbortError') return;
    const status = error?.status;
    // The network's failure, or the page's own: said in the console once, a page's bug found there.
    if (!status && !this.said.has(messageOf(error))) {
      this.said.add(messageOf(error));
      console.error('Collaborate:', error);
    }
    if (!status || status === 429 || status >= 500) this.setStatus('offline');
    else if (status === 409) {
      this.setStatus('changed');
      this.pull().catch(() => {});
    } else this.setStatus('failed');
  }

  /**
   * Whether a Save's failure is the page's own: no answer's status, not the network's (reaching the server or
   * reading its answer: a NetworkError), nor an abort, nor the draft stopping.
   *
   * @param {unknown} error
   */
  pageBug(error) {
    const failure = /** @type {{ status?: unknown, name?: string }} */ (error);
    return (
      !this.stopped &&
      !this.suspended &&
      failure?.status === undefined &&
      !(error instanceof NetworkError) &&
      failure?.name !== 'AbortError'
    );
  }

  /**
   * @param {string} action
   * @param {object} [body]
   * @param {boolean} [renewed]
   * @returns {Promise<any>} the server's JSON answer, or null for 204
   */
  request(action, body = {}, renewed = false) {
    return request(this, action, body, renewed);
  }

  async start() {
    try {
      // A Save holds the draft for up to 10 s: Join keeps asking a little longer than that.
      const deadline = Date.now() + this.setting('joinRetry', 12_000);
      for (;;) {
        try {
          this.state = await this.request('join');
          break;
        } catch (error) {
          const status = statusOf(error);
          if (this.stopped || Date.now() >= deadline || status === null || ![429, 503].includes(status)) throw error;
          await new Promise((resolve) => setTimeout(resolve, 1000));
        }
      }
      this.generation = this.state.generation;
      this.revision = this.state.revision;
      this.joined = this.revision;
      this.digest = this.state.digest;
      this.stamp = this.state.stamp;
      for (const event of this.state.events) this.remember(event);
      for (const [name, field] of Object.entries(this.state.fields)) {
        if (field.type === 'rich' && this.form.elements.namedItem(this.formName(name)) && this.follow(name))
          this.editorWaiter(name);
      }
      this.removers.push(initializeCollections(this));
      this.initializeControls();
      if (this.state.recordId && this.configuration.isNew) {
        this.recordCreated(this.state.recordId);
        return;
      }
      /** @param {SubmitEvent} event */
      this.onSubmit = async (event) => {
        if (this.submitting) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        // This handler stops EasyAdmin's own double-submit guard: a second Save meanwhile would post the form twice.
        if (this.composing || this.suspended || this.resuming || this.saving) return;
        this.saving = true;
        // Saved again, the page was not left by the Save before: what was typed since goes to the draft first. Posted
        // without it, the server would journal the difference, and the page send its edit on top.
        this.forgetPosted();
        this.posted = false;
        try {
          // The server's part: what fails there (the network, the server, the draft) is said as always.
          /** @type {unknown} */
          let failure = null;
          try {
            await this.refreshRecord();
            await this.flush();
          } catch (error) {
            failure = error;
          }
          // An editor that never came stopped the draft meanwhile: the Save posts the form as usual.
          if (this.ordinary) this.post(event.submitter);
          else if (failure && this.pageBug(failure)) {
            // Neither the server's nor the network's: the page's own, its Save to press again.
            console.error('Collaborate: the form could not be saved; save again.', failure);
            this.setStatus('notSaved');
          } else if (failure) this.failed(failure);
          else this.submit(event.submitter);
        } finally {
          this.saving = false;
        }
      };
      this.form.addEventListener('submit', this.onSubmit, true);
      this.form.removeEventListener('submit', this.earlySubmit, true);
      if (this.configuration.invitation) this.bar.invitation(this.configuration.invitation);
      this.startTimers();
      // An entry this page cannot show stopped it already, and its state says so.
      if (!this.stopped) this.settled();
      this.showNotice();
      // Every Save and replay comes after this: `this.conflicts` holds a set of conflicts from here on.
      this.renderConflicts(this.state.conflicts || {});
      this.initialized = true;
      this.unlockControls();
      this.connect();
    } catch (error) {
      if (!this.stopped) this.setStatus('unavailable');
      // Without a shared draft the form keeps the ordinary Symfony submission path.
      this.stop();
      throw error;
    }
  }

  /**
   * The page's part of a Save, once the draft holds every edit: what fails here is the page's own, the Save left to
   * press again.
   *
   * @param {HTMLElement | null} [submitter]
   */
  submit(submitter) {
    if (this.stopped || this.suspended || this.resuming || this.composing) return;
    // Posted, another's choice this page could not show would be undone by the one its form holds.
    this.undoing = this.overtaken();
    if (this.undoing.length) this.renderConflicts(/** @type {Record<string, unknown>} */ (this.conflicts));
    // A form that can save has joined: its conflicts are known.
    if (Object.keys(/** @type {Record<string, unknown>} */ (this.conflicts)).length) {
      this.setStatus('conflict');
      try {
        this.conflictPanel.scrollIntoView?.({ block: 'nearest' });
        this.conflictPanel.querySelector('h2')?.focus();
      } catch {
        // The review stays where it is: the bar says there are conflicts.
      }
      return;
    }
    try {
      this.hidden('_collaborate_grant', this.configuration.grant);
      this.hidden('_collaborate_revision', String(this.revision));
      this.hidden('_collaborate_generation', String(this.generation));
    } catch (error) {
      console.error('Collaborate: the form could not be saved; save again.', error);
      this.setStatus('notSaved');
      return;
    }
    this.submitting = true;
    // The form posts the revision above: an edit sent after it would read as a peer's and fail the save.
    // A submission that no handler cancelled leaves the page, unless another window shows its answer; one blocked by
    // validation dispatches nothing.
    /** @param {SubmitEvent} submission */
    const posted = (submission) => {
      if (submission.defaultPrevented || !navigates(submission)) return;
      this.posted = true;
      this.forgetPosted();
      // A page still there that long after (a download, an empty answer, a prompt answered by staying) goes on.
      this.postedTimer = setTimeout(() => {
        this.postedTimer = null;
        this.posted = false;
        this.schedule();
      }, POSTED_LIMIT);
    };
    window.addEventListener('submit', posted);
    try {
      this.post(submitter);
    } finally {
      window.removeEventListener('submit', posted);
      this.submitting = false;
    }
  }

  /**
   * @param {string} name
   * @param {string} value
   */
  hidden(name, value) {
    // The hidden inputs this session added: a host's own control of the name, or the id, is not the session's.
    // One a host took out of the form is added again; one it moved into another form, where it would post this
    // draft's grant and revision, is taken out of there.
    this.added = this.added.filter((added) => {
      if (added.form === this.form) return true;
      added.remove();
      return false;
    });
    let control = this.added.find((added) => added.name === name);
    if (!control) {
      control = document.createElement('input');
      control.type = 'hidden';
      control.name = name;
      this.form.append(control);
      this.added.push(control);
    }
    control.value = value;
  }

  // The save fields this page added: a form left to ordinary saving posts none of them. (A draft stopped otherwise
  // keeps them: a host posting the form later posts the revision it was saved at.)
  forgetSaveFields() {
    for (const control of this.added.splice(0)) control.remove();
  }

  /**
   * Posts the form with the button the user pressed. One gone from the form meanwhile (its actions rendered again)
   * posts nothing, the browser refusing it: another button would run another action. The bar says to save again.
   *
   * @param {HTMLElement | null} [submitter]
   */
  post(submitter) {
    try {
      if (submitter) this.form.requestSubmit(submitter);
      else this.form.requestSubmit();
    } catch (error) {
      console.error('Collaborate: the form could not be saved; save again.', error);
      // A draft stopped meanwhile has no Discard to offer: its Save posts the form the ordinary way.
      this.setStatus(this.stopped ? 'notPosted' : 'notSaved');
    }
  }

  /** @param {HTMLTextAreaElement} field the rich editor's source element */
  async editorConfiguration(field) {
    try {
      await this.ready;
    } catch {
      return {};
    }
    const name = this.fieldKey(field.name);
    if (this.stopped) return {};
    const state = this.ensureField(name);
    // One in another format follows nothing: its editor starts from the textarea, as its host left it.
    if (!state || !this.follow(name) || this.stopped) return {};
    // A field the draft follows as text gets an editor it cannot follow (a Drupal format switched to CKEditor 5):
    // what is typed there would not be shared, and a peer's edits would be lost, so the draft stops.
    if (state.type !== 'rich') {
      console.error(
        `Collaborate: "${field.name}" is shared as text, not rich text, and the draft cannot follow it in an editor ` +
          '(a Symfony form type: list its block prefix in drafts.rich_text.block_prefixes; Drupal: its text format ' +
          'was switched to one with CKEditor 5).'
      );
      this.editorFailed();
      return {};
    }
    const collaborate = this.editorHandle(name);
    // Asked too many times, the draft stopped: the editor starts from the textarea.
    if (this.stopped) return {};
    return { initialData: state.initial, collaborate };
  }

  /**
   * Whether the draft follows a field, once joined, without taking it on: a host hiding a followed field behind an
   * editor the draft cannot follow (one on a field followed as text, another than CKEditor 5) stops the draft.
   *
   * @param {{ name: string }} field
   */
  async follows(field) {
    try {
      await this.ready;
    } catch {
      return false;
    }
    const name = this.fieldKey(field.name);
    // A field the draft follows from its definition on (a row typed in, a row added since) counts too.
    return Boolean(this.state?.fields[name] ?? this.definition(name)) && this.follow(name);
  }

  /**
   * The control of a name, or the first of its group.
   *
   * @param {string} name
   */
  control(name) {
    const found = this.form.elements.namedItem(name);
    return /** @type {Element | null} */ (found instanceof RadioNodeList ? found[0] : found);
  }

  /**
   * Whether the page's control of a field holds the field's content. One of another field's (two name the same
   * control) does not; nor does one the bridge says the page keeps to itself, which leaves the draft until the page
   * is opened again: back to what the field holds, it has content of its own the draft's would replace, so the draft
   * stops instead, and the form saves the ordinary way.
   *
   * @param {string} name
   */
  follow(name) {
    const form = this.formName(name);
    if (this.fieldKey(form) !== name) return false;
    const control = this.control(form);
    const kept = this.keeps(name);
    if (kept && !this.left.has(name)) {
      this.left.set(name, JSON.stringify(this.definition(name)?.initial));
      this.detachField(name);
      if (this.initialized && !this.stopped) this.settled();
    }
    if (!this.left.has(name)) return true;
    if (!kept && control) this.editorFailed();
    return false;
  }

  /**
   * Whether a field's content may be written to its control, or what the control holds sent as the field's: asked as
   * each is done, as nothing tells when a host begins a change it finishes later.
   *
   * @param {string} name
   */
  holds(name) {
    return (!this.left.has(name) && !this.keeps(name)) || this.follow(name);
  }

  /**
   * Whether the bridge says the page keeps a field's control to itself, as it is now.
   *
   * @param {string} name
   */
  keeps(name) {
    const form = this.formName(name);
    const control = this.control(form);
    return Boolean(control && bridge().kept(control, name, form));
  }

  /**
   * Whether the draft's content may be given to a field's next editor.
   *
   * @param {{ name: string }} field
   */
  shares(field) {
    return !this.stopped && this.holds(this.fieldKey(field.name));
  }

  /** The host changed what some controls hold (Drupal: a text's format): those the page now keeps leave the draft. */
  reconsider() {
    if (!this.initialized || this.stopped) return;
    for (const name of Object.keys(this.state.fields)) this.follow(name);
  }

  /**
   * The wait for the editor of a field asked for now: the one the join set up, or a new one once an editor claimed
   * that, whoever awaited the previous one awaiting this one.
   *
   * @param {string} name
   * @returns {EditorHandle}
   */
  editorHandle(name) {
    const previous = this.editorWaiters.get(name);
    if (previous?.claimed) {
      clearTimeout(previous.grace);
      this.editorWaiters.delete(name);
    }
    const waiter = this.editorWaiter(name);
    // Whoever awaited the previous editor awaits this one.
    if (previous && previous !== waiter && !previous.ready) waiter.promise.then(previous.resolve);
    waiter.claimed = true;
    const current = () => this.editorWaiters.get(name) === waiter;
    // A field asked an editor for again and again, none ever ready (a host re-creating it in a loop), cannot be
    // followed either.
    const asked = (this.asked.get(name) ?? 0) + 1;
    this.asked.set(name, asked);
    if (asked >= EDITOR_ASKS) this.editorFailed();
    // The editor asked for now has the whole while to come: the join's wait, taken, starts again (a wait made now
    // started with it).
    if (waiter === previous) this.awaitEditor(name, waiter);
    return {
      getSession: () => this,
      field: name,
      current,
      ready: () => {
        if (!current()) return;
        clearTimeout(waiter.grace);
        this.asked.delete(name);
        waiter.resolve();
      },
      failed: () => {
        if (current()) this.editorFailed();
      },
      // An editor gone: nothing waits for a field gone from the form; one still there awaits its next editor
      // (rebuilt, or of another format), which takes this wait in time.
      release: () => {
        if (!current() || this.stopped || !this.follow(name)) return;
        if (this.fieldGone(name)) this.letGo(name);
        else this.awaitEditor(name, waiter);
      },
    };
  }

  /**
   * The wait for a field's editor, set up as the join or a host first asks for it: its editor has a while to come,
   * the form held inert meanwhile.
   *
   * @param {string} name
   * @returns {EditorWaiter}
   */
  editorWaiter(name) {
    if (!this.editorWaiters.has(name)) {
      // Its resolve and promise are set right below.
      const waiter = /** @type {EditorWaiter} */ ({ ready: false });
      const promise = /** @type {Promise<void>} */ (
        new Promise((done) => {
          waiter.resolve = () => {
            waiter.ready = true;
            done();
            this.unlockControls();
          };
        })
      );
      waiter.promise = promise;
      this.editorWaiters.set(name, waiter);
      this.awaitEditor(name, waiter);
    }
    return /** @type {EditorWaiter} */ (this.editorWaiters.get(name));
  }

  /**
   * Gives a field's editor `nextEditorGrace` to be ready: then nothing waits for a field gone from the form, and the
   * draft, which cannot follow a field still there without an editor, stops.
   *
   * @param {string} name
   * @param {EditorWaiter} waiter
   */
  awaitEditor(name, waiter) {
    clearTimeout(waiter.grace);
    if (this.stopped) return;
    waiter.grace = setTimeout(
      // Replaced, let go or ready, a wait has its time cleared: one that runs out is still the field's.
      () => {
        if (this.fieldGone(name)) this.letGo(name);
        else this.editorFailed();
      },
      this.setting('nextEditorGrace', 10_000)
    );
  }

  /** @param {string} name */
  fieldGone(name) {
    return !this.form.isConnected || !this.form.elements.namedItem(this.formName(name));
  }

  /**
   * Nothing waits for the field's editor any more: its wait is settled for whoever awaits it, and forgotten, so an
   * entry added again under its key awaits its own editor.
   *
   * @param {string} name
   */
  letGo(name) {
    // What an editor of a field gone held has no field to go to.
    this.retiring = this.retiring.filter((retired) => retired.field !== name);
    const waiter = this.editorWaiters.get(name);
    if (!waiter) return;
    clearTimeout(waiter.grace);
    this.asked.delete(name);
    this.editorWaiters.delete(name);
    waiter.resolve();
  }

  // Without every editor the draft cannot be followed; keep the ordinary submission path.
  editorFailed() {
    if (this.stopped) return;
    // Its form is edited and saved as usual from now on, without the save fields a Save of this page added: a Save
    // under way posts it so.
    this.ordinary = true;
    this.forgetSaveFields();
    this.setStatus('unavailable');
    this.stop();
  }

  unlockControls() {
    if (!this.initialized || this.stopped || Array.from(this.editorWaiters.values()).some((waiter) => !waiter.ready))
      return;
    this.releaseControls();
  }

  // A stopped draft awaits no editor: the time it gave each to come runs out on nothing, and a save awaiting them
  // waits no more.
  forgetGraces() {
    for (const waiter of this.editorWaiters.values()) clearTimeout(waiter.grace);
    this.ended();
  }

  releaseControls() {
    for (const element of this.startupControls) element.removeAttribute('inert');
    this.startupControls = [];
  }

  /**
   * Runs what a peer's edit does to the page (a control set, its events dispatched): the field's listeners tell it
   * from the editor's own edits.
   *
   * @param {() => void} work
   */
  withApplying(work) {
    this.applying = true;
    try {
      work();
    } finally {
      this.applying = false;
    }
  }

  /** @param {() => void} remove what undoes a binding of the form, once the session stops */
  addRemover(remove) {
    this.removers.push(remove);
  }

  /**
   * A field no longer on the page (its collection entry removed): its adapter ends, and nothing waits for its editor.
   *
   * @param {string} name
   */
  detachField(name) {
    this.removals.set(name, (this.removals.get(name) ?? 0) + 1);
    for (const other of this.replaced) if (other.field === name) other.adapter.destroy?.();
    this.replaced = this.replaced.filter((other) => other.field !== name);
    this.retiring = this.retiring.filter((retired) => retired.field !== name);
    this.adapters.get(name)?.destroy?.();
    this.adapters.delete(name);
    this.letGo(name);
  }

  /**
   * @param {string} name
   * @param {Adapter} buffer
   */
  register(name, buffer) {
    // Its control changed since its editor was asked for: one that follows nothing.
    if (!this.holds(name)) return () => {};
    const state = this.state.fields[name];
    if (
      Number.isInteger(buffer.version) &&
      state.initialVersion !== undefined &&
      buffer.version !== state.initialVersion
    ) {
      this.incompatible('version', name, `editor ${buffer.version}, draft ${state.initialVersion}`);
      throw new Error('Collaborate editor initialization differs from the stored draft.');
    }
    const removals = this.removals.get(name) ?? 0;
    const prior = this.adapters.get(name);
    // An editor (one that can hold edits) replaced, not gone yet: a field's value control has no going to wait for.
    // A text control rendered again is gone already: this one takes over what it held.
    if (prior && prior !== buffer && prior.held) {
      if (controlAdapters.has(prior)) {
        if (prior.hasPending?.()) this.retiring.push({ field: name, held: prior.held() });
        prior.destroy?.();
      } else this.replaced.push({ field: name, adapter: prior });
    }
    this.adapters.set(name, buffer);
    // What editors of the field gone held unsent (one replaced going after the one that replaced it: two), less what
    // the draft acknowledged since: taken over once the replay is done, each rebased over what the editor applied
    // since it was made (another held taken over before it included). One that cannot be applied stops the draft, and what follows is not taken.
    const helds = this.retiring
      .filter((retired) => retired.field === name)
      .map((retired) => this.remaining(name, retired.held));
    this.retiring = this.retiring.filter((retired) => retired.field !== name);
    try {
      for (const event of this.history.events(name)) buffer.receive(event);
      helds.every((held) => this.takeOver(name, buffer, held));
    } catch (error) {
      this.incompatible('replay', name, messageOf(error));
      throw error;
    }
    // A later editor of the field may have registered since: its adapter stays.
    return () => {
      const current = this.adapters.get(name) === buffer;
      if (current) this.adapters.delete(name);
      this.replaced = this.replaced.filter((other) => other.adapter !== buffer);
      // A field removed meanwhile keeps nothing of it.
      if (removals !== (this.removals.get(name) ?? 0) || !this.holds(name)) return;
      // What its editor typed last and had not sent (a format switched within the 150 ms edits wait): the field's
      // next editor takes it over, or one already there, on the version it was made on.
      const kept = this.unsent(name, buffer);
      if (!kept?.groups.length) return;
      const next = this.adapters.get(name);
      if (next) {
        this.takeOver(name, next, kept);
        return;
      }
      // One replaced whose replacement went first holds it for the field's next editor too.
      this.retiring.push({ field: name, held: kept });
      // Its next editor is awaited, a Save with it: what it held is in no editor meanwhile. None coming in time, the
      // draft stops, and the form, whose field its editor left holding that text, saves the ordinary way.
      const waiter = this.editorWaiters.get(name);
      if (waiter?.ready) {
        clearTimeout(waiter.grace);
        this.editorWaiters.delete(name);
      }
      this.editorWaiter(name);
    };
  }

  /**
   * What an editor holds the draft has not: what it sent that the draft has already (acknowledged while another
   * editor followed the field) is the draft's, the rest follows it.
   *
   * @param {string} name
   * @param {Adapter} buffer
   * @returns {Held | null}
   */
  unsent(name, buffer) {
    const held = buffer.held?.();
    return held ? this.remaining(name, held) : null;
  }

  /**
   * What is held less what the draft acknowledged of it: the rest follows that.
   *
   * @param {string} name
   * @param {Held} held
   * @returns {Held}
   */
  remaining(name, held) {
    return this.history.remaining(name, held);
  }

  /** @param {string} name a field whose editor gone held edits no editor could take over */
  dropped(name) {
    console.warn(`Collaborate: the last edits of ${name}'s editor, gone, could not be taken over and were dropped.`);
  }

  /**
   * Hands over, a failure stopping the draft as incompatible: whether it did not fail.
   *
   * @param {string} name
   * @param {Adapter} buffer
   * @param {Held} held
   */
  takeOver(name, buffer, held) {
    try {
      this.handOver(name, buffer, held);
      return true;
    } catch (error) {
      this.incompatible('replay', name, messageOf(error));
      return false;
    }
  }

  /**
   * Hands what an editor gone held to the field's next editor, rebased over what that one applied since; one on an
   * earlier version than it was made on cannot take it over: it is dropped, and said. One that cannot apply it throws.
   *
   * @param {string} name
   * @param {Adapter} buffer
   * @param {Held} held
   */
  handOver(name, buffer, held) {
    // Made on a version the editor has passed: rebased over the draft's edits since, and its own pending ones.
    const version = /** @type {number} */ (buffer.version);
    if (buffer.hold && version >= held.version) {
      const since = this.history.since(name, held.version, version);
      buffer.hold(held, since);
      return;
    }
    this.dropped(name);
  }

  /**
   * What a field registered later replays: a value replaces the one before it, model operations accumulate.
   *
   * @param {DraftEvent} event
   */
  remember(event) {
    this.history.remember(event);
  }

  // Save stays paused, but the page must remain readable so unsent content can be copied.
  /**
   * @param {string} cause
   * @param {string} field
   * @param {string} detail
   */
  incompatible(cause, field, detail) {
    this.halt('incompatible');
    this.report(cause, field, detail);
  }

  /**
   * Tells the server why this page stopped following the draft as incompatible, once per cause and field: nothing
   * else records a halt the page decides itself, and the bar only asks the editor to reload.
   *
   * @param {string} cause
   * @param {string | null} [field]
   * @param {unknown} [detail]
   * @param {number | null} [status]
   */
  report(cause, field = null, detail = null, status = null) {
    const key = `${cause}:${field}`;
    if (this.reported.has(key)) return;
    this.reported.add(key);
    console.error(`Collaborate: this page stopped following the shared draft (${cause}).`, { field, status, detail });
    const body = {
      grant: wireGrant(this),
      cause,
      field,
      status,
      detail: detail == null ? null : String(detail),
    };
    const url = this.configuration.url.replace('__action__', 'report');
    Promise.resolve()
      .then(() => postJson(this.fetcher, url, this.configuration.csrf, body))
      // A report is best effort: the page has already stopped, and nothing waits on it.
      .catch(() => {});
  }

  /**
   * Stops following the draft: no more requests, stream or timers. The form keeps its collaborative Save guard, and
   * its controls are released: an editor still awaited no longer holds them inert.
   *
   * @param {string} [status]
   * @param {boolean} [release] false for a page about to reload, where whatever is typed meanwhile would be lost
   */
  halt(status, release = true) {
    if (release) this.releaseControls();
    this.stopped = true;
    this.forgetGraces();
    if (status) this.setStatus(status);
    this.disconnect();
    clearInterval(this.poll);
    clearTimeout(this.timer);
    clearTimeout(this.recordTimer);
    this.forgetPosted();
    this.timer = null;
    this.recordTimer = null;
  }

  /** Nothing waits any more to see whether the page a Save posted from is left. */
  forgetPosted() {
    clearTimeout(this.postedTimer ?? undefined);
    this.postedTimer = null;
  }

  /**
   * @param {string} name
   * @param {any} editor the CKEditor instance, its `sourceElement` the textarea
   * @param {(source: string) => void} applySource
   */
  registerMode(name, editor, applySource) {
    const field = editor.sourceElement;
    if (!field) return () => {};
    const radios = Array.from(
      /** @type {NodeListOf<HTMLInputElement>} */ (this.form.querySelectorAll('input[type="radio"]'))
    ).filter((radio) => radio.name === `${field.id}_view`);
    const readOnly = field.readOnly;
    const uploadChanged = () => {
      const pendingUpload = hasPendingUpload(editor.model.document.getRoot());
      field.readOnly = readOnly || pendingUpload;
      for (const radio of radios) {
        if (radio.value === 'markdown') radio.disabled = field.disabled || pendingUpload;
      }
    };
    editor.model.document.on('change:data', uploadChanged);
    uploadChanged();
    let remote = false;
    const adapter = valueAdapter(this, (event, pending) => {
      if (pending) return;
      remote = true;
      try {
        for (const radio of radios) {
          radio.checked = radio.value === event.value;
          if (radio.checked) radio.dispatchEvent(new Event('change'));
        }
      } finally {
        remote = false;
      }
    });
    const modeName = `${name}[__mode__]`;
    if (this.ensureField(modeName)) this.register(modeName, adapter);
    /** @param {Event} event */
    const modeChanged = (event) => {
      if (remote || !(/** @type {HTMLInputElement} */ (event.target).checked)) return;
      adapter.send(/** @type {HTMLInputElement} */ (event.target).value);
    };
    // Parsing the whole document on every keystroke lags a long field: typing settles first. Blur (a mode
    // switch blurs the source) and flush() apply what is still pending.
    /** @type {ReturnType<typeof setTimeout> | null} */
    let sourceTimer = null;
    const settle = () => {
      if (sourceTimer === null) return;
      clearTimeout(sourceTimer);
      sourceTimer = null;
      applySource(field.value);
    };
    const sourceChanged = () => {
      if (
        !this.applying &&
        document.activeElement === field &&
        radios.some((radio) => radio.checked && radio.value === 'markdown')
      ) {
        clearTimeout(/** @type {number | undefined} */ (sourceTimer));
        sourceTimer = setTimeout(settle, 100);
      }
    };
    this.sources.set(name, settle);
    for (const radio of radios) radio.addEventListener('change', modeChanged);
    field.addEventListener('input', sourceChanged);
    field.addEventListener('blur', settle);
    // A later editor of the field may have registered its own since: they stay.
    return () => {
      clearTimeout(/** @type {number | undefined} */ (sourceTimer));
      if (this.sources.get(name) === settle) this.sources.delete(name);
      editor.model.document.off('change:data', uploadChanged);
      if (this.adapters.get(modeName) === adapter) this.adapters.delete(modeName);
      for (const radio of radios) radio.removeEventListener('change', modeChanged);
      field.removeEventListener('input', sourceChanged);
      field.removeEventListener('blur', settle);
    };
  }

  /**
   * Applies a rich field's source typing that still waits for its pause.
   *
   * @param {string} name
   */
  settleSource(name) {
    this.sources.get(name)?.();
  }

  initializeControls() {
    // A row that is no entry yet, or one its host is removing, follows no draft.
    /** @param {Element} element */
    const outside = (element) => element.closest('[data-collaborate-pending], [data-collaborate-removed]');
    for (const control of /** @type {Iterable<HTMLInputElement>} */ (this.form.elements)) {
      if (control.name && !outside(control) && !this.state.fields[this.fieldKey(control.name)])
        this.ensureField(this.fieldKey(control.name));
    }
    for (const [name, state] of Object.entries(this.state.fields)) {
      const control = this.form.elements.namedItem(this.formName(name));
      const element = control instanceof RadioNodeList ? control[0] : control;
      if (!element || !['text', 'value'].includes(state.type) || this.followsControl(element) || outside(element))
        continue;
      if (!this.follow(name)) continue;
      // The first of two a host shows at once, as it puts one in the place of the other.
      if (state.type === 'text') {
        initializeText(this, /** @type {HTMLInputElement | HTMLTextAreaElement} */ (element), name, state);
      } else {
        initializeValue(
          this,
          /** @type {RadioNodeList | import('./fields.js').SingleControl} */ (control),
          name,
          state
        );
      }
      this.bound.set(element, { name, adapter: this.adapters.get(name) });
    }
  }

  /**
   * Whether a control feeds its field: one taken out of the page, and put back once another took its place (or its
   * entry was removed), feeds nothing any more.
   *
   * @param {Element} element
   */
  followsControl(element) {
    const bound = this.bound.get(element);
    return bound !== undefined && this.adapters.get(bound.name) === bound.adapter;
  }

  /**
   * @param {string} name
   * @returns {DraftField | null}
   */
  ensureField(name) {
    if (this.state.fields[name]) return this.state.fields[name];
    const definition = this.definition(name);
    if (definition) {
      const state = { ...definition, value: definition.initial, saved: definition.initial, version: null };
      this.state.fields[name] = state;
      return state;
    }
    return null;
  }

  /**
   * @param {string} name
   * @param {Record<string, any>} [schema]
   */
  definition(name, schema = this.schema) {
    for (const [pattern, definition, expression] of matcher(schema).definitions) {
      if (expression.test(name)) {
        return {
          ...definition,
          ...(definition.formName ? { formName: name.slice(pattern.length - definition.formName.length) } : {}),
        };
      }
    }
    return null;
  }

  /**
   * @param {DraftConfiguration} configuration
   * @param {boolean} [pull]
   */
  async refreshConfiguration(configuration, pull = true) {
    const before = grantScope(this.configuration.grant);
    const after = grantScope(configuration.grant);
    if (before.id !== after.id || before.userId !== after.userId || before.rolesHash !== after.rolesHash) {
      this.halt('denied');
      return;
    }
    for (const [name, state] of Object.entries(this.state.fields)) {
      const definition = this.definition(name, after.fields);
      if (state.schema && definition?.schema && state.schema !== definition.schema) {
        this.halt('incompatible');
        this.report('schema', name, `${state.schema} → ${definition.schema}`);
        return;
      }
      // The record now holds this field as another one, which the control's content is not (Drupal: a text saved in
      // another format), or a new value of one this page kept to itself: saving the page would put its own back.
      const form = this.formName(name);
      const control = this.control(form);
      const keys = keysIn(after.fields, form);
      const key = keys.includes(name) ? name : keys[0];
      const left = this.left.get(name);
      if (
        control &&
        ((key !== name && this.fieldKey(form) === name && bridge().kept(control, key, form)) ||
          (left !== undefined && left !== JSON.stringify(definition?.initial)))
      ) {
        this.halt('incompatible');
        this.report('schema', name, `${name} → ${key}`);
        return;
      }
    }
    this.configuration = configuration;
    this.schema = after.fields;
    for (const [name, adapter] of this.adapters) if (adapter.reshow && this.holds(name)) adapter.reshow();
    // The conflicts compare the draft with this grant's record: the next replay reads them again.
    this.stamp = null;
    if (!pull) return;
    // A replay already running answers for the previous grant: read again once it is done.
    await this.pulling?.catch(() => {});
    await this.pull();
  }

  /** @param {string} grant */
  renewGrant(grant) {
    return renewGrant(this, grant);
  }

  refreshRecord(pull = true) {
    return refreshRecord(this, pull);
  }

  /**
   * @param {string} name
   * @returns {string}
   */
  formName(name) {
    return this.state.fields[name]?.formName || name;
  }

  /**
   * @param {string} name
   * @returns {string}
   */
  fieldKey(name) {
    const keys = keysIn(this.schema, name);
    if (keys.length === 1) return keys[0];
    // The one the draft has, else the one its control shows.
    const control = this.control(name);
    return (
      keys.find((key) => this.state?.fields[key]) ??
      keys.find((key) => control && !bridge().kept(control, key, name)) ??
      keys[0]
    );
  }

  schedule(delay = 150) {
    if (this.stopped || this.suspended || this.posted || this.timer) return;
    this.timer = setTimeout(() => {
      this.timer = null;
      this.flush().catch((error) => {
        if (this.stopped || this.suspended) return;
        // The server refused this batch: sending it again would be refused again.
        if (error?.status >= 400 && error.status < 500 && ![409, 429].includes(error.status)) {
          this.halt('incompatible');
          this.report('refused', error.field ?? null, error.message, error.status);
          return;
        }
        // A save holds the draft: the server answers at once, and the edits wait here a moment.
        const busy = [429, 503].includes(error?.status);
        if (!busy) this.setStatus(error?.status === 409 ? 'changed' : 'offline');
        this.schedule(busy ? 1000 : this.retryDelay());
      });
    }, delay);
  }

  /**
   * How long to wait after a failure: 150 ms, twice as long after each other one in a row, up to the time between two
   * replays without the hub. Somewhere in the upper half of it, so that the pages a server failed together do not
   * all come back together.
   */
  retryDelay() {
    const delay = Math.min(150 * 2 ** this.failures++, this.setting('replayDisconnected', 5000));
    return delay * (0.5 + Math.random() / 2);
  }

  /** The record was saved outside this draft: compare the form with it again, once a second at most. */
  recordChanged() {
    if (this.configuration.isNew || this.stopped || this.suspended || this.recordTimer) return;
    this.recordTimer = setTimeout(async () => {
      this.recordTimer = null;
      try {
        await this.refreshRecord();
      } catch (error) {
        // A busy server read nothing: compare again a second later. Otherwise Save refreshes the record again before it submits.
        const status = statusOf(error);
        if (status === 429 || status === 503) this.recordChanged();
      }
    }, 1000);
  }

  /** Whether the page holds what its draft is not given: a field it keeps, a value its grant does not name. */
  local() {
    return this.left.size > 0 || Array.from(this.adapters.values()).some((adapter) => adapter.withheld?.());
  }

  /**
   * The fields whose draft holds a choice this page's user is not offered, and did not choose over: unsaved, or made
   * since the page opened. One the record held then is the form's, as the server built it.
   */
  overtaken() {
    return Array.from(this.adapters.keys()).filter((name) => {
      const { version = null, savedVersion = null } = this.state.fields[name];
      return (
        this.adapters.get(name)?.skipped?.() &&
        ((this.history.events(name).at(-1)?.revision ?? 0) > this.joined || version !== savedVersion)
      );
    });
  }

  /** Whether this page shows exactly the saved draft: nothing unsaved, nothing unsent. */
  clean() {
    return this.revision === this.state.savedRevision && this.sent();
  }

  /**
   * Whether an editor replaced, not gone yet, holds edits the draft has not.
   *
   * @param {string} [name] the field's only
   */
  owing(name) {
    return this.replaced.some(
      (other) =>
        (name === undefined || other.field === name) &&
        other.adapter.hasPending?.() &&
        Boolean(this.unsent(other.field, other.adapter)?.groups.length)
    );
  }

  /** Every edit made on this page reached the journal: none of a field it keeps to itself does. */
  sent() {
    return (
      !this.local() &&
      !this.retiring.length &&
      !this.owing() &&
      Array.from(this.adapters.values()).every((adapter) =>
        adapter.hasPending ? !adapter.hasPending() : !adapter.next()
      )
    );
  }

  // EasyAdmin's DirtyForm prompts for any form edited since it loaded, a peer's edits included; the draft or
  // the editor's explicit choice holds what this reload keeps, and a page left halted would be stuck.
  // `notice` says, once the page is back, why it reloaded.
  /** @param {{ key: string, name?: string } | null} [notice] */
  rejoin(notice = null) {
    if (notice) {
      try {
        sessionStorage.setItem(this.noticeKey(), JSON.stringify({ ...notice, at: Date.now() }));
      } catch {
        // Without storage the page reloads without saying why.
      }
    }
    window.onbeforeunload = null;
    // Stopped meanwhile, its requests aborted, and said: a page that stays (its own prompt answered by staying)
    // tells its user to reload it, nothing of the draft it left saying otherwise. Its form, no longer the draft's,
    // saves the ordinary way should its user choose to, without the save fields of the draft it left.
    // Controls kept inert as it reloads (an editor still awaited) stay so: nothing typed there would be kept.
    this.stop(false);
    this.forgetSaveFields();
    this.setStatus('reloading');
    location.reload();
  }

  noticeKey() {
    return `collaborate-notice:${grantScope(this.configuration.grant).id}`;
  }

  /** The reason the previous load of this page gave for reloading it, shown once. */
  showNotice() {
    let notice = null;
    try {
      notice = JSON.parse(sessionStorage.getItem(this.noticeKey()) || 'null');
      sessionStorage.removeItem(this.noticeKey());
    } catch {
      return;
    }
    // Said by the reload it announced: a page that stayed instead, opened again later, says nothing stale.
    if (typeof notice?.at === 'number' && Date.now() - notice.at > NOTICE_AGE) return;
    const navigation = /** @type {PerformanceNavigationTiming | undefined} */ (
      performance.getEntriesByType?.('navigation')[0]
    );
    if (navigation && navigation.type !== 'reload') return;
    if (typeof notice?.key === 'string' && this.configuration.messages[notice.key])
      this.bar.notice(this.message(notice.key, typeof notice.name === 'string' ? notice.name : null));
  }

  async pull() {
    if (this.composing) return;
    if (this.pulling) return this.pulling;
    this.pulling = (async () => {
      // A notice that arrives while a replay is under way may announce a write that replay read before.
      do {
        this.stale = false;
        this.awaited = 0;
        await this.replay();
      } while (this.stale && this.awaited > this.revision && !this.stopped && !this.suspended && !this.composing);
    })();
    try {
      await this.pulling;
    } catch (error) {
      // A notice heard during the failed replay still needs one.
      if (this.stale) this.schedule();
      throw error;
    } finally {
      this.pulling = null;
    }
  }

  /**
   * The draft no longer holds what this page shows: compacted, purged, or a field of it discarded.
   * `discard` is the Discard event that reset a field, naming who discarded it; `rebased` says a compaction
   * replaced this page's generation.
   *
   * @param {any} [discard]
   * @param {boolean} [rebased]
   */
  superseded(discard = null, rebased = false) {
    const name = this.peerName(discard);
    // A draft that had nothing unsaved holds what this page shows. A compaction keeps only saved content, so
    // a page that sent every edit loses none by reloading, even one that has not heard of the save yet.
    if (rebased ? this.sent() : this.clean()) {
      // Stopped here, whatever rejoining does next.
      this.halt('connecting', false);
      this.rejoin(name ? { key: 'noticeDiscarded', name } : null);
      throw new Error('Collaborate draft was rebased; rejoining.');
    }
    this.halt('discarded');
    if (name) this.setStatus('discarded', name);
    throw new Error('Collaborate draft was discarded; local content is retained.');
  }

  async replay() {
    // The digest names the field states already held, and the stamp the draft row last read: an unchanged
    // draft sends no field state, and one nobody wrote to answers from its row alone.
    const configuration = this.configuration;
    let state;
    try {
      state = await this.request('replay', { since: this.revision, digest: this.digest, stamp: this.stamp });
    } catch (error) {
      // Replay answers 409 for a missing draft only: the purge deleted it while this page stayed open.
      if (statusOf(error) === 409) this.superseded();
      throw error;
    }
    this.pulled = Date.now();
    if (this.composing) return;
    if (state.unchanged) {
      // Nobody wrote to the draft since, but the answer proves the connection is back.
      if (['offline', 'changed'].includes(/** @type {string} */ (this.form.dataset.collaborateState))) {
        this.settled();
        if (this.configuration === configuration)
          this.renderConflicts(/** @type {Record<string, unknown>} */ (this.conflicts));
      }
      return;
    }
    if (state.generation !== this.generation) this.superseded(null, state.rebasedFrom.includes(this.generation));
    if (state.revision < this.revision) return;
    for (const [name, field] of Object.entries(state.fields)) {
      const definition = this.definition(name);
      if (field.schema && definition?.schema && field.schema !== definition.schema) {
        this.halt('incompatible');
        this.report('schema', name, `${definition.schema} → ${field.schema}`);
        throw new Error('Collaborate schema changed.');
      }
      this.state.fields[name] = { ...this.state.fields[name], ...field };
    }
    for (const event of state.events) {
      if (event.revision <= this.revision) continue;
      // The server names a Discard only to the pages showing a field it reset.
      if (event.kind === 'discard') this.superseded(event);
      try {
        if (this.holds(event.field)) this.adapters.get(event.field)?.receive(event);
      } catch (error) {
        this.halt('incompatible');
        this.report('replay', event.field, messageOf(error));
        throw error;
      }
      this.remember(event);
    }
    this.revision = state.revision;
    this.digest = state.digest;
    // Conflicts read with a grant replaced meanwhile compare the previous record: keep reading them.
    const current = this.configuration === configuration;
    this.stamp = current ? state.stamp : null;
    this.state.savedRevision = state.savedRevision;
    this.state.savedBy = state.savedBy;
    if (Object.keys(state.fields).length) this.scanCollections?.();
    // An entry the page cannot show stopped the draft.
    if (this.stopped) throw new Error('Collaborate session stopped.');
    if (state.recordId && this.configuration.isNew && !this.submitting) {
      this.recordCreated(state.recordId);
      throw new Error('Collaborate record created.');
    }
    this.settled();
    if (current) this.renderConflicts(state.conflicts || {});
  }

  /** @param {Record<string, unknown>} conflicts */
  renderConflicts(conflicts) {
    // Of these the draft tells no conflict: the form is what would undo them, until its user picks.
    const undone = this.undoing.length ? this.overtaken().filter((name) => this.undoing.includes(name)) : [];
    const saved = undone.map((name) => [name, this.state.fields[name].saved]);
    renderConflicts(this, { ...Object.fromEntries(saved), ...conflicts });
  }

  /**
   * Asks before an action that every editor of the record sees: `kind` names its messages.
   *
   * @param {string} kind
   */
  confirm(kind) {
    const messages = this.configuration.messages;
    return confirmAction({
      title: messages[`${kind}Title`],
      body: messages[`${kind}Body`],
      confirm: messages[`${kind}Accept`],
      cancel: messages.cancel,
    });
  }

  /** @param {boolean} keep */
  async reconcile(keep) {
    if (!keep && !(await this.confirm('confirmSaved'))) return;
    this.bar.setBusy(true);
    try {
      if (keep) {
        // A field without draft edits has nothing to keep: it takes the saved record value,
        // as an ordinary edit, so peers converge and Save does not revert the external change.
        const overtaken = this.overtaken();
        let refused = overtaken.some((name) => name in /** @type {object} */ (this.conflicts));
        for (const [name, value] of Object.entries(/** @type {Record<string, unknown>} */ (this.conflicts))) {
          const state = this.state.fields[name];
          const adapter = this.adapters.get(name);
          const held = this.retiring.some((retired) => retired.field === name) || this.owing(name);
          if (
            state &&
            state.version === (state.savedVersion ?? null) &&
            !adapter?.next() &&
            !adapter?.withheld?.() &&
            !held &&
            this.holds(name)
          )
            refused = adapter?.adopt?.(value) === false || refused;
        }
        // A saved value its user is not offered: kept, the draft's would undo it. The draft's own, the form would. The
        // conflict stays until they pick one.
        if (refused) {
          this.setStatus('conflict');
          return;
        }
      }
      if (!this.stopped) await this.flush();
      await this.request('reconcile', { generation: this.generation, revision: this.revision, keep });
      if (keep) await this.pull();
      else this.rejoin({ key: 'noticeUsedSaved' });
    } catch (error) {
      this.failed(error);
    } finally {
      this.bar.setBusy(false);
    }
  }

  async flush() {
    if (this.stopped) throw new Error('Collaborate session stopped.');
    if (this.suspended) throw new DOMException('Collaborate session suspended.', 'AbortError');
    if (this.running) return this.running;
    this.running = (async () => {
      await this.ready;
      // Every editor awaited has its own time to come, past which, or past a few times asked for again without
      // coming, the draft stops: a save waits that long.
      const editors = () =>
        Promise.race([Promise.all(Array.from(this.editorWaiters.values(), (waiter) => waiter.promise)), this.stopping]);
      await editors();
      await this.pull();
      for (const settle of this.sources.values()) settle();
      /** @type {number | undefined} */
      let deadline;
      for (;;) {
        // A flush already under way when the form was posted sends nothing more.
        if (this.composing || this.posted) return;
        if (this.stopped) throw new Error('Collaborate session stopped.');
        // An editor awaited meanwhile (one gone with edits it held, a format switched) is waited for too: what it
        // takes over is sent before the flush ends. A draft stopping ends the wait, and the flush, throwing.
        if (Array.from(this.editorWaiters.values()).some((waiter) => !waiter.ready)) {
          await editors();
          continue;
        }
        let outgoing;
        for (const [field, adapter] of Array.from(this.adapters)) {
          // Kept to the page, or about to be: a change its host still asks about may be cancelled, and sends nothing.
          if (this.left.has(field) || this.keeps(field)) continue;
          const batch = adapter.next();
          if (batch) {
            // `seen` names the revision this edit was made on: one made before a Discard reset its field is refused.
            outgoing = { kind: 'operations', ...batch, field, generation: this.generation, seen: this.revision };
            break;
          }
        }
        if (!outgoing) {
          // Everything else sent: a replaced editor holding edits it has not sent (a host building the next before
          // destroying it) is waited for to go, its edits handed over and sent, as long as an editor is; then the
          // Save goes on without them. Its going, a field removed or an acknowledgement (read on each look) ends the
          // wait.
          deadline ??= Date.now() + this.setting('nextEditorGrace', 10_000);
          const left = deadline - Date.now();
          if (!this.owing() || left <= 0) return;
          await Promise.race([new Promise((later) => setTimeout(later, Math.min(left, 250))), this.stopping]);
          await this.pull();
          continue;
        }
        this.setStatus('pending');
        let conflict = null;
        try {
          await this.request('append', outgoing);
        } catch (error) {
          // A refusal names its field to the report it may end in.
          if (error instanceof HttpError) error.field = outgoing.field;
          if (statusOf(error) !== 409) throw error;
          conflict = error;
          // A replay under way may have read the draft before what this batch conflicts with: one asked from here
          // on tells.
          await this.pulling;
        }
        await this.pull();
        // Refused on what this page has read, with nothing newer to rebase it on: sent again at once, it would be
        // refused again, without end.
        if (conflict && !this.composing && this.revision === outgoing.seen) throw conflict;
      }
    })();
    try {
      await this.running;
      this.failures = 0;
    } finally {
      this.running = null;
    }
  }

  /** Follows the draft's topic on the page's one hub stream; without it, the page replays every 5 s (`replayDisconnected`). */
  connect() {
    if (this.stopped || this.suspended || this.leaveHub || !this.hub) return;
    this.leaveHub = this.hub.join({
      channel: 'draft',
      draft: grantScope(this.configuration.grant).id,
      grant: (full) => wireGrant(this, full),
      receive: (_message, event) => this.received(event),
      opened: () => {
        this.live = true;
        this.schedule();
      },
      closed: () => {
        this.live = false;
        if (!this.stopped && !this.suspended) this.setStatus('offline');
      },
      denied: () => {
        this.live = false;
        this.leaveHub = null;
      },
    });
  }

  disconnect() {
    this.live = false;
    this.leaveHub?.();
    this.leaveHub = null;
  }

  /** @param {{ kind: string, generation?: number, revision?: number }} event a notice the hub delivered */
  received(event) {
    if (event.kind === 'record') {
      this.recordChanged();
      return;
    }
    // An append of this generation names its revision: one this page has read, its own echo included,
    // needs no replay. Any other notice may change anything.
    const revision =
      event.kind === 'append' && event.generation === this.generation && Number.isInteger(event.revision)
        ? /** @type {number} */ (event.revision)
        : Infinity;
    if (revision <= this.revision) return;
    this.stale = true;
    this.awaited = Math.max(this.awaited, revision);
    // A replay under way reads again once done, unless it reached that revision.
    if (!this.pulling) this.schedule();
  }

  /**
   * The submit button the bar's Save stands for: one the host marks `data-collaborate-submitter`, else the first
   * the bridge names by its value (EasyAdmin's `saveAndContinue`, which keeps the editor on the record, then its
   * `saveAndReturn`: never "save and add another", which would open an empty form), else the form's first.
   * Buttons outside the form that name it (`form="…"`, as EasyAdmin's page actions do) count.
   */
  submitter() {
    const buttons = /** @type {HTMLButtonElement[]} */ (Array.from(this.form.elements)).filter(
      (control) => control.type === 'submit' && !control.disabled
    );
    return (
      buttons.find((button) => button.hasAttribute('data-collaborate-submitter')) ??
      bridge()
        .submitters.map((value) => buttons.find((button) => button.value === value))
        .find(Boolean) ??
      buttons[0] ??
      null
    );
  }

  /** The bar's Save submits the form as its own button would, through the same draft-aware submit handler. */
  saveFromBar() {
    this.post(this.submitter());
  }

  async discardDraft() {
    if (!(await this.confirm('confirmDiscard'))) return;
    this.bar.setBusy(true);
    try {
      if (!this.stopped) await this.flush();
      await this.request('discard', { generation: this.generation, revision: this.revision });
      this.rejoin({ key: 'noticeDiscardedOwn' });
    } catch (error) {
      this.failed(error);
    } finally {
      this.bar.setBusy(false);
    }
  }

  /** @param {string | number} id */
  recordCreated(id) {
    this.halt('created');
    const name = this.peerName(this.state.savedBy);
    if (name) this.setStatus('created', name);
    this.bar.openRecord(this.configuration.editUrl.replace('__record__', encodeURIComponent(id)));
  }

  startTimers() {
    if (this.stopped || this.suspended) return;
    this.poll = setInterval(
      () => {
        // A host that replaced its content took the form away: the session goes with it, its timers,
        // listeners and hub membership included.
        if (!this.form.isConnected) {
          this.stop();
          // Put back, the form starts a session of its own. A session stopped for any other reason (a Join
          // refused, say) keeps its form: each field asking for it must not try again.
          if (sessions.get(this.form) === this) sessions.delete(this.form);
          return;
        }
        // The hub announces every change. While it is connected, a pull every 30 s only covers a lost publication.
        if (!this.live || !(Date.now() - this.pulled < this.setting('replayConnected', 30_000))) this.schedule();
      },
      this.setting('replayDisconnected', 5000)
    );
  }

  suspend() {
    this.suspended = true;
    // A page frozen (the back/forward cache) gives its editors their time again once it is back.
    for (const waiter of this.editorWaiters.values()) clearTimeout(waiter.grace);
    // Join must finish building adapters even if navigation freezes startup.
    if (this.initialized || this.stopped) this.abort.abort();
    this.disconnect();
    clearInterval(this.poll);
    clearTimeout(this.timer);
    clearTimeout(this.recordTimer);
    this.forgetPosted();
    this.timer = null;
    this.recordTimer = null;
  }

  resume() {
    if (!this.suspended || this.stopped) return;
    // Its editors have their time again from now, a resume waiting on another included: a save they hold settles
    // before the page goes on.
    for (const [name, waiter] of this.editorWaiters) if (!waiter.ready) this.awaitEditor(name, waiter);
    if (this.resuming) return this.resuming.then(() => this.resume());
    this.resuming = (async () => {
      // Aborted requests must settle before replacing their shared transport.
      await Promise.allSettled([this.ready, this.running, this.pulling]);
      if (this.stopped) return;
      await this.ready;
      this.abort = new AbortController();
      this.suspended = false;
      // Back from the page a Save left: edits made since then are sent again.
      this.posted = false;
      this.startTimers();
      try {
        await this.refreshRecord();
        await this.flush();
      } finally {
        // With the grant just renewed when it could be, and whatever failed: the page follows the draft again.
        this.connect();
      }
    })()
      .catch((error) => this.failed(error))
      .finally(() => {
        this.resuming = null;
      });
    return this.resuming;
  }

  /** @param {boolean} [release] whether the startup controls are released (not as the page reloads) */
  stop(release = true) {
    if (release) this.releaseControls();
    this.stopped = true;
    this.forgetGraces();
    this.suspend();
    this.form.removeEventListener('submit', /** @type {(event: SubmitEvent) => Promise<void>} */ (this.onSubmit), true);
    this.form.removeEventListener('submit', this.earlySubmit, true);
    this.form.removeEventListener('compositionstart', this.compositionStart);
    this.form.removeEventListener('compositionend', this.compositionEnd);
    window.removeEventListener('pagehide', this.unload);
    window.removeEventListener('pageshow', this.restore);
    for (const remove of this.removers) remove();
  }
}

/**
 * @param {{ form: HTMLFormElement | null }} field a control of the form
 * @returns {DraftSession | null | undefined}
 */
export function sessionFor(field) {
  const form = field.form;
  if (!form?.dataset.collaborate) return null;
  if (!sessions.has(form)) sessions.set(form, new DraftSession(form, JSON.parse(form.dataset.collaborate)));
  return sessions.get(form);
}

export function initializeCollaboration() {
  for (const form of document.querySelectorAll('form[data-collaborate]')) {
    const controls = /** @type {HTMLInputElement[]} */ (Array.from(/** @type {HTMLFormElement} */ (form).elements));
    const field = controls.find((element) => element.name && element.type !== 'hidden');
    if (field) sessionFor(field)?.ready.catch(() => {});
  }
}

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initializeCollaboration);
else initializeCollaboration();
