// Forwarding of one session request to the pod that holds the session (or, for a create, to a pod with room). The
// target is an address of the peer table and the configured peer port: nothing the caller sent decides where the bytes
// go. Every forward opens its own TCP connection (no pool: a pod that died must not leave a stale socket behind), sends
// a fresh header set and relays the answer unbuffered (screenshots, file packets of 8 MB).
import http from 'node:http';
import { pipeline } from 'node:stream';

export const CONNECT_TIMEOUT_MS = 2000;
/** Longer than every session action's deadline (capture 180 s) plus the queue in front of it. */
export const IDLE_TIMEOUT_MS = 240_000;
export const RETRY_DELAY_MS = 250;
/**
 * Set by a pod in its shutdown phase on its `SESSION_GONE (podGone)` answer of the peer port: the forwarding pod drops
 * it from its table as if its port were closed.
 */
export const CLOSING_HEADER = 'x-render-closing';

/**
 * @param {import('node:http').IncomingMessage} upstream The holder's answer
 * @returns {boolean} The holder is in its shutdown phase (its sessions are gone)
 */
export const isAnswerOfAClosingPod = upstream => upstream?.headers?.[CLOSING_HEADER] === '1';
/** Answers the owner may give that a relay keeps. */
const RELAYED_HEADERS = ['content-type', 'content-length', 'retry-after'];
/** Errors that mean nobody listens at the address (any more). */
const CONNECT_ERRORS = new Set(['ECONNREFUSED', 'EHOSTUNREACH', 'ENETUNREACH', 'EHOSTDOWN', 'ECONNECT_TIMEOUT', 'EADDRNOTAVAIL']);

/**
 * One attempt: connect, send the body, wait for the answer's headers.
 *
 * @param {{address: string, port: number, path: string, headers: Record<string, string>, body: Buffer, connectTimeoutMs: number, idleTimeoutMs: number}} target
 * @returns {Promise<{kind: 'response', upstream: import('node:http').IncomingMessage, request: import('node:http').ClientRequest}
 *   | {kind: 'unreachable', code: string} | {kind: 'timeout'} | {kind: 'broken', code: string}>}
 */
const attempt = ({ address, port, path, headers, body, connectTimeoutMs, idleTimeoutMs, signal }) =>
  new Promise(resolve => {
    let connected = false;
    let settled = false;
    const settle = outcome => {
      if (settled) return;
      settled = true;
      clearTimeout(connectTimer);
      resolve(outcome);
    };
    const request = http.request({
      host: address,
      port,
      path,
      method: 'POST',
      agent: false,
      headers: { ...headers, 'Content-Length': String(body.length), Connection: 'close' },
    });
    const connectTimer = setTimeout(() => {
      request.destroy(Object.assign(new Error('connect timeout'), { code: 'ECONNECT_TIMEOUT' }));
    }, connectTimeoutMs);
    request.on('socket', socket => {
      const onConnect = () => {
        connected = true;
        clearTimeout(connectTimer);
        request.setTimeout(idleTimeoutMs, () => {
          request.destroy(Object.assign(new Error('idle timeout'), { code: 'EIDLE_TIMEOUT' }));
        });
      };
      if (socket.connecting) socket.once('connect', onConnect);
      else onConnect();
    });
    const onAbort = () => request.destroy(Object.assign(new Error('the caller went away'), { code: 'ECALLER_GONE' }));
    signal?.addEventListener('abort', onAbort, { once: true });
    request.on('response', upstream => {
      signal?.removeEventListener('abort', onAbort);
      settle({ kind: 'response', upstream, request });
    });
    request.on('error', error => {
      signal?.removeEventListener('abort', onAbort);
      const code = error.code ?? 'EUNKNOWN';
      if (!connected && (CONNECT_ERRORS.has(code) || code === 'ECONNRESET')) settle({ kind: 'unreachable', code });
      else if (code === 'EIDLE_TIMEOUT') settle({ kind: 'timeout' });
      else settle({ kind: 'broken', code });
    });
    request.end(body);
  });

/**
 * Sends a request to a peer's internal port.
 *
 * @param {{address: string, port: number, path: string, headers: Record<string, string>, body: Buffer,
 *   attempts?: number, connectTimeoutMs?: number, idleTimeoutMs?: number, retryDelayMs?: number, signal?: AbortSignal}} target
 *   attempts: 2 for a session request (one retry after a connect failure), 1 for a placement try
 * @returns {Promise<{kind: 'response', upstream: import('node:http').IncomingMessage, request: import('node:http').ClientRequest}
 *   | {kind: 'unreachable', code: string} | {kind: 'timeout'} | {kind: 'broken', code: string} | {kind: 'aborted'}>}
 */
export const sendToPeer = async ({ attempts = 2, connectTimeoutMs = CONNECT_TIMEOUT_MS, idleTimeoutMs = IDLE_TIMEOUT_MS, retryDelayMs = RETRY_DELAY_MS, signal = null, ...target }) => {
  let outcome = null;
  for (let index = 0; index < attempts; index++) {
    if (signal?.aborted) return { kind: 'aborted' };
    if (index > 0) await new Promise(resolve => setTimeout(resolve, retryDelayMs));
    outcome = await attempt({ ...target, connectTimeoutMs, idleTimeoutMs, signal });
    if (signal?.aborted) {
      if (outcome.kind === 'response') outcome.request.destroy();
      return { kind: 'aborted' };
    }
    if (outcome.kind !== 'unreachable') return outcome;
  }
  return outcome;
};

/**
 * Relays an upstream answer to the caller: status, Content-Type, Content-Length, Retry-After, then the body as it comes.
 * A caller that goes away destroys the upstream request; an upstream that breaks mid-body cuts the caller's answer.
 *
 * @param {import('node:http').IncomingMessage} upstream
 * @param {import('node:http').ClientRequest} request
 * @param {import('node:http').ServerResponse} response
 * @returns {Promise<'ok'|'aborted'|'brokenBody'>}
 */
export const relayResponse = (upstream, request, response) =>
  new Promise(resolve => {
    const headers = {};
    for (const name of RELAYED_HEADERS) if (upstream.headers[name] !== undefined) headers[name] = upstream.headers[name];
    // whichever side failed first: tearing down one side makes the other fail too
    let cause = null;
    upstream.once('aborted', () => { cause ??= 'brokenBody'; });
    upstream.once('error', () => { cause ??= 'brokenBody'; });
    response.once('close', () => {
      if (!response.writableFinished) cause ??= 'aborted';
    });
    response.writeHead(upstream.statusCode ?? 502, headers);
    pipeline(upstream, response, error => {
      if (!error) return resolve('ok');
      request.destroy();
      response.destroy();
      resolve(cause ?? 'aborted');
    });
  });

/**
 * Ties the upstream request to the caller's connection until the answer's headers arrive: a caller that goes away
 * before then aborts the upstream request (afterwards relayResponse's pipeline does it).
 *
 * @param {import('node:http').ServerResponse} response
 * @returns {AbortSignal}
 */
export const callerGoneSignal = response => {
  const controller = new AbortController();
  response.once('close', () => {
    if (!response.writableFinished) controller.abort();
  });
  return controller.signal;
};
