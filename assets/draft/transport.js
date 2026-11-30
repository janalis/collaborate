// @ts-check
import { HttpError, isAccepted, isDenied, NetworkError, postJson, reach } from '../http.js';

/** @typedef {import('./session.js').DraftSession} DraftSession */

/** @type {Map<string, any>} a page holds a grant or two at once, one more per renewal */
const scopes = new Map();

/**
 * What a grant signs, its first part: the draft, the user and the field schema, as base64 JSON. Decoded once per
 * grant: peer names, the hub and every configuration refresh read it.
 *
 * @param {string} grant
 */
export const grantScope = (grant) => {
  if (!scopes.has(grant))
    scopes.set(
      grant,
      JSON.parse(
        new TextDecoder().decode(Uint8Array.from(atob(grant.split('.')[0]), (character) => character.charCodeAt(0)))
      )
    );
  return scopes.get(grant);
};

/**
 * The grant as a request sends it: once the server has verified it, its signature stands for the whole field schema.
 *
 * @param {DraftSession} session
 * @param {boolean} [full] the whole grant, whatever the server verified
 */
export const wireGrant = (session, full = false) => {
  const grant = session.configuration.grant;
  return !full && session.acknowledged === grant ? grant.split('.')[1] : grant;
};

/**
 * Posts an action of the draft. A signature the server no longer knows (412) goes again with the whole grant; a grant
 * refused (401/403) is renewed once; a draft full (413) halts.
 *
 * @param {DraftSession} session
 * @param {string} action
 * @param {object} [body]
 * @param {boolean} [renewed]
 * @returns {Promise<any>} the server's JSON answer, or null for 204
 */
export async function request(session, action, body = {}, renewed = false) {
  if (session.suspended) throw new DOMException('Collaborate session suspended.', 'AbortError');
  const signal = session.abort.signal;
  const grant = session.configuration.grant;
  const short = session.acknowledged === grant;
  const response = await reach(() =>
    postJson(
      session.fetcher,
      session.configuration.url.replace('__action__', action),
      session.configuration.csrf,
      { grant: short ? grant.split('.')[1] : grant, ...body },
      { signal }
    )
  );
  signal.throwIfAborted();
  if (short && response.status === 412) {
    if (session.acknowledged === grant) session.acknowledged = null;
    return session.request(action, body, renewed);
  }
  if (response.ok) session.acknowledged = grant;
  if (isDenied(response)) {
    // A grant expires after 10 h: the form's action signs another one, unless the editor lost the right to it.
    if (!response.redirected && !renewed && (await session.renewGrant(grant)))
      return session.request(action, body, true);
    if (!session.stopped) session.halt('denied');
    throw new Error('Collaborate permission expired.');
  }
  if (!response.ok) {
    if (response.status === 413) session.halt('full');
    throw new HttpError(`Collaborate ${action}: ${response.status}`, response.status);
  }
  return response.status === 204 ? null : reach(() => response.json());
}

/**
 * Renews a refused grant once for every request it failed: whether they may go again with the new one.
 *
 * @param {DraftSession} session
 * @param {string} grant
 */
export async function renewGrant(session, grant) {
  if (session.stopped || !session.initialized) return false;
  if (session.configuration.grant !== grant) return true;
  // The request it failed may be the replay a pull waits for: the retry, or the next replay, reads the draft.
  // A refresh that fails renews nothing: a sign-in on another origin fails as the network would, and the draft
  // stops as denied rather than retrying for good. One failing while the browser knows it is offline is the
  // network's: the request says offline, and is retried.
  session.renewal ??= session
    .refreshRecord(false)
    .then(
      () => true,
      (error) => {
        // A refusal, or a failure as the network's while online (a sign-in on another origin), renews nothing;
        // the server busy or failing, a body the network cut, or the browser offline, is retried.
        const status = /** @type {{ status?: number }} */ (error)?.status ?? 0;
        const cut = error instanceof NetworkError && error.cause instanceof SyntaxError;
        const transient = status === 429 || status >= 500 || cut || navigator.onLine === false;
        return transient ? Promise.reject(error) : false;
      }
    )
    .finally(() => {
      session.renewal = null;
    });
  return (await session.renewal) && !session.stopped && session.configuration.grant !== grant;
}

/**
 * Reads the form's grant and CSRF tokens again from the action it posts to, and the configuration they sign.
 *
 * @param {DraftSession} session
 * @param {boolean} [pull] whether a replay follows
 */
export async function refreshRecord(session, pull = true) {
  if (session.stopped) return;
  const form = session.form;
  // The action the form posts to answers its grant and CSRF tokens alone (the `X-Collaborate-Refresh` header);
  // a new-record form's action carries the draft key its grant names.
  const response = await reach(() =>
    session.fetcher(form.action, {
      credentials: 'same-origin',
      cache: 'no-store',
      signal: session.abort.signal,
      headers: { Accept: 'application/json', 'X-Collaborate-Refresh': '1' },
    })
  );
  // A transient failure keeps the session; Save retries the refresh.
  if (!response.ok && !response.redirected && ![401, 403, 404].includes(response.status)) {
    throw new HttpError(`Collaborate record refresh: ${response.status}`, response.status);
  }
  // A sign-in page, or a form no longer shared, reads as no configuration.
  // A JSON answer the network cut is the network's failure: offline, the Save retried.
  const refreshed = isAccepted(response)
    ? await response
        .json()
        .catch((error) =>
          response.headers.get('Content-Type')?.includes('json') ? Promise.reject(new NetworkError(error)) : null
        )
    : null;
  if (!refreshed?.configuration) {
    session.halt('denied');
    throw new Error('Collaborate record is unavailable.');
  }
  for (const [name, value] of Object.entries(refreshed.tokens || {})) {
    const current = form.elements.namedItem(name);
    if (current) /** @type {HTMLInputElement} */ (current).value = value;
  }
  await session.refreshConfiguration(refreshed.configuration, pull);
}
