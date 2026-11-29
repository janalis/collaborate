import {
  checkRange,
  codepoints,
  orderSplices,
  sliceCodepoints,
  splitsPair,
  validRange,
} from '../../../assets/draft/text-utils.js';

const units = ['a', '\uD83D', '\uDE00', '\uDC00'];
const texts = units.flatMap((a) => units.flatMap((b) => units.map((c) => a + b + c)));

test('a pair is split only between its halves, as the regular-expression boundary said', () => {
  const regex = (/** @type {string} */ text, /** @type {number} */ offset) =>
    offset > 0 &&
    offset < text.length &&
    /[\uD800-\uDBFF]/.test(text[offset - 1]) &&
    /[\uDC00-\uDFFF]/.test(text[offset]);
  for (const text of texts)
    for (let offset = -1; offset <= 4; offset++) expect(splitsPair(text, offset)).toBe(regex(text, offset));
});

test('code points count and slice a pair as one', () => {
  expect(codepoints('a😀b')).toBe(3);
  expect(codepoints('abc')).toBe(3);
  expect(sliceCodepoints('a😀b', 1, 2)).toBe('😀');
  expect(sliceCodepoints('abc', 1)).toBe('bc');
});

test.each([
  [0, 0, true],
  [0, 4, true],
  [1, 3, true],
  [2, 3, false],
  [0, 2, false],
  [-1, 1, false],
  [2, 1, false],
  [0, 5, false],
  [0.5, 1, false],
  ['0', 1, false],
])('range %s–%s of a😀b is valid: %s', (start, end, valid) => {
  expect(validRange(start, end, 'a😀b')).toBe(valid);
  if (!valid) expect(() => checkRange(/** @type {any} */ (start), end, 'a😀b', 'Bad.')).toThrow(new RangeError('Bad.'));
});

test('splices are ordered, a range and a splice each failing with their own message', () => {
  const splices = [
    { start: 3, end: 4, text: 'x' },
    { start: 0, end: 1, text: '' },
  ];
  expect(orderSplices(splices, 'abcd', 'range', 'splice')).toEqual([splices[1], splices[0]]);
  expect(() => orderSplices([{ start: 0, end: 9, text: '' }], 'abcd', 'range', 'splice')).toThrow('range');
  expect(() => orderSplices([{ start: 0, end: 1, text: '\uD800' }], 'abcd', 'range', 'splice')).toThrow('splice');
  const twice = [
    { start: 1, end: 1, text: 'a' },
    { start: 1, end: 1, text: 'b' },
  ];
  expect(() => orderSplices(twice, 'abcd', 'range', 'splice')).toThrow('splice');
  const overlapping = [
    { start: 0, end: 2, text: '' },
    { start: 1, end: 3, text: '' },
  ];
  expect(() => orderSplices(overlapping, 'abcd', 'range', 'splice')).toThrow('splice');
});
