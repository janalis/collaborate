// @ts-check
/** @typedef {{start: number, end: number, text: string}} TextSplice */

/**
 * Whether a UTF-16 offset falls between the halves of a surrogate pair.
 *
 * @param {string} text @param {number} offset
 */
export const splitsPair = (text, offset) =>
  offset > 0 &&
  offset < text.length &&
  text.charCodeAt(offset - 1) >= 0xd800 &&
  text.charCodeAt(offset - 1) <= 0xdbff &&
  text.charCodeAt(offset) >= 0xdc00 &&
  text.charCodeAt(offset) <= 0xdfff;

/** Whether a text holds a code point beyond the BMP: only then do code points and UTF-16 units differ. */
/** @param {string} text */
export const hasPairs = (text) => /[\uD800-\uDBFF]/.test(text);

/** @param {string} text */
export const codepoints = (text) => (hasPairs(text) ? Array.from(text).length : text.length);

/** @param {string} text @param {number} start @param {number} [end] code point offsets */
export const sliceCodepoints = (text, start, end) =>
  hasPairs(text) ? Array.from(text).slice(start, end).join('') : text.slice(start, end);

/**
 * Integral UTF-16 offsets within `text`, in order, neither splitting a surrogate pair.
 *
 * @param {unknown} start @param {unknown} end @param {string} text
 */
export const validRange = (start, end, text) =>
  Number.isInteger(start) &&
  Number.isInteger(end) &&
  /** @type {number} */ (start) >= 0 &&
  /** @type {number} */ (end) >= /** @type {number} */ (start) &&
  /** @type {number} */ (end) <= text.length &&
  !splitsPair(text, /** @type {number} */ (start)) &&
  !splitsPair(text, /** @type {number} */ (end));

/** @param {number} start @param {number} end @param {string} text @param {string} message */
export function checkRange(start, end, text, message) {
  if (!validRange(start, end, text)) throw new RangeError(message);
}

/**
 * The splices by start, each validated before any mutation. Ranges must not overlap; equal insertion offsets are
 * rejected so ordering never depends on sort stability.
 *
 * @param {TextSplice[]} splices @param {string} text
 * @param {string} rangeMessage a range out of bounds or splitting a pair
 * @param {string} spliceMessage a malformed inserted text, or an overlap
 */
export function orderSplices(splices, text, rangeMessage, spliceMessage) {
  const ordered = [...splices].sort((a, b) => a.start - b.start);
  /** @type {TextSplice | null} */
  let previous = null;
  for (const splice of ordered) {
    const { start, end, text: inserted } = splice;
    checkRange(start, end, text, rangeMessage);
    if (
      typeof inserted !== 'string' ||
      !inserted.isWellFormed() ||
      (previous && (start < previous.end || start === previous.start))
    )
      throw new RangeError(spliceMessage);
    previous = splice;
  }
  return ordered;
}
