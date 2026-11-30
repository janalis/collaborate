// @ts-check
import { Model, ModelLivePosition } from 'ckeditor5';
import { OperationBuffer } from '../ckeditor5/operation-buffer.js';
import { checkRange, orderSplices } from './text-utils.js';

/** @typedef {import('./adapter.js').Adapter} Adapter */
/** @typedef {import('./text-utils.js').TextSplice} TextSplice */

/**
 * Shared plain text independent of any DOM control. Offsets are UTF-16; transactions address
 * the current local revision, not the acknowledged journal version. One transaction is one batch.
 *
 * @implements {Adapter}
 */
export class TextAdapter extends OperationBuffer {
  /** @param {string} [initial] @param {() => void} [schedule] */
  constructor(initial = '', schedule = () => {}) {
    const model = new Model();
    const root = model.document.createRoot();
    model.schema.register('paragraph', { inheritAllFrom: '$block' });
    model.change((writer) => {
      writer.append(writer.createElement('paragraph'), root);
      if (initial) writer.insertText(initial, /** @type {import('ckeditor5').ModelElement} */ (root.getChild(0)), 0);
    });
    super(model, schedule);
    this.paragraph = /** @type {import('ckeditor5').ModelElement} */ (root.getChild(0));
    this.disposed = false;
    /** @type {Set<(adapter: TextAdapter) => void>} */
    this.listeners = new Set();
    /** @type {Set<ReturnType<TextAdapter['track']>>} */
    this.ranges = new Set();
    this.notify = () => {
      for (const listener of this.listeners) listener(this);
    };
    model.document.on('change:data', this.notify);
  }

  get value() {
    return Array.from(
      this.paragraph.getChildren(),
      (node) => /** @type {import('ckeditor5').ModelText} */ (node).data
    ).join('');
  }

  get revision() {
    return this.model.document.version;
  }

  /** @param {(adapter: TextAdapter) => void} listener */
  subscribe(listener) {
    this.assertActive();
    this.listeners.add(listener);
    return () => this.listeners.delete(listener);
  }

  /**
   * Validate every splice before mutation (see orderSplices); one batch applies them all.
   * @param {TextSplice[]} splices @param {number} [revision]
   */
  transact(splices, revision = this.revision) {
    this.assertActive();
    if (revision !== this.revision) throw new Error('Collaborate stale text revision.');
    const source = this.value;
    const ordered = orderSplices(
      splices,
      source,
      'Invalid Collaborate text splice.',
      'Invalid Collaborate text splice.'
    );
    this.model.change((writer) => {
      for (const { start, end, text } of ordered.reverse()) {
        if (source.slice(start, end) === text) continue;
        if (end > start)
          writer.remove(
            writer.createRange(
              writer.createPositionAt(this.paragraph, start),
              writer.createPositionAt(this.paragraph, end)
            )
          );
        if (text) writer.insertText(text, this.paragraph, start);
      }
    });
  }

  /** A live range follows local and transformed remote operations until detached. */
  /** @param {number} start @param {number} end */
  track(start, end) {
    this.assertActive();
    checkRange(start, end, this.value, 'Invalid Collaborate text range.');
    const from = ModelLivePosition.fromPosition(this.model.createPositionAt(this.paragraph, start));
    const to = ModelLivePosition.fromPosition(this.model.createPositionAt(this.paragraph, end));
    const range = {
      get start() {
        return from.offset;
      },
      get end() {
        return to.offset;
      },
      detach: () => {
        from.detach();
        to.detach();
        this.ranges.delete(range);
      },
    };
    this.ranges.add(range);
    return range;
  }

  assertActive() {
    if (this.disposed) throw new Error('Collaborate text adapter disposed.');
  }

  destroy() {
    if (this.disposed) return;
    this.disposed = true;
    for (const range of this.ranges) range.detach();
    this.listeners.clear();
    this.model.document.off('change:data', this.notify);
    super.destroy();
    this.model.destroy();
  }
}
