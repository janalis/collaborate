import { DraftHistory } from '../../../assets/draft/history.js';
import { grantScope, wireGrant } from '../../../assets/draft/transport.js';

const grantOf = (/** @type {object} */ scope) => `${btoa(JSON.stringify(scope))}.signature`;

test('a grant is decoded once, however often its scope is read', () => {
  const decode = vi.spyOn(globalThis, 'atob');
  const grant = grantOf({ id: 'memo', userId: 1, fields: {} });
  const scope = grantScope(grant);
  expect(grantScope(grant)).toBe(scope);
  expect(scope).toEqual({ id: 'memo', userId: 1, fields: {} });
  expect(decode).toHaveBeenCalledOnce();
  expect(grantScope(grantOf({ id: 'other' })).id).toBe('other');
  expect(decode).toHaveBeenCalledTimes(2);
  decode.mockRestore();
});

test('a malformed grant throws each time, nothing kept of it', () => {
  expect(() => grantScope('%.signature')).toThrow();
  expect(() => grantScope('%.signature')).toThrow();
});

test('a grant the server verified goes as its signature, unless the whole is asked for', () => {
  const session = /** @type {any} */ ({ configuration: { grant: 'scope.signature' }, acknowledged: null });
  expect(wireGrant(session)).toBe('scope.signature');
  session.acknowledged = 'scope.signature';
  expect(wireGrant(session)).toBe('signature');
  expect(wireGrant(session, true)).toBe('scope.signature');
});

test('the history hands over what a field applied between two versions', () => {
  const history = new DraftHistory();
  const field = 'Record[body]';
  for (const [version, id] of [
    [0, 'a'],
    [1, 'b'],
    [2, 'c'],
  ])
    history.remember(
      /** @type {any} */ ({ kind: 'operations', field, revision: version + 1, version, id, operations: [id] })
    );
  expect(history.since(field, 1, 3)).toEqual(['b', 'c']);
  expect(history.since('Record[none]', 0, 9)).toEqual([]);
  const held = {
    version: 0,
    groups: [
      { id: 'a', operations: [] },
      { id: 'mine', operations: [] },
    ],
  };
  expect(history.remaining(field, held)).toEqual({ version: 1, groups: [{ id: 'mine', operations: [] }] });
});
