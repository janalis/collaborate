import { GenerationChanged, HeadlessSession, OutOfStep } from '../../../assets/draft/headless-session.js';

const sessions = [];
beforeEach(() => vi.useFakeTimers());
afterEach(() => {
  for (const session of sessions.splice(0)) session.destroy();
  vi.useRealTimers();
});

const state = (overrides = {}) => ({
  generation: 1,
  revision: 3,
  digest: 'd0',
  fields: { source: { initial: 'ab' } },
  events: [],
  ...overrides,
});

/** A host journal: replays what it stored past `since`, appends a batch as the next revision. */
function host({ generation = 1 } = {}) {
  const journal = { revision: 3, events: [] };
  const request = vi.fn(async (action, payload) => {
    if (action === 'replay')
      return state({
        generation,
        revision: journal.revision,
        digest: `d${journal.revision}`,
        events: journal.events.filter((event) => event.revision > payload.since),
      });
    const event = { ...payload.event, id: payload.event.id, revision: ++journal.revision };
    journal.events.push(event);
    return event;
  });
  return { journal, request };
}

const open = (options) => {
  const session = new HeadlessSession({ state: state(), ...options });
  sessions.push(session);
  return session;
};

test('sends a local edit at once, and replays every interval', async () => {
  const { journal, request } = host();
  const onStatus = vi.fn();
  const session = open({ request, interval: 500, onStatus });
  await vi.advanceTimersByTimeAsync(0);
  expect(request).toHaveBeenCalledTimes(1);
  expect(request).toHaveBeenLastCalledWith('replay', { since: 3, digest: 'd0', fields: false });
  expect(onStatus).toHaveBeenLastCalledWith('saved');
  session.adapter.transact([{ start: 1, end: 1, text: 'X' }]);
  await vi.advanceTimersByTimeAsync(0);
  expect(request.mock.calls.map(([action]) => action)).toEqual(['replay', 'replay', 'append']);
  expect(request.mock.calls[2][1].event).toMatchObject({
    kind: 'operations',
    field: 'source',
    generation: 1,
    seen: 3,
    version: 0,
  });
  expect(journal.revision).toBe(4);
  expect(session.revision).toBe(4);
  expect(session.adapter.hasPending()).toBe(false);
  await vi.advanceTimersByTimeAsync(499);
  expect(request).toHaveBeenCalledTimes(3);
  await vi.advanceTimersByTimeAsync(1);
  expect(request).toHaveBeenCalledTimes(4);
});

test("receives a peer's batches through the host's remote hook, and skips what it already has", async () => {
  const { journal, request } = host();
  const peer = { kind: 'operations', field: 'source', version: 0, revision: 4, id: 'b1' };
  peer.operations = [
    {
      __className: 'SourceTransaction',
      id: 'peer-transaction-0001',
      clock: 1,
      actor: 2,
      inserts: [{ id: 'peer-transaction-0001:0', after: null, text: 'P' }],
      deletes: [],
    },
  ];
  journal.events.push(peer, { kind: 'value', field: 'other', revision: 5 });
  journal.revision = 5;
  const remote = vi.fn((apply) => apply());
  const session = open({ request, remote });
  await vi.advanceTimersByTimeAsync(0);
  expect(session.adapter.value).toBe('Pab');
  expect(session.revision).toBe(5);
  expect(session.digest).toBe('d5');
  expect(remote).toHaveBeenCalledOnce();
  // The same batch replayed again changes nothing.
  request.mockResolvedValueOnce(state({ revision: 5, events: [peer] }));
  session.wake();
  await vi.advanceTimersByTimeAsync(0);
  expect(session.adapter.value).toBe('Pab');
});

test('a wake while a step runs runs one more step after it', async () => {
  const { request } = host();
  /** @type {(value: unknown) => void} */
  let answer = () => {};
  request.mockImplementationOnce(() => new Promise((resolve) => (answer = resolve)));
  const session = open({ request, interval: 10_000 });
  await vi.advanceTimersByTimeAsync(0);
  session.wake();
  session.wake();
  answer(state());
  await vi.advanceTimersByTimeAsync(0);
  expect(request).toHaveBeenCalledTimes(2);
});

