// @ts-check
// Types only: the contract every model a draft field follows meets.

/** @typedef {import('../ckeditor5/operation-buffer.js').Held} Held */

/**
 * A field's model as DraftSession drives it: an OperationBuffer (a CKEditor editor's, or a TextAdapter), a
 * SourceAdapter, or a value adapter (fields.js). Each is built with the callback it calls once it holds operations to
 * send, OperationBuffer's `changed` (the documented `schedule` of TextAdapter's and SourceAdapter's constructors).
 *
 * @typedef {object} Adapter
 * @property {() => object | null} next the batch to send, marked as sent
 * @property {() => Held} [held] what its editor holds unsent, for the field's next editor should it go
 * @property {(held: Held, since?: unknown[]) => void} [hold] takes over what an editor gone held, rebased over
 *   the draft's operations since it was made
 * @property {(event: any) => void} receive
 * @property {number} [version]
 * @property {() => boolean} [hasPending]
 * @property {() => boolean} [withheld] whether it holds a value its grant does not let the field have
 * @property {() => boolean} [skipped] whether the draft's value is not shown, its user not offered it
 * @property {() => boolean} [undoes] whether the form, saved, would undo the draft's value, which it does not show
 * @property {(state: { value?: any, version?: number | null }) => void} [sync] takes the draft's state of it, and shows
 *   what a renewed grant offers
 * @property {(value: any) => boolean | void} [adopt]
 * @property {() => void} [destroy]
 */

export {};
