import { MAX_SOURCE_RUNS, SourceAdapter } from '../../../assets/draft/source-adapter.js';

const adapters = [];
const create = (source) => {
  const adapter = new SourceAdapter(source);
  adapters.push(adapter);
  return adapter;
};
afterEach(() => {
  for (const adapter of adapters.splice(0)) adapter.destroy();
});

/** A deterministic generator, so a failure names its seed. */
const random = (seed) => () => {
  seed = (seed * 1_103_515_245 + 12_345) % 2_147_483_648;
  return seed / 2_147_483_648;
};

/** What a fresh adapter lays out from the same history. */
const rebuilt = (adapter) => {
  const fresh = create({ initial: adapter.initial, events: [...adapter.events, ...adapter.pending] });
  return { value: fresh.value, bytes: fresh.layout().bytes, runs: fresh.layout().runs };
};

const canonical = (spans) =>
  spans.reduce((merged, span) => {
    const last = merged.at(-1);
    if (last && last.run === span.run && last.end === span.start && last.visible === span.visible)
      merged[merged.length - 1] = { ...last, end: span.end, text: last.text + span.text };
    else merged.push(span);
    return merged;
  }, []);

test.each([
  1, 2, 3, 5, 8, 13, 21, 34,
])('incremental projections match a full layout of the same history (seed %i)', (seed) => {
  const next = random(seed);
  const pick = (list) => list[Math.floor(next() * list.length)];
  const alice = create('héllo 😀 wörld');
  const bob = create('héllo 😀 wörld');
  // The journal: one ordered log every adapter catches up with.
  const log = [];
  const sync = (adapter) => {
    if (adapter.version < log.length)
      adapter.receive(JSON.parse(JSON.stringify({ version: adapter.version, operations: log.slice(adapter.version) })));
  };
  const deliver = (sender) => {
    sync(sender);
    const batch = sender.next();
    if (!batch) return;
    log.push(...batch.operations.map(({ baseVersion, ...event }) => ({ ...event, actor: 1 })));
    sync(sender);
  };
  for (let step = 0; step < 250; ++step) {
    const adapter = next() < 0.5 ? alice : bob;
    const roll = next();
    if (roll < 0.1 && adapter.canUndo) adapter.undo();
    else if (roll < 0.15 && adapter.canRedo) adapter.redo();
    else if (roll < 0.3) deliver(adapter);
    else if (roll < 0.4) sync(adapter);
    else {
      const points = Array.from({ length: adapter.value.length + 1 }, (_, at) => at).filter(
        (at) => !(at > 0 && /[\uD800-\uDBFF]/.test(adapter.value[at - 1]))
      );
      const start = pick(points);
      const end = next() < 0.6 ? start : pick(points.filter((at) => at >= start));
      const text = next() < 0.2 && end > start ? '' : pick(['a', 'bc', 'é', '😀', '\n']);
      if (end > start || text) adapter.transact([{ start, end, text }]);
    }
    for (const subject of [alice, bob]) {
      const projection = subject.layout();
      expect(projection.text, `step ${step}`).toBe(rebuilt(subject).value);
      expect(projection.bytes).toBe(rebuilt(subject).bytes);
      expect(projection.runs).toBe(rebuilt(subject).runs);
      expect(canonical(projection.spans)).toEqual(
        canonical(create({ initial: subject.initial, events: [...subject.events, ...subject.pending] }).layout().spans)
      );
    }
  }
  while (alice.hasPending() || bob.hasPending()) {
    deliver(alice);
    deliver(bob);
  }
  sync(alice);
  sync(bob);
  expect(alice.value).toBe(bob.value);
});

test('a local keystroke reuses the projection instead of laying out the history again', () => {
  const adapter = create('ab');
  adapter.transact([{ start: 1, end: 1, text: 'X' }]);
  const layout = vi.spyOn(adapter, 'layout');
  const projection = adapter.projection;
  adapter.transact([{ start: 2, end: 3, text: 'Y' }]);
  expect(adapter.projection).not.toBe(projection);
  expect(adapter.value).toBe('aXY');
  expect(projection.text).toBe('aXb');
  // transact() reads the projection and enqueue() checks its size: neither rebuilds it.
  expect(layout.mock.results.every(({ value }) => value === adapter.projection || value === projection)).toBe(true);
});

test('an acknowledgment keeps the projection, and a peer transaction older than the clock lays it out again', () => {
  const alice = create('ab');
  const bob = create('ab');
  alice.transact([{ start: 1, end: 1, text: 'X' }]);
  bob.transact([{ start: 1, end: 1, text: 'Y' }]);
  const own = alice.next();
  const before = alice.projection;
  alice.receive(JSON.parse(JSON.stringify(own)));
  expect(alice.projection).toBe(before);
  bob.receive(JSON.parse(JSON.stringify(own)));
  // Both transactions carry clock 1: the sibling order is the layout's to decide.
  expect(bob.projection).toBeNull();
  expect(bob.value).toBe(rebuilt(bob).value);
  expect(['aXYb', 'aYXb']).toContain(bob.value);
  expect(bob.events.map((event) => event.id)).toEqual([own.operations[0].id]);
});

test('malformed or oversized transactions fall back to the layout', () => {
  const adapter = create('ab');
  const projection = adapter.layout();
  const insert = (id, after) => ({ id, after, text: 'x' });
  const transaction = (inserts) => ({ __className: 'SourceTransaction', id: 't', clock: 1, inserts, deletes: [] });
  expect(adapter.advance(projection, transaction([insert('t:0', null), insert('t:1', null)]))).toBeNull();
  expect(adapter.advance(projection, transaction([insert('other', null)]))).toBeNull();
  expect(adapter.advance({ ...projection, runs: MAX_SOURCE_RUNS }, transaction([insert('t:0', null)]))).toBeNull();
  expect(adapter.advance(projection, transaction([insert('t:0', { run: 'missing', offset: 0 })]))).toBeNull();
  expect(adapter.advance(null, transaction([insert('t:0', null)]))).toBeNull();
  expect(adapter.advance(projection, transaction([insert('t:0', null)]))?.text).toBe('xab');
});

test('a newer peer transaction anchors after, and deletes over, text this page already hid', () => {
  const adapter = create('abcd');
  adapter.transact([{ start: 1, end: 3, text: '' }]);
  expect(adapter.value).toBe('ad');
  const id = 'peer-transaction-0001';
  adapter.receive({
    version: 0,
    operations: [
      {
        __className: 'SourceTransaction',
        id,
        clock: 5,
        actor: 2,
        inserts: [{ id: `${id}:0`, after: { run: 'initial', offset: 1 }, text: 'X' }],
        deletes: [{ run: 'initial', start: 0, end: 2 }],
      },
    ],
  });
  expect(adapter.projection).not.toBeNull();
  expect(adapter.value).toBe('Xd');
  expect(adapter.value).toBe(rebuilt(adapter).value);
  expect(adapter.layout().bytes).toBe(rebuilt(adapter).bytes);
});