test('a conflict or a failure waits for the next replay, and a pause holds the loop', async () => {
  const { request } = host();
  const onStatus = vi.fn();
  const session = open({ request, interval: 100, onStatus });
  await vi.advanceTimersByTimeAsync(0);
  request.mockImplementationOnce(async () => state()).mockImplementationOnce(async () => null);
  session.adapter.transact([{ start: 0, end: 0, text: 'Z' }]);
  await vi.advanceTimersByTimeAsync(0);
  expect(session.adapter.hasPending()).toBe(true);
  expect(onStatus).toHaveBeenLastCalledWith('saving');
  const calls = request.mock.calls.length;
  await vi.advanceTimersByTimeAsync(99);
  expect(request).toHaveBeenCalledTimes(calls);
  request.mockRejectedValueOnce(Object.assign(new Error('HTTP 503'), { status: 503 }));
  await vi.advanceTimersByTimeAsync(1);
  expect(onStatus).toHaveBeenLastCalledWith('offline', expect.objectContaining({ status: 503 }));
  request.mockRejectedValueOnce('down');
  await vi.advanceTimersByTimeAsync(100);
  expect(onStatus).toHaveBeenLastCalledWith('offline', new Error('down'));
  session.pause();
  const paused = request.mock.calls.length;
  await vi.advanceTimersByTimeAsync(300);
  expect(request).toHaveBeenCalledTimes(paused);
  session.resume();
  await vi.advanceTimersByTimeAsync(0);
  expect(session.adapter.hasPending()).toBe(false);
  expect(onStatus).toHaveBeenLastCalledWith('saved');
});

test.each([
  ['a refused grant', () => Promise.reject(Object.assign(new Error('HTTP 403'), { status: 403 }))],
  ['an expired one', () => Promise.reject(Object.assign(new Error('HTTP 401'), { status: 401 }))],
  ['a conflicting replay', async () => null],
  ['a new generation', async () => state({ generation: 2 })],
  [
    'a Discard of the field',
    async () => state({ revision: 4, events: [{ kind: 'discard', field: '', fields: ['source'], revision: 4 }] }),
  ],
  ['an append too large', () => Promise.reject(Object.assign(new Error('HTTP 413'), { status: 413 }))],
  ['an invalid event', () => Promise.reject(Object.assign(new Error('HTTP 400'), { status: 400 }))],
])('%s stops the session', async (_, answer) => {
  const request = vi.fn(answer);
  const onStatus = vi.fn();
  const session = open({ request, onStatus });
  await vi.advanceTimersByTimeAsync(0);
  expect(session.stopped).toBe(true);
  expect(onStatus).toHaveBeenLastCalledWith('stopped', expect.any(Error));
  await vi.advanceTimersByTimeAsync(5_000);
  expect(request).toHaveBeenCalledOnce();
  session.wake();
  await vi.advanceTimersByTimeAsync(0);
  expect(request).toHaveBeenCalledOnce();
});

test('a Discard of another field is no reason to stop, and the stop error names the generation', async () => {
  const request = vi.fn(async () =>
    state({ revision: 4, events: [{ kind: 'discard', field: '', fields: ['other'], revision: 4 }] })
  );
  const session = open({ request });
  await vi.advanceTimersByTimeAsync(0);
  expect(session.stopped).toBe(false);
  expect(session.revision).toBe(4);
  expect(new GenerationChanged().name).toBe('GenerationChanged');
});

test('defaults: the field is source, peers are applied as they come, and the status goes nowhere', async () => {
  const { request } = host();
  const session = open({ request });
  await vi.advanceTimersByTimeAsync(0);
  expect(session.field).toBe('source');
  expect(session.interval).toBe(1000);
  const reopened = new HeadlessSession({
    state: state({ fields: { source: { initial: 'x', sourceEvents: [] } } }),
    request,
  });
  sessions.push(reopened);
  expect(reopened.adapter.value).toBe('x');
});

