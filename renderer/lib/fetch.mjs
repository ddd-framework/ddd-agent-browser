// Guarded plain fetch of one file (an asset the page did not load itself, e.g. an og:image). Every hop is checked by
// the address guard, the connect itself goes only to the public addresses that were checked (publicOnlyLookup: all of
// them public, IPv4 first, the next one tried when one cannot be reached), at most 5 redirects, a byte cap and a
// deadline. No cookies, no credentials. guardedStream: the same for a download, as a stream with a cap on the whole
// file, continued at an offset. A failure names its cause (phase, code, family, address).
import fs from 'node:fs';
import http from 'node:http';
import https from 'node:https';
import net from 'node:net';
import { Transform } from 'node:stream';
import { AddressGuard, isProxyEndpoint, publicOnlyLookup } from './guard.mjs';
import { currentEgressTenant } from './egress-proxy.mjs';
import { refererFor } from './referer.mjs';
import { SETTINGS } from './settings.mjs';

const RENDERER_VERSION = JSON.parse(fs.readFileSync(new URL('../package.json', import.meta.url), 'utf8')).version;

/**
 * The User-Agent of a fetch that names none (`/browser/fetch` without `userAgent`), and of the one repeat of a request
 * whose server cut the connection right after a browser's User-Agent arrived: some file servers refuse a browser's
 * name from a client that is no browser (its TLS handshake differs) and let a plainly named client through.
 */
export const RENDERER_USER_AGENT = `Mozilla/5.0 (compatible; ddd-agent-browser-renderer/${RENDERER_VERSION})`;

/** The errors of a server that ends the connection after it read the request, before any answer */
const CUT_AFTER_REQUEST_CODES = new Set(['ECONNRESET', 'EPIPE']);

/** @param {number|string|null|undefined} family */
const familyName = family => (family === 6 || family === 'IPv6' ? 'IPv6' : (family === 4 || family === 'IPv4' ? 'IPv4' : null));

/**
 * Follows one request through its phases (dns, connect, tls, http) and its connect attempts, for the cause of a failure.
 *
 * @param {import('node:http').ClientRequest} request
 * @param {string} protocol `http:` or `https:`
 * @returns {{phase: string, family: string|null, address: string|null, attempts: {address: string, family: string|null, code: string}[]}}
 */
export const watchRequest = (request, protocol) => {
  const progress = { phase: 'dns', family: null, address: null, attempts: [] };
  request.on('socket', socket => {
    if (!socket.connecting && socket.remoteAddress) {
      // a kept-alive connection: already connected
      Object.assign(progress, { phase: 'http', address: socket.remoteAddress, family: familyName(socket.remoteFamily) });
      return;
    }
    socket.on('lookup', error => { if (!error) progress.phase = 'connect'; });
    socket.on('connectionAttempt', (address, port, family) => Object.assign(progress, { phase: 'connect', address, family: familyName(family) }));
    socket.on('connectionAttemptFailed', (address, port, family, error) => progress.attempts.push({ address, family: familyName(family), code: String(error?.code ?? 'UNKNOWN') }));
    socket.on('connectionAttemptTimeout', (address, port, family) => progress.attempts.push({ address, family: familyName(family), code: 'ETIMEDOUT' }));
    socket.on('connect', () => Object.assign(progress, {
      phase: protocol === 'https:' ? 'tls' : 'http',
      address: socket.remoteAddress ?? progress.address,
      family: familyName(socket.remoteFamily) ?? progress.family,
    }));
    socket.on('secureConnect', () => { progress.phase = 'http'; });
  });
  return progress;
};

/**
 * The cause of a failed request: the phase it reached (dns, connect, tls, http), the error code, and the address and
 * family it tried last (for a connect that failed on every address: the last attempt; `tried` counts them).
 *
 * @param {Error & {code?: string, errors?: Error[]}} error
 * @param {ReturnType<typeof watchRequest>} progress
 * @returns {{phase: string, code: string, family: string|null, address: string|null, tried?: number}}
 */
