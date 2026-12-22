import { SourceAdapter } from '../../../assets/draft/source-adapter.js';
import { codepoints, sliceCodepoints } from '../../../assets/draft/text-utils.js';

vi.mock('../../../assets/draft/text-utils.js', async (importOriginal) => {
  const original = await importOriginal();
  return {
    ...original,
    codepoints: vi.fn(original.codepoints),
    sliceCodepoints: vi.fn(original.sliceCodepoints),
  };
});

const adapters = [];
const create = (text) => {
  const adapter = new SourceAdapter(text);
  adapters.push(adapter);
  return adapter;
};
afterEach(() => {
  for (const adapter of adapters.splice(0)) adapter.destroy();
});

// The longest text either counting helper was handed since the spies were cleared.
const longestCounted = () =>
  Math.max(0, ...[...codepoints.mock.calls, ...sliceCodepoints.mock.calls].map(([text]) => text.length));

test('reads offsets in a long source without pairs, and edits it, never counting its code points', () => {
  const adapter = create('x'.repeat(100_000));
  const range = adapter.track(90_000, 90_001);
  adapter.transact([{ start: 95_000, end: 95_001, text: 'y' }]);
  vi.clearAllMocks();

  expect([range.start, range.end]).toEqual([90_000, 90_001]);
  adapter.transact([{ start: 99_000, end: 99_002, text: 'zz' }]);
  adapter.transact([{ start: 10, end: 10, text: 'w' }]);
  expect([range.start, range.end]).toEqual([90_001, 90_002]);
  expect(adapter.value.slice(99_000, 99_004)).toBe('xzzx');
  expect(longestCounted()).toBeLessThan(10);
});

test('counts the code points of a span holding a pair, at every offset', () => {
  const text = `${'x'.repeat(1_000)}😀${'x'.repeat(1_000)}`;
  const adapter = create(text);
  const range = adapter.track(1_002, 1_003);
  adapter.transact([{ start: 1_500, end: 1_501, text: '😃' }]);
  adapter.transact([{ start: 5, end: 6, text: '' }]);
  vi.clearAllMocks();

  expect([range.start, range.end]).toEqual([1_001, 1_002]);
  expect(longestCounted()).toBeGreaterThan(1_000);
  expect(adapter.value).toBe(`${'x'.repeat(999)}😀${'x'.repeat(498)}😃${'x'.repeat(501)}`);
});