test("a pause while a replay is out holds the peers' edits it brings until resumed", async () => {
  const { journal, request } = host();
  const answer = request.getMockImplementation();
  let release;
  request.mockImplementationOnce(async (...call) => {
    await new Promise((resolve) => {
      release = resolve;
    });
    return answer(...call);
  });
  const peer = new HeadlessSession({ state: state(), request: answer });
  peer.adapter.transact([{ start: 0, end: 0, text: 'P' }]);
  const session = open({ request });
  await vi.advanceTimersByTimeAsync(0);
  peer.destroy();
  expect(journal.events).toHaveLength(1);
  session.pause();
  release();
  await vi.advanceTimersByTimeAsync(0);
  expect(session.adapter.value).toBe('ab');
  expect([session.revision, session.digest]).toEqual([3, 'd0']);
  session.resume();
  await vi.advanceTimersByTimeAsync(0);
  expect(session.adapter.value).toBe('Pab');
});

test.each([408, 409, 429, 500])('an HTTP %i is retried at the next replay', async (status) => {
  const request = vi.fn(() => Promise.reject(Object.assign(new Error(`HTTP ${status}`), { status })));
  const onStatus = vi.fn();
  const session = open({ request, onStatus, interval: 100 });
  await vi.advanceTimersByTimeAsync(0);
  expect(session.stopped).toBe(false);
  expect(onStatus).toHaveBeenLastCalledWith('offline', expect.objectContaining({ status }));
  await vi.advanceTimersByTimeAsync(100);
  expect(request).toHaveBeenCalledTimes(2);
});

test('a batch the adapter cannot take stops the session at the revision before it', async () => {
  const gap = { kind: 'operations', field: 'source', version: 5, revision: 4, id: 'b1', operations: [] };
  const request = vi.fn(async () => state({ revision: 4, events: [gap] }));
  const onStatus = vi.fn();
  const session = open({ request, onStatus });
  await vi.advanceTimersByTimeAsync(0);
  expect(session.stopped).toBe(true);
  expect(session.revision).toBe(3);
  const [status, error] = onStatus.mock.lastCall;
  expect(status).toBe('stopped');
  expect(error).toBeInstanceOf(OutOfStep);
  expect(error.cause).toBeInstanceOf(Error);
});

test('a session destroyed while a request is out reports nothing more', async () => {
  /** @type {((value: unknown) => void)[]} */
  const answers = [];
  /** @type {((error: unknown) => void)[]} */
  const failures = [];
  const request = vi.fn(
    () =>
      new Promise((resolve, fail) => {
        answers.push(resolve);
        failures.push(fail);
      })
  );
  const onStatus = vi.fn();
  const remote = vi.fn((apply) => apply());
  const session = open({ request, onStatus, remote });
  await vi.advanceTimersByTimeAsync(0);
  session.destroy();
  answers[0](state({ revision: 4, events: [] }));
  await vi.advanceTimersByTimeAsync(5_000);
  expect(remote).not.toHaveBeenCalled();
  expect(onStatus).not.toHaveBeenCalled();
  // An append answered, or a request failed, after the destruction reports nothing either.
  const second = open({ request, onStatus });
  await vi.advanceTimersByTimeAsync(0);
  second.adapter.transact([{ start: 0, end: 0, text: 'Y' }]);
  answers[1](state());
  await vi.advanceTimersByTimeAsync(0);
  expect(request).toHaveBeenLastCalledWith('append', expect.anything());
  second.destroy();
  answers[2]({ revision: 4, field: 'source', kind: 'operations', version: 0, operations: [], id: 'x' });
  await vi.advanceTimersByTimeAsync(0);
  const third = open({ request, onStatus });
  await vi.advanceTimersByTimeAsync(0);
  third.destroy();
  failures[3](Object.assign(new Error('HTTP 403'), { status: 403 }));
  await vi.advanceTimersByTimeAsync(0);
  expect(onStatus).not.toHaveBeenCalled();
});