export const describeFailure = (error, progress) => {
  const lastAttempt = progress.attempts.at(-1) ?? null;
  const code = String(error?.code ?? error?.errors?.at(-1)?.code ?? lastAttempt?.code ?? 'UNKNOWN').replace(/[^A-Za-z0-9_]/g, '').slice(0, 40) || 'UNKNOWN';
  // a single address connects without attempt events: the failed system call names the phase
  const phase = progress.phase === 'dns' && (error?.syscall === 'connect' || lastAttempt !== null) ? 'connect' : progress.phase;
  const fromAttempt = phase === 'connect' && lastAttempt !== null;
  const address = fromAttempt ? lastAttempt.address : (progress.address ?? (net.isIP(String(error?.address ?? '')) ? error.address : null));
  return {
    phase,
    code,
    family: fromAttempt ? lastAttempt.family : (progress.family ?? (address ? familyName(net.isIP(address)) : null)),
    address,
    ...(progress.attempts.length > 1 ? { tried: progress.attempts.length } : {}),
  };
};

/**
 * One line of a cause for logs and answers: `connect ECONNREFUSED IPv6 [2001:db8::1] (2 addresses tried)`.
 *
 * @param {{phase: string, code: string, family?: string|null, address?: string|null, tried?: number}|null|undefined} cause
 * @returns {string|null}
 */
export const formatCause = cause => (cause
  ? [cause.phase, cause.code, cause.family ?? null, cause.address ? `[${cause.address}]` : null, cause.tried ? `(${cause.tried} addresses tried)` : null].filter(Boolean).join(' ')
  : null);

/** @param {Record<string, string>} headers */
const userAgentOf = headers => {
  const key = Object.keys(headers).find(name => name.toLowerCase() === 'user-agent');
  return key === undefined ? null : String(headers[key] ?? '');
};

/**
 * The caller's headers with a User-Agent: the caller's own, else RENDERER_USER_AGENT (an empty one counts as none).
 *
 * @param {Record<string, string>} headers
 * @param {string|null} userAgent replaces the caller's (the repeat after a cut connection)
 * @returns {Record<string, string>}
 */
export const withUserAgent = (headers, userAgent = null) => {
  const otherHeaders = Object.fromEntries(Object.entries(headers).filter(([name]) => name.toLowerCase() !== 'user-agent'));
  const callerUserAgent = userAgentOf(headers);
  return { 'User-Agent': userAgent ?? (callerUserAgent ? callerUserAgent : RENDERER_USER_AGENT), ...otherHeaders };
};

/**
 * Whether a hop is asked once more with RENDERER_USER_AGENT: the server cut the connection after it read the request
 * (ECONNRESET / EPIPE in the http phase, no status) while the request carried another User-Agent.
 *
 * @param {{reason: string, statusCode?: number, cause?: {phase: string, code: string}}} answer
 * @param {Record<string, string>} hopHeaders
 */
export const shouldRepeatWithRendererUserAgent = (answer, hopHeaders) => answer.reason === 'FETCH_FAILED'
  && !answer.statusCode && answer.cause?.phase === 'http' && CUT_AFTER_REQUEST_CODES.has(answer.cause.code)
  && userAgentOf(hopHeaders) !== RENDERER_USER_AGENT;

/**
 * The headers of one hop: a Referer is computed again for the hop's address as Chrome does on a redirect
 * (strict-origin-when-cross-origin): a redirect to another host gets only the origin, one from https to http none.
 * Without this, a Referer with the full page address (same origin as the first address) went on to the redirect's host.
 *
 * @param {Record<string, string>} headers the caller's headers (a Referer as computed for the first address)
 * @param {string} hopUrl the address of this hop
 * @returns {Record<string, string>}
 */
export const headersForHop = (headers, hopUrl) => {
  const refererKey = Object.keys(headers).find(name => name.toLowerCase() === 'referer');
  if (refererKey === undefined) return headers;
  const { [refererKey]: referer, ...otherHeaders } = headers;
  const hopReferer = refererFor(referer, hopUrl);
  return hopReferer ? { ...otherHeaders, Referer: hopReferer } : otherHeaders;
};

