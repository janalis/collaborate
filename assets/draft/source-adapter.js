// @ts-check

/** @typedef {{run: string, offset: number}} Anchor */
/** @typedef {{id: string, after: Anchor|null, text: string}} SourceInsert */
/** @typedef {{run: string, start: number, end: number}} SourceDelete */
/** @typedef {{__className: 'SourceTransaction', id: string, clock: number, inserts: SourceInsert[], deletes: SourceDelete[], actor?: number, baseVersion?: number}} Transaction */
/** @typedef {{__className: 'SourceToggle', id: string, clock: number, target: string, active: boolean, actor?: number, baseVersion?: number}} Toggle */
/** @typedef {Transaction|Toggle} SourceEvent */
/** @typedef {{initial: string, events: SourceEvent[]}} Snapshot */
/** @typedef {{id:string, text:string, transaction:string|null, clock:number}} Run */
/** @typedef {{run:string, start:number, end:number, text:string, visible:boolean}} Span */
/** @typedef {{text:string, spans:Span[], bytes:number, runs:number}} Projection */

/** The largest source, in UTF-8 bytes, as the server's `DraftSource::MAX_BYTES`. */
export const MAX_SOURCE_BYTES = 2_097_152;
/** The most runs a source holds, the implicit initial run included, as the server's `DraftSource::MAX_RUNS`. */
export const MAX_SOURCE_RUNS = 10_000;
const encoder = new TextEncoder();
/** @param {string} text */
const utf8 = (text) => encoder.encode(text).length;

/**
 * Source sessions retain insertion and deletion provenance, so undo cannot erase unseen peer text
 * or resurrect a peer's overlapping deletion. The journal orders events; run identities survive it.
 */
export class SourceAdapter {
  /** @param {string|Snapshot} [source] @param {()=>void} [schedule] */
  constructor(source = '', schedule = () => {}) {
    this.initial = typeof source === 'string' ? source : source.initial;
    if (!this.initial.isWellFormed() || utf8(this.initial) > MAX_SOURCE_BYTES)
      throw new RangeError('Invalid Collaborate initial source.');
    /** @type {SourceEvent[]} */
    this.events = typeof source === 'string' ? [] : [...source.events];
    /** @type {Set<string>} the ids of `events` */
    this.known = new Set(this.events.map((event) => event.id));
    /** @type {SourceEvent[]} */
    this.pending = [];
    /** @type {WeakMap<SourceEvent, number>} encoded bytes of a pending event, without its baseVersion */
    this.sizes = new WeakMap();
    this.schedule = schedule;
    this.version = this.events.length;
    this.revision = 0;
    this.clock = this.events.reduce((clock, event) => Math.max(clock, event.clock), 0);
    this.disposed = false;
    /** @type {Projection|null} */
    this.projection = null;
    /** @type {Set<(source: SourceAdapter)=>void>} */
    this.listeners = new Set();
    /** @type {Set<ReturnType<SourceAdapter['track']>>} */
    this.ranges = new Set();
    /** @type {string[]} */
    this.undoStack = [];
    /** @type {string[]} */
    this.redoStack = [];
  }

  get value() {
    return this.layout().text;
  }
  get canUndo() {
    return this.undoStack.length > 0;
  }
  get canRedo() {
    return this.redoStack.length > 0;
  }
  hasPending() {
    return this.pending.length > 0;
  }
  snapshot() {
    return { initial: this.initial, events: [...this.events] };
  }

  /** @param {(source:SourceAdapter)=>void} listener */
  subscribe(listener) {
    this.assertActive();
    this.listeners.add(listener);
    return () => this.listeners.delete(listener);
  }

  /** @param {boolean} schedule */
  changed(schedule) {
    this.revision++;
    const errors = [];
    for (const listener of [...this.listeners]) {
      try {
        listener(this);
      } catch (error) {
        errors.push(error);
      }
    }
    if (schedule) {
      try {
        this.schedule();
      } catch (error) {
        errors.push(error);
      }
    }
    if (errors.length) throw errors[0];
  }
  assertActive() {
    if (this.disposed) throw new Error('Collaborate source adapter disposed.');
  }

