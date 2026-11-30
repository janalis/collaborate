// @ts-check

/** @typedef {import('./session.js').DraftEvent} DraftEvent */
/** @typedef {import('../ckeditor5/operation-buffer.js').Held} Held */
/** @typedef {{ id?: string, version: number, operations: unknown[] }} Batch an operations event, as its field reads it */

/**
 * What the draft acknowledged of each field, for an editor registered later to replay, and for what an editor gone
 * held to be handed over on: a value replaces the one before it, model operations accumulate.
 *
 * @extends {Map<string, DraftEvent[]>}
 */
export class DraftHistory extends Map {
  /** @param {DraftEvent} event */
  remember(event) {
    if (event.kind === 'discard') return;
    const events = this.get(event.field);
    if (event.kind === 'value' || !events) this.set(event.field, [event]);
    else events.push(event);
  }

  /** @param {string} name @returns {DraftEvent[]} */
  events(name) {
    return this.get(name) || [];
  }

  /**
   * What is held less what the draft acknowledged of it: the rest follows that.
   *
   * @param {string} name
   * @param {Held} held
   * @returns {Held}
   */
  remaining(name, held) {
    let kept = held;
    for (const event of this.events(name)) {
      const batch = /** @type {Batch} */ (/** @type {unknown} */ (event));
      if (kept.groups[0]?.id === batch.id)
        kept = { version: batch.version + batch.operations.length, groups: kept.groups.slice(1) };
    }
    return kept;
  }

  /**
   * The operations of a field's batches from version `from` up to `to`: what an editor at `to` applied since
   * something held was made at `from`.
   *
   * @param {string} name @param {number} from @param {number} to
   */
  since(name, from, to) {
    return this.events(name).flatMap((event) => {
      const batch = /** @type {Batch} */ (/** @type {unknown} */ (event));
      return batch.version >= from && batch.version < to ? batch.operations : [];
    });
  }
}