/**
 * Asks one hop; a connection the server cut right after a foreign User-Agent is asked once more with
 * RENDERER_USER_AGENT (`userAgentRepeated` on the answer).
 *
 * @param {(headers: Record<string, string>) => Promise<object>} ask
 * @param {Record<string, string>} hopHeaders
 */
const askHop = async (ask, hopHeaders) => {
  const headers = withUserAgent(hopHeaders);
  const answer = await ask(headers);
  if (!shouldRepeatWithRendererUserAgent(answer, headers)) return answer;
  const repeated = await ask(withUserAgent(headers, RENDERER_USER_AGENT));
  return { ...repeated, userAgentRepeated: true, ...(repeated.reason !== 'OK' ? {} : { firstCause: answer.cause }) };
};

/** One file of the plain fetch: RENDER_ASSET_MAX_FILE_BYTES (25,000,000); a request may ask for less. */
export const MAX_FETCH_BYTES = SETTINGS.assetMaxFileBytes;

/** The agents of the egress proxy (setEgressFetchAgents(); null: no proxy, the fetch connects itself). */
let egressFetchAgents = null;

/**
 * With the egress proxy every fetch goes through it, with the credential of the caller class whose work runs
 * (currentEgressTenant()); a fetch outside any caller's work is refused, never sent around the proxy.
 *
 * @param {import('./egress-proxy.mjs').EgressFetchAgents|null} agents
 */
export const setEgressFetchAgents = agents => {
  egressFetchAgents = agents;
};

/**
 * The request options every hop shares: the guarded lookup, every checked address tried (IPv4 first), the server
 * certificate verified. Through the egress proxy: the caller's proxy agent instead of the lookup (the connection goes to
 * the proxy's Service; the proxy resolves, checks and pins the host).
 *
 * @param {Function} lookup
 * @param {string} protocol
 * @returns {object}
 * @throws {Error} with the proxy, outside a caller's work (code EGRESS_TENANT)
 */
const hopRequestOptions = (lookup, protocol) => {
  if (egressFetchAgents === null) return { lookup, autoSelectFamily: true, rejectUnauthorized: true };
  const tenant = currentEgressTenant();
  if (tenant === null) throw Object.assign(new Error('a fetch outside a caller\'s work cannot go through the egress proxy'), { code: 'EGRESS_TENANT' });
  const agents = egressFetchAgents.agentsFor(tenant);
  return { agent: protocol === 'https:' ? agents.https : agents.http, rejectUnauthorized: true };
};

/** The error code of a fetch whose connection did not go to the egress proxy although it should have. */
export const EGRESS_BYPASS_CODE = 'EGRESS_BYPASS';

/**
 * With the egress proxy, the connection of a fetch must end at the proxy's endpoint (isProxyEndpoint()): a Node that
 * ignored the agent's `proxyEnv` (older than 24.5.0) would connect to the host itself, around the proxy and with only
 * the guard's own name check. Checked when a plain socket connects and again when the answer arrives (a TLS socket
 * tunnelled through the proxy names the proxy's address too); anything else destroys the request with
 * EGRESS_BYPASS_CODE — fail closed, the body is never read.
 *
 * @param {import('node:http').ClientRequest} request
 * @returns {(socket: import('node:net').Socket|undefined) => boolean} the check of the answer's socket
 */
const enforceProxyRoute = request => {
  const refuse = socket => {
    request.destroy(Object.assign(new Error(`the fetch connected to ${socket?.remoteAddress ?? 'an unknown address'}:${socket?.remotePort ?? '?'}, not to the egress proxy`), { code: EGRESS_BYPASS_CODE }));
    return false;
  };
  request.on('socket', socket => {
    if (!socket.connecting) {
      if (socket.remoteAddress && !isProxyEndpoint(socket.remoteAddress, socket.remotePort)) refuse(socket);
      return;
    }
    socket.once('connect', () => {
      if (!isProxyEndpoint(socket.remoteAddress, socket.remotePort)) refuse(socket);
    });
  });
  return socket => (isProxyEndpoint(socket?.remoteAddress, socket?.remotePort) ? true : refuse(socket));
};