  /** @param {SourceEvent} event */
  enqueue(event) {
    const previous = this.projection;
    this.projection = this.advance(previous, event);
    this.pending.push(event);
    try {
      if (this.layout().bytes > MAX_SOURCE_BYTES)
        throw new RangeError(`Collaborate source exceeds ${MAX_SOURCE_BYTES / 1_048_576} MiB.`);
    } catch (error) {
      this.pending.pop();
      this.projection = previous;
      throw error;
    }
    this.clock = event.clock;
  }

  /**
   * The projection once `event` joins it, without laying out the history again: a transaction newer than every
   * known event comes first among its siblings, right after its anchor. Null when only {@link layout} can tell.
   *
   * @param {Projection|null} projection @param {SourceEvent} event @returns {Projection|null}
   */
  advance(projection, event) {
    if (!projection || event.__className !== 'SourceTransaction' || event.clock <= this.clock) return null;
    const anchors = new Set(
      event.inserts.map((insert) => (insert.after ? `${insert.after.run}/${insert.after.offset}` : ''))
    );
    // Only the layout reports a malformed run identity, as an anchor cycle.
    if (
      anchors.size < event.inserts.length ||
      event.inserts.some((insert, index) => insert.id !== `${event.id}:${index}`) ||
      projection.runs + event.inserts.length > MAX_SOURCE_RUNS
    )
      return null;
    /** @type {Projection|null} */
    let next = projection;
    for (const insert of event.inserts) next = next && this.place(next, insert);
    for (const removal of event.deletes) next = next && this.mask(next, removal);
    return next;
  }

  /** @param {Projection} projection @param {SourceInsert} insert @returns {Projection|null} */
  place(projection, insert) {
    const length = this.codepoints(insert.text);
    /** @type {Span} */
    const run = { run: insert.id, start: 0, end: length, text: insert.text, visible: true };
    const grown = { runs: projection.runs + 1, bytes: projection.bytes + utf8(insert.text) };
    const { after } = insert;
    if (!after) return { ...grown, spans: [run, ...projection.spans], text: insert.text + projection.text };
    let at = 0;
    for (const [index, span] of projection.spans.entries()) {
      if (span.run === after.run && span.start <= after.offset && after.offset < span.end) {
        const cut = after.offset + 1 - span.start;
        const head = { ...span, end: span.start + cut, text: span.visible ? this.slice(span.text, 0, cut) : '' };
        const replacement = [head, run];
        if (head.end < span.end)
          replacement.push({ ...span, start: head.end, text: span.visible ? this.slice(span.text, cut) : '' });
        at += head.text.length;
        const spans = [...projection.spans];
        spans.splice(index, 1, ...replacement);
        return { ...grown, spans, text: projection.text.slice(0, at) + insert.text + projection.text.slice(at) };
      }
      at += span.text.length;
    }
    return null;
  }

  /** Hides a new, active transaction's deletion. @param {Projection} projection @param {SourceDelete} removal */
  mask(projection, removal) {
    /** @type {Span[]} */
    const spans = [];
    let text = projection.text;
    let bytes = projection.bytes;
    let at = 0;
    for (const span of projection.spans) {
      if (span.run !== removal.run || span.end <= removal.start || span.start >= removal.end) {
        spans.push(span);
        at += span.text.length;
        continue;
      }
      const from = Math.max(span.start, removal.start);
      const to = Math.min(span.end, removal.end);
      const piece = (/** @type {number} */ start, /** @type {number} */ end) =>
        span.visible ? this.slice(span.text, start - span.start, end - span.start) : '';
      if (span.start < from) {
        const head = { ...span, end: from, text: piece(span.start, from) };
        spans.push(head);
        at += head.text.length;
      }
      const hidden = piece(from, to);
      spans.push({ ...span, start: from, end: to, text: '', visible: false });
      text = text.slice(0, at) + text.slice(at + hidden.length);
      bytes -= utf8(hidden);
      if (to < span.end) {
        const tail = { ...span, start: to, text: piece(to, span.end) };
        spans.push(tail);
        at += tail.text.length;
      }
    }
    return { spans, text, bytes, runs: projection.runs };
  }

