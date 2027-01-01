// @ts-check

import { SourceAdapter } from './source-adapter.js';

/**
 * A host's endpoints for one headless session ({@link https://janalis.github.io/collaborate/guide/headless}):
 * `replay` sends `{since, digest, fields: false}` (the session follows the events, and needs no snapshot),
 * `append` sends `{event}`. Each resolves the JSON the host answers, or null for a 409 conflict: an append's waits
 * for the next replay, a replay's stops the session. An HTTP failure rejects with an error whose `status` names it.
 *
 * @typedef {(action: 'replay' | 'append', payload: Record<string, unknown>) => Promise<any>} HeadlessRequest
 */

/**
 * @typedef {object} HeadlessOptions
 * @property {{ generation: number, revision: number, digest: string, fields: Record<string, { initial: string, sourceEvents?: import('./source-adapter.js').SourceEvent[] }> }} state
 *     the journal state the host's open() returned
 * @property {HeadlessRequest} request
 * @property {number} [interval] milliseconds between replays while nothing wakes the session (1000)
 * @property {string} [field] the journal field ('source')
 * @property {(apply: () => void) => void} [remote] runs the reception of peers' edits: a host keeps its selection
 *     across it, by tracking it before `apply()` and putting it back after
 * @property {(status: 'saving' | 'saved' | 'offline' | 'stopped', error?: Error) => void} [onStatus]
 */

/**
 * One serialized loop between a {@link SourceAdapter} and the host: it replays what peers stored, then sends the
 * next batch of local edits. Local edits wake it at once, and so may a hub notice ({@link HeadlessSession#wake});
 * otherwise it replays every `interval`. A new journal generation, or a refused grant, stops it: the host reopens.
 */
export class HeadlessSession {
  /** @param {HeadlessOptions} options */
  constructor({ state, request, interval = 1000, field = 'source', remote = (apply) => apply(), onStatus = () => {} }) {
    const snapshot = state.fields[field];
    this.request = request;
    this.interval = interval;
    this.field = field;
    this.remote = remote;
    this.onStatus = onStatus;
    this.generation = state.generation;
    this.revision = state.revision;
    this.digest = state.digest;
    this.adapter = new SourceAdapter({ initial: snapshot.initial, events: snapshot.sourceEvents ?? [] }, () =>
      this.wake()
    );
    this.stopped = false;
    this.paused = false;
    this.running = false;
    this.again = false;
    /** @type {ReturnType<typeof setTimeout> | undefined} */
    this.timer = undefined;
    this.wake();
  }

  /** Replays and sends on the next task: after a local edit, or a hub notice that the journal changed. */
  wake() {
    if (this.stopped) return;
    if (this.running) {
      this.again = true;
      return;
    }
    clearTimeout(this.timer);
    this.timer = setTimeout(() => this.#run(), 0);
  }

  /** Holds the loop, during an input method's composition: what it replays would move the text being composed. */
  pause() {
    this.paused = true;
  }

  resume() {
    this.paused = false;
    this.wake();
  }

  destroy() {
    this.stopped = true;
    clearTimeout(this.timer);
    this.adapter.destroy();
  }

  async #run() {
    this.running = true;
    this.again = false;
    let progressed = false;
    try {
      if (!this.paused) {
        progressed = await this.#step();
        if (this.stopped) return;
        this.onStatus(this.adapter.hasPending() ? 'saving' : 'saved');
      }
    } catch (error) {
      // A session destroyed while a request was out reports nothing more.
      if (this.stopped) return;
      const failure = error instanceof Error ? error : new Error(String(error));
      if (fatal(failure)) this.#stop(failure);
      else this.onStatus('offline', failure);
    } finally {
      this.running = false;
    }
    if (this.stopped) return;
    // A stored batch with more to send goes on at once; a conflict or a failure waits for the next replay.
    if (this.again || (progressed && this.adapter.hasPending())) this.wake();
    else this.timer = setTimeout(() => this.#run(), this.interval);
  }

  /** @returns {Promise<boolean>} whether the host stored a batch */
  async #step() {
    const state = await this.request('replay', { since: this.revision, digest: this.digest, fields: false });
    // Paused meanwhile: what it brings is replayed again once resumed.
    if (this.stopped || this.paused) return false;
    if (!state || state.generation !== this.generation) throw new GenerationChanged();
    this.remote(() => {
      for (const event of state.events) this.#receive(event);
    });
    this.digest = state.digest;
    const batch = this.adapter.next();
    if (!batch) return false;
    const event = await this.request('append', {
      event: { kind: 'operations', field: this.field, generation: this.generation, seen: this.revision, ...batch },
    });
    if (this.stopped || !event) return false;
    this.remote(() => this.#receive(event));
    return true;
  }

  /** @param {{ revision: number, field: string, kind: string, version: number, operations: import('./source-adapter.js').SourceEvent[], fields?: string[], id: string }} event */
  #receive(event) {
    if (event.revision <= this.revision) return;
    // A Discard started the field over: its history no longer follows on from the adapter's.
    if (event.kind === 'discard' && event.fields?.includes(this.field)) throw new GenerationChanged();
    if (event.field === this.field && event.kind === 'operations') {
      try {
        this.adapter.receive(event);
      } catch (error) {
        // A batch the adapter cannot take (a gap) is never replayed again past its revision: reopen.
        throw new OutOfStep(error);
      }
    }
    this.revision = event.revision;
  }

  /** @param {Error} error */
  #stop(error) {
    this.destroy();
    this.onStatus('stopped', error);
  }
}

/**
 * Whether a failure is the session's end: a refused or expired grant, a history that no longer follows on, or a
 * request the host refused as it stands (a 4xx other than a timeout, a conflict or a rate limit), which sending
 * it again would not change.
 *
 * @param {Error} failure
 */
function fatal(failure) {
  if (failure instanceof GenerationChanged || failure instanceof OutOfStep) return true;
  const status = /** @type {{ status?: unknown }} */ (failure).status;
  return typeof status === 'number' && status >= 400 && status < 500 && ![408, 409, 429].includes(status);
}

/** The adapter could not take a replayed batch: the session's history no longer follows the journal's. */
export class OutOfStep extends Error {
  /** @param {unknown} cause */
  constructor(cause) {
    super('Collaborate headless session is out of step with its journal: reopen it.', { cause });
    this.name = 'OutOfStep';
  }
}

/** The journal or the field started over (a compaction, a Discard): the session's history no longer follows on. */
export class GenerationChanged extends Error {
  constructor() {
    super('Collaborate headless session changed generation: reopen it.');
    this.name = 'GenerationChanged';
  }
}