/** The reason of a request error that is no plain failure */
const reasonOfRequestError = error => {
  if (error?.code === 'EBLOCKED') return 'BLOCKED';
  if (error?.code === 'ENOTFOUND' || error?.code === 'ENODATA') return 'UNRESOLVABLE';
  return isCertificateError(error) ? 'TLS_INVALID' : 'FETCH_FAILED';
};

/**
 * The errors of a server certificate Node refuses (expired, self-signed, an incomplete chain, another host's name).
 * The guarded fetch verifies every certificate, like a browser: such a server is refused as TLS_INVALID, never fetched
 * without the check.
 */
export const CERTIFICATE_ERROR_CODES = new Set([
  'CERT_HAS_EXPIRED', 'CERT_NOT_YET_VALID', 'CERT_REVOKED', 'CERT_UNTRUSTED', 'CERT_REJECTED', 'CERT_SIGNATURE_FAILURE',
  'DEPTH_ZERO_SELF_SIGNED_CERT', 'SELF_SIGNED_CERT_IN_CHAIN', 'UNABLE_TO_VERIFY_LEAF_SIGNATURE',
  'UNABLE_TO_GET_ISSUER_CERT', 'UNABLE_TO_GET_ISSUER_CERT_LOCALLY', 'UNABLE_TO_DECRYPT_CERT_SIGNATURE',
  'INVALID_CA', 'PATH_LENGTH_EXCEEDED', 'INVALID_PURPOSE', 'HOSTNAME_MISMATCH', 'ERR_TLS_CERT_ALTNAME_INVALID',
]);

/** @param {Error & {code?: string}} error */
export const isCertificateError = error => CERTIFICATE_ERROR_CODES.has(String(error?.code ?? ''));

/** The outcomes of a guarded fetch that name their cause (phase, code, family, address) */
const OUTCOMES_WITH_CAUSE = new Set(['FETCH_FAILED', 'TIMEOUT', 'TLS_INVALID']);

/**
 * @param {string} url
 * @param {{maxBytes?: number, timeoutMs?: number, maxRedirects?: number, headers?: Record<string, string>, guard?: AddressGuard,
 *   lookup?: Function}} options lookup: the connect's DNS lookup (tests only; the default connects to public addresses only)
 * @returns {Promise<{reason: string, url: string, finalUrl?: string, statusCode?: number, contentType?: string, body?: Buffer,
 *   cause?: {phase: string, code: string, family: string|null, address: string|null}, userAgentRepeated?: boolean}>}
 *   cause: why a FETCH_FAILED, TIMEOUT or TLS_INVALID failed (TLS_INVALID: the server's certificate did not verify)
 */
export const guardedFetch = async (url, { maxBytes = MAX_FETCH_BYTES, timeoutMs = SETTINGS.fetchTimeoutMs, maxRedirects = SETTINGS.fetchMaxRedirects, headers = {}, guard = new AddressGuard(), lookup = publicOnlyLookup } = {}) => {
  const deadline = Date.now() + timeoutMs;
  let currentUrl = url;
  for (let hop = 0; hop <= maxRedirects; hop++) {
    const verdict = await guard.classifyUrl(currentUrl);
    if (verdict === 'LOCAL' || verdict === 'BLOCKED') return { reason: 'BLOCKED', url, finalUrl: currentUrl };
    if (verdict === 'UNRESOLVABLE') return { reason: 'UNRESOLVABLE', url, finalUrl: currentUrl };
    const hopUrl = currentUrl;
    const answer = await askHop(hopHeaders => requestOnce(hopUrl, { maxBytes, headers: hopHeaders, remainingMs: deadline - Date.now(), lookup }), headersForHop(headers, currentUrl));
    if (answer.reason !== 'OK') return { ...answer, url, finalUrl: currentUrl };
    if (answer.statusCode >= 300 && answer.statusCode < 400 && answer.location) {
      currentUrl = new URL(answer.location, currentUrl).href;
      continue;
    }
    if (answer.statusCode >= 400) return { reason: 'HTTP_ERROR', url, finalUrl: currentUrl, statusCode: answer.statusCode };
    return { reason: 'OK', url, finalUrl: currentUrl, statusCode: answer.statusCode, contentType: answer.contentType, body: answer.body, ...(answer.userAgentRepeated ? { userAgentRepeated: true } : {}) };
  }
  return { reason: 'TOO_MANY_REDIRECTS', url, finalUrl: currentUrl };
};