  next() {
    this.assertActive();
    if (!this.pending.length) return null;
    /** @type {(SourceEvent & {baseVersion:number})[]} */
    const operations = [];
    let bytes = 0;
    for (const event of this.pending.slice(0, 64)) {
      const baseVersion = this.version + operations.length;
      let base = this.sizes.get(event);
      if (base === undefined) {
        base = utf8(JSON.stringify(event));
        this.sizes.set(event, base);
      }
      // The operation is the event's JSON with `,"baseVersion":N` before its closing brace.
      const size = base + 15 + String(baseVersion).length;
      if (operations.length && bytes + size > 262_144) break;
      operations.push({ ...event, baseVersion });
      bytes += size;
    }
    return { id: this.pending[0].id, version: this.version, operations };
  }

  /** @param {{id:string,version:number,operations:SourceEvent[]}} batch */
  receive(batch) {
    this.assertActive();
    if (batch.version < this.version) return;
    if (batch.version !== this.version) throw new Error('Collaborate source operation gap.');
    const pending = new Set(this.pending.map((own) => own.id));
    const acknowledged = new Set();
    let projection = this.projection;
    for (const event of batch.operations) {
      if (pending.has(event.id)) acknowledged.add(event.id);
      // An acknowledged event is in the projection already: the layout does not depend on event order.
      else if (!this.known.has(event.id)) projection = this.advance(projection, event);
      this.clock = Math.max(this.clock, event.clock);
      if (!this.known.has(event.id)) {
        this.known.add(event.id);
        this.events.push(event);
      }
    }
    if (acknowledged.size) this.pending = this.pending.filter((own) => !acknowledged.has(own.id));
    this.projection = projection;
    this.version += batch.operations.length;
    this.changed(this.pending.length > 0);
  }

  /** @param {import('./text-adapter.js').TextSplice[]} splices @param {number} [revision] */
  transact(splices, revision = this.revision) {
    this.assertActive();
    if (revision !== this.revision) throw new Error('Collaborate stale source revision.');
    this.applySplices(splices, this.layout());
  }

  /** @internal @param {import('./text-adapter.js').TextSplice[]} splices @param {Projection} projection */
  applySplices(splices, projection) {
    this.assertActive();
    const text = projection.text;
    const ordered = [...splices].sort((a, b) => a.start - b.start);
    let previous = null;
    for (const splice of ordered) {
      const { start, end, text: inserted } = splice;
      this.checkRange(start, end, text);
      if (
        typeof inserted !== 'string' ||
        !inserted.isWellFormed() ||
        (previous && (start < previous.end || start === previous.start))
      )
        throw new RangeError('Invalid Collaborate source splice.');
      previous = splice;
    }
    const id = crypto.randomUUID();
    /** @type {Transaction} */
    const event = { __className: 'SourceTransaction', id, clock: this.clock + 1, inserts: [], deletes: [] };
    for (const splice of ordered) {
      if (text.slice(splice.start, splice.end) === splice.text) continue;
      /** @type {Anchor|null} */
      let after = null;
      let at = 0;
      for (const span of projection.spans) {
        if (!span.visible) continue;
        const spanAt = at;
        const spanEnd = spanAt + span.text.length;
        at = spanEnd;
        if (spanAt < splice.start) {
          after = {
            run: span.run,
            offset: span.start + this.codepoints(span.text.slice(0, Math.min(splice.start, spanEnd) - spanAt)) - 1,
          };
        }
        const start = Math.max(splice.start, spanAt);
        const end = Math.min(splice.end, spanEnd);
        if (start < end) {
          const from = span.start + this.codepoints(span.text.slice(0, start - spanAt));
          const to = from + this.codepoints(span.text.slice(start - spanAt, end - spanAt));
          const last = event.deletes.at(-1);
          if (last?.run === span.run && last.end === from) last.end = to;
          else event.deletes.push({ run: span.run, start: from, end: to });
        }
      }
      if (splice.text) event.inserts.push({ id: `${id}:${event.inserts.length}`, after, text: splice.text });
    }
    if (!event.inserts.length && !event.deletes.length) return;
    const redo = [...this.redoStack];
    this.undoStack.push(id);
    this.redoStack.length = 0;
    try {
      this.enqueue(event);
    } catch (error) {
      this.undoStack.pop();
      this.redoStack = redo;
      throw error;
    }
    this.changed(true);
  }

  undo() {
    this.toggle(this.undoStack, this.redoStack, false);
  }
  redo() {
    this.toggle(this.redoStack, this.undoStack, true);
  }
  /** @param {string[]} from @param {string[]} to @param {boolean} active */
  toggle(from, to, active) {
    this.assertActive();
    const target = from.pop();
    if (!target) return;
    to.push(target);
    try {
      this.enqueue({ __className: 'SourceToggle', id: crypto.randomUUID(), clock: this.clock + 1, target, active });
    } catch (error) {
      to.pop();
      from.push(target);
      throw error;
    }
    this.changed(true);
  }

  /** @param {number} start @param {number} end @param {string} text */
  checkRange(start, end, text) {
    const boundary = (/** @type {number} */ offset) =>
      !(
        offset > 0 &&
        offset < text.length &&
        /[\uD800-\uDBFF]/.test(text[offset - 1]) &&
        /[\uDC00-\uDFFF]/.test(text[offset])
      );
    if (
      !Number.isInteger(start) ||
      !Number.isInteger(end) ||
      start < 0 ||
      end < start ||
      end > text.length ||
      !boundary(start) ||
      !boundary(end)
    )
      throw new RangeError('Invalid Collaborate source range.');
  }

  /**
   * Immutable visible provenance for composition or another deferred editing gesture. Transactions
   * delete only tokens visible at capture time, preserving peer insertions received in the meantime.
   */
  capture() {
    this.assertActive();
    const projection = this.layout();
    return {
      value: projection.text,
      /** @param {import('./text-adapter.js').TextSplice[]} splices */
      transact: (splices) => this.applySplices(splices, projection),
      /** @param {number} start @param {number} end */
      track: (start, end) => this.trackProjection(start, end, projection),
    };
  }

  /** @param {number} start @param {number} end */
  track(start, end) {
    return this.capture().track(start, end);
  }

  /** @internal @param {number} start @param {number} end @param {Projection} projection */
  trackProjection(start, end, projection) {
    this.assertActive();
    this.checkRange(start, end, projection.text);
    const a = this.anchor(start, projection);
    const b = this.anchor(end, projection);
    const source = this;
    const range = {
      get start() {
        return source.position(a);
      },
      get end() {
        return source.position(b);
      },
      detach: () => {
        this.ranges.delete(range);
      },
    };
    this.ranges.add(range);
    return range;
  }

  /** @param {number} at @param {Projection} [projection] @returns {Anchor|null} */
  anchor(at, projection = this.layout()) {
    let spanAt = 0;
    for (const span of projection.spans) {
      if (span.visible && spanAt <= at && at < spanAt + span.text.length)
        return { run: span.run, offset: span.start + this.codepoints(span.text.slice(0, at - spanAt)) };
      spanAt += span.text.length;
    }
    return null;
  }

  /** @param {Anchor|null} anchor */
  position(anchor) {
    let at = 0;
    for (const span of this.layout().spans) {
      if (anchor?.run === span.run && span.start <= anchor.offset && anchor.offset < span.end) {
        return at + (span.visible ? this.slice(span.text, 0, anchor.offset - span.start).length : 0);
      }
      at += span.text.length;
    }
    return this.value.length;
  }

  /** @param {string} text */
  codepoints(text) {
    return /[\uD800-\uDBFF]/.test(text) ? Array.from(text).length : text.length;
  }

  /** @param {string} text @param {number} start @param {number} [end] */
  slice(text, start, end) {
    return /[\uD800-\uDBFF]/.test(text) ? Array.from(text).slice(start, end).join('') : text.slice(start, end);
  }