const requestOnce = (url, { maxBytes, headers, remainingMs, lookup }) => new Promise(resolve => {
  if (remainingMs <= 0) {
    resolve({ reason: 'TIMEOUT' });
    return;
  }
  const parsed = new URL(url);
  const client = parsed.protocol === 'https:' ? https : http;
  let connectOptions;
  try {
    connectOptions = hopRequestOptions(lookup, parsed.protocol);
  } catch (error) {
    resolve({ reason: 'FETCH_FAILED', cause: { phase: 'connect', code: String(error.code ?? 'EGRESS'), family: null, address: null } });
    return;
  }
  const request = client.request(parsed, {
    method: 'GET',
    headers: { 'Accept': '*/*', 'Accept-Language': 'de-DE,de;q=0.9,en;q=0.8', ...headers },
    ...connectOptions,
    timeout: remainingMs,
  }, response => {
    if (checkProxyRoute && !checkProxyRoute(response.socket)) {
      resolve({ reason: 'FETCH_FAILED', cause: { phase: 'connect', code: EGRESS_BYPASS_CODE, family: null, address: response.socket?.remoteAddress ?? null } });
      return;
    }
    const statusCode = response.statusCode ?? 0;
    if (statusCode >= 300 && statusCode < 400) {
      response.resume();
      resolve({ reason: 'OK', statusCode, location: response.headers.location });
      return;
    }
    const declared = Number.parseInt(response.headers['content-length'] ?? '', 10);
    if (Number.isFinite(declared) && declared > maxBytes) {
      response.destroy();
      resolve({ reason: 'TOO_LARGE', statusCode });
      return;
    }
    const chunks = [];
    let size = 0;
    response.on('data', chunk => {
      size += chunk.length;
      if (size > maxBytes) {
        response.destroy();
        resolve({ reason: 'TOO_LARGE', statusCode });
        return;
      }
      chunks.push(chunk);
    });
    response.on('end', () => resolve({ reason: 'OK', statusCode, contentType: response.headers['content-type'] ?? null, body: Buffer.concat(chunks) }));
    response.on('error', error => resolve({ reason: 'FETCH_FAILED', statusCode, cause: describeFailure(error, progress) }));
  });
  const checkProxyRoute = connectOptions.agent ? enforceProxyRoute(request) : null;
  const progress = watchRequest(request, parsed.protocol);
  request.on('timeout', () => {
    const cause = describeFailure({ code: 'ETIMEDOUT' }, progress);
    request.destroy();
    resolve({ reason: 'TIMEOUT', cause });
  });
  request.on('error', error => {
    const reason = reasonOfRequestError(error);
    resolve({ reason, ...(OUTCOMES_WITH_CAUSE.has(reason) ? { cause: describeFailure(error, progress) } : {}) });
  });
  request.end();
});