  /** Build run spans, never one object per source character. */
  layout() {
    if (this.projection) return this.projection;
    const events = [...this.events, ...this.pending];
    /** @type {Map<string,Toggle>} */
    const toggles = new Map();
    for (const event of events)
      if (event.__className === 'SourceToggle') {
        const previous = toggles.get(event.target);
        if (!previous || event.clock > previous.clock || (event.clock === previous.clock && event.id > previous.id))
          toggles.set(event.target, event);
      }
    /** @type {Map<string,Run[]>} */
    const children = new Map();
    /** @type {Map<string,SourceDelete[]>} */
    const deleted = new Map();
    for (const event of events) {
      if (event.__className !== 'SourceTransaction') continue;
      for (const insert of event.inserts) {
        const key = insert.after ? `${insert.after.run}/${insert.after.offset}` : '';
        const siblings = children.get(key) || [];
        siblings.push({ id: insert.id, text: insert.text, transaction: event.id, clock: event.clock });
        children.set(key, siblings);
      }
      if (toggles.get(event.id)?.active === false) continue;
      for (const removal of event.deletes) {
        const ranges = deleted.get(removal.run) || [];
        ranges.push(removal);
        deleted.set(removal.run, ranges);
      }
    }
    // Include the implicit initial run, as the server's provenance limit does.
    const runs = [...children.values()].reduce((count, siblings) => count + siblings.length, 1);
    if (runs > MAX_SOURCE_RUNS) throw new RangeError('Collaborate source run limit reached.');
    for (const siblings of children.values())
      siblings.sort((a, b) => b.clock - a.clock || Number(a.id > b.id) - Number(a.id < b.id));
    /** @type {Span[]} */
    const spans = [];
    /** @type {Map<string, number[]>} */
    const anchors = new Map();
    for (const key of children.keys()) {
      const slash = key.lastIndexOf('/');
      if (slash < 0) continue;
      const run = key.slice(0, slash);
      const positions = anchors.get(run) || [];
      positions.push(Number(key.slice(slash + 1)) + 1);
      anchors.set(run, positions);
    }
    /** @typedef {{kind:'run',run:Run}|{kind:'span',span:Span}} Job */
    /** @type {Job[]} */
    const stack = [{ kind: 'run', run: { id: 'initial', text: this.initial, transaction: null, clock: 0 } }];
    for (const run of [...(children.get('') || [])].reverse()) stack.push({ kind: 'run', run });
    const visited = new Set();
    while (stack.length) {
      const job = /** @type {Job} */ (stack.pop());
      if (job.kind === 'span') {
        spans.push(job.span);
        continue;
      }
      const run = job.run;
      if (visited.has(run.id)) throw new RangeError('Collaborate source anchor cycle.');
      visited.add(run.id);
      // Index a Unicode run once, rather than expanding the whole run for every span.
      const units = /[\uD800-\uDBFF]/.test(run.text) ? Array.from(run.text) : run.text;
      const length = units.length;
      const removals = deleted.get(run.id) || [];
      const points = new Set([0, length, ...(anchors.get(run.id) || [])]);
      for (const removal of removals) {
        points.add(removal.start);
        points.add(removal.end);
      }
      const boundaries = [...points].sort((a, b) => a - b);
      /** @type {Job[]} */
      const jobs = [];
      for (let i = 1; i < boundaries.length; i++) {
        const start = boundaries[i - 1];
        const end = boundaries[i];
        const visible =
          (!run.transaction || toggles.get(run.transaction)?.active !== false) &&
          !removals.some((range) => range.start <= start && start < range.end);
        const piece = visible ? units.slice(start, end) : '';
        const text = typeof piece === 'string' ? piece : piece.join('');
        jobs.push({ kind: 'span', span: { run: run.id, start, end, text, visible } });
        for (const child of children.get(`${run.id}/${end - 1}`) || []) jobs.push({ kind: 'run', run: child });
      }
      for (let i = jobs.length - 1; i >= 0; --i) stack.push(jobs[i]);
    }
    const text = spans.map((span) => span.text).join('');
    this.projection = { spans, text, bytes: utf8(text), runs };
    return this.projection;
  }

  destroy() {
    this.disposed = true;
    this.projection = null;
    this.listeners.clear();
    this.ranges.clear();
    this.pending.length = 0;
    this.undoStack.length = 0;
    this.redoStack.length = 0;
  }
}