/**
 * Guarded fetch of one file as a stream, for downloads: the same address guard on every hop and the same bound connect
 * as guardedFetch, with a cap on the whole file (`maxBytes`, counted from byte 0: an `offset` counts as held). A file
 * whose announced size (Content-Length, or the total of a Content-Range) is over the cap is `TOO_LARGE` before a byte
 * of its body is read; a file without an announced size is cut at the cap while it streams: the stream delivers the
 * bytes up to the cap and then fails with the code `TOO_LARGE` (`answer.isOverCap()` says so), the source connection is
 * aborted. `offset` continues an interrupted transfer: the request asks for the rest (Range); a server that answers the
 * whole file instead has its first `offset` bytes skipped here, so the stream always starts at `offset`.
 * `idleTimeoutMs` ends a transfer that stops moving; there is no deadline for the whole file.
 *
 * @param {string} url
 * @param {{offset?: number, maxBytes?: number, idleTimeoutMs?: number, maxRedirects?: number, headers?: Record<string, string>,
 *   guard?: AddressGuard, lookup?: Function}} options maxBytes: default RENDER_FETCH_MAX_BYTES; lookup: the connect's
 *   DNS lookup (tests only; the default connects to public addresses only)
 * @returns {Promise<{reason: string, url: string, finalUrl?: string, statusCode?: number, contentType?: string|null,
 *   totalSize?: number|null, maxBytes?: number, stream?: import('node:stream').Readable, abort?: () => void,
 *   isOverCap?: () => boolean, cause?: object, userAgentRepeated?: boolean}>}
 */
export const guardedStream = async (url, { offset = 0, maxBytes = SETTINGS.fetchMaxBytes, idleTimeoutMs = 30_000, maxRedirects = 5, headers = {}, guard = new AddressGuard(), lookup = publicOnlyLookup } = {}) => {
  if (offset > maxBytes) return { reason: 'TOO_LARGE', url, finalUrl: url, maxBytes, totalSize: null };
  let currentUrl = url;
  for (let hop = 0; hop <= maxRedirects; hop++) {
    const verdict = await guard.classifyUrl(currentUrl);
    if (verdict === 'LOCAL' || verdict === 'BLOCKED') return { reason: 'BLOCKED', url, finalUrl: currentUrl };
    if (verdict === 'UNRESOLVABLE') return { reason: 'UNRESOLVABLE', url, finalUrl: currentUrl };
    const hopUrl = currentUrl;
    const answer = await askHop(hopHeaders => openStream(hopUrl, { offset, headers: hopHeaders, idleTimeoutMs, lookup }), headersForHop(headers, currentUrl));
    if (answer.reason !== 'OK') return { ...answer, url, finalUrl: currentUrl };
    if (answer.statusCode >= 300 && answer.statusCode < 400 && answer.location) {
      currentUrl = new URL(answer.location, currentUrl).href;
      continue;
    }
    if (answer.statusCode >= 400) {
      answer.response.resume();
      return { reason: answer.statusCode === 416 ? 'OUT_OF_RANGE' : 'HTTP_ERROR', url, finalUrl: currentUrl, statusCode: answer.statusCode };
    }
    const { response } = answer;
    const partial = answer.statusCode === 206;
    const declared = Number.parseInt(response.headers['content-length'] ?? '', 10);
    const rangeTotal = Number.parseInt(String(response.headers['content-range'] ?? '').split('/')[1] ?? '', 10);
    const totalSize = partial ? (Number.isFinite(rangeTotal) ? rangeTotal : null) : (Number.isFinite(declared) ? declared : null);
    // the whole file's size as far as it is announced: the total, else what a partial answer still brings
    const announcedSize = totalSize ?? (partial && Number.isFinite(declared) ? offset + declared : null);
    if (announcedSize !== null && announcedSize > maxBytes) {
      response.destroy();
      return { reason: 'TOO_LARGE', url, finalUrl: currentUrl, statusCode: answer.statusCode, totalSize: announcedSize, maxBytes };
    }
    const cap = capStream(maxBytes, offset, () => response.destroy());
    const source = partial || offset === 0 ? response : response.pipe(skipBytes(offset));
    source.on('error', error => cap.destroy(error));
    return {
      reason: 'OK', url, finalUrl: currentUrl, statusCode: answer.statusCode,
      contentType: response.headers['content-type'] ?? null, totalSize, maxBytes,
      stream: source.pipe(cap),
      abort: () => response.destroy(),
      isOverCap: () => cap.overCap,
      ...(answer.userAgentRepeated ? { userAgentRepeated: true } : {}),
    };
  }
  return { reason: 'TOO_MANY_REDIRECTS', url, finalUrl: currentUrl };
};

/**
 * @param {number} maxBytes the cap of the whole file
 * @param {number} heldBytes bytes the caller holds already (the offset)
 * @param {() => void} abortSource ends the source connection
 * @returns {import('node:stream').Transform & {overCap: boolean}} Passes the bytes up to the cap; the first byte over it
 *   aborts the source and fails the stream with the code TOO_LARGE (the bytes up to the cap are delivered before)
 */
export const capStream = (maxBytes, heldBytes, abortSource) => {
  let held = heldBytes;
  const cap = new Transform({
    transform(chunk, encoding, callback) {
      if (cap.overCap) {
        callback();
        return;
      }
      if (held + chunk.length <= maxBytes) {
        held += chunk.length;
        callback(null, chunk);
        return;
      }
      cap.overCap = true;
      const allowed = Math.max(0, maxBytes - held);
      held = maxBytes;
      if (allowed > 0) cap.push(chunk.subarray(0, allowed));
      abortSource();
      // after the allowed bytes: the readable side ends, the caller reads overCap (an error would drop the bytes)
      cap.push(null);
      callback();
    },
  });
  cap.overCap = false;
  return cap;
};

/**
 * @param {number} count
 * @returns {import('node:stream').Transform} Drops the first `count` bytes
 */
const skipBytes = count => {
  let left = count;
  return new Transform({
    transform(chunk, encoding, callback) {
      if (left >= chunk.length) {
        left -= chunk.length;
        callback();
        return;
      }
      const rest = chunk.subarray(left);
      left = 0;
      callback(null, rest);
    },
  });
};

const openStream = (url, { offset, headers, idleTimeoutMs, lookup }) => new Promise(resolve => {
  const parsed = new URL(url);
  const client = parsed.protocol === 'https:' ? https : http;
  let connectOptions;
  try {
    connectOptions = hopRequestOptions(lookup, parsed.protocol);
  } catch (error) {
    resolve({ reason: 'FETCH_FAILED', cause: { phase: 'connect', code: String(error.code ?? 'EGRESS'), family: null, address: null } });
    return;
  }
  const request = client.request(parsed, {
    method: 'GET',
    headers: { 'Accept': '*/*', 'Accept-Language': 'de-DE,de;q=0.9,en;q=0.8', ...(offset > 0 ? { 'Range': `bytes=${offset}-` } : {}), ...headers },
    ...connectOptions,
    timeout: idleTimeoutMs,
  }, response => {
    if (checkProxyRoute && !checkProxyRoute(response.socket)) {
      resolve({ reason: 'FETCH_FAILED', cause: { phase: 'connect', code: EGRESS_BYPASS_CODE, family: null, address: response.socket?.remoteAddress ?? null } });
      return;
    }
    const statusCode = response.statusCode ?? 0;
    if (statusCode >= 300 && statusCode < 400) {
      response.resume();
      resolve({ reason: 'OK', statusCode, location: response.headers.location });
      return;
    }
    resolve({ reason: 'OK', statusCode, response });
  });
  const checkProxyRoute = connectOptions.agent ? enforceProxyRoute(request) : null;
  const progress = watchRequest(request, parsed.protocol);
  request.on('timeout', () => {
    const cause = describeFailure({ code: 'ETIMEDOUT' }, progress);
    request.destroy(Object.assign(new Error('idle timeout'), { code: 'ETIMEDOUT' }));
    resolve({ reason: 'TIMEOUT', cause });
  });
  request.on('error', error => {
    const reason = error.code === 'ETIMEDOUT' ? 'TIMEOUT' : reasonOfRequestError(error);
    resolve({ reason, ...(OUTCOMES_WITH_CAUSE.has(reason) ? { cause: describeFailure(error, progress) } : {}) });
  });
  request.end();
});
