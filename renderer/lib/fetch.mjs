// Guarded plain fetch of one file (an asset the page did not load itself, e.g. an og:image). Every hop is checked by
// the address guard, the connect itself goes only to the public address that was checked (publicOnlyLookup), at most
// 5 redirects, a byte cap and a deadline. No cookies, no credentials. guardedStream: the same for a download, as a
// stream without a size limit, continued at an offset.
import http from 'node:http';
import https from 'node:https';
import { Transform } from 'node:stream';
import { AddressGuard, publicOnlyLookup } from './guard.mjs';
import { refererFor } from './referer.mjs';
import { SETTINGS } from './settings.mjs';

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

/** One file of the plain fetch: RENDER_ASSET_MAX_FILE_BYTES (25,000,000); a request may ask for less. */
export const MAX_FETCH_BYTES = SETTINGS.assetMaxFileBytes;

/**
 * @param {string} url
 * @param {{maxBytes?: number, timeoutMs?: number, maxRedirects?: number, headers?: Record<string, string>, guard?: AddressGuard,
 *   lookup?: Function}} options lookup: the connect's DNS lookup (tests only; the default connects to public addresses only)
 * @returns {Promise<{reason: string, url: string, finalUrl?: string, statusCode?: number, contentType?: string, body?: Buffer}>}
 */
export const guardedFetch = async (url, { maxBytes = MAX_FETCH_BYTES, timeoutMs = SETTINGS.fetchTimeoutMs, maxRedirects = SETTINGS.fetchMaxRedirects, headers = {}, guard = new AddressGuard(), lookup = publicOnlyLookup } = {}) => {
  const deadline = Date.now() + timeoutMs;
  let currentUrl = url;
  for (let hop = 0; hop <= maxRedirects; hop++) {
    const verdict = await guard.classifyUrl(currentUrl);
    if (verdict === 'LOCAL' || verdict === 'BLOCKED') return { reason: 'BLOCKED', url, finalUrl: currentUrl };
    if (verdict === 'UNRESOLVABLE') return { reason: 'UNRESOLVABLE', url, finalUrl: currentUrl };
    const answer = await requestOnce(currentUrl, { maxBytes, headers: headersForHop(headers, currentUrl), remainingMs: deadline - Date.now(), lookup });
    if (answer.reason !== 'OK') return { ...answer, url, finalUrl: currentUrl };
    if (answer.statusCode >= 300 && answer.statusCode < 400 && answer.location) {
      currentUrl = new URL(answer.location, currentUrl).href;
      continue;
    }
    if (answer.statusCode >= 400) return { reason: 'HTTP_ERROR', url, finalUrl: currentUrl, statusCode: answer.statusCode };
    return { reason: 'OK', url, finalUrl: currentUrl, statusCode: answer.statusCode, contentType: answer.contentType, body: answer.body };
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
  const request = client.request(parsed, {
    method: 'GET',
    headers: { 'Accept': '*/*', 'Accept-Language': 'de-DE,de;q=0.9,en;q=0.8', ...headers },
    lookup,
    timeout: remainingMs,
    rejectUnauthorized: false,
  }, response => {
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
    response.on('error', () => resolve({ reason: 'FETCH_FAILED', statusCode }));
  });
  request.on('timeout', () => {
    request.destroy();
    resolve({ reason: 'TIMEOUT' });
  });
  request.on('error', error => resolve({ reason: error.code === 'EBLOCKED' ? 'BLOCKED' : (error.code === 'ENOTFOUND' ? 'UNRESOLVABLE' : 'FETCH_FAILED') }));
  request.end();
});

/**
 * Guarded fetch of one file as a stream, without a size limit, for downloads: the same address guard on every hop and
 * the same bound connect as guardedFetch. `offset` continues an interrupted transfer: the request asks for the rest
 * (Range); a server that answers the whole file instead has its first `offset` bytes skipped here, so the stream always
 * starts at `offset`. `idleTimeoutMs` ends a transfer that stops moving; there is no deadline for the whole file.
 *
 * @param {string} url
 * @param {{offset?: number, idleTimeoutMs?: number, maxRedirects?: number, headers?: Record<string, string>, guard?: AddressGuard,
 *   lookup?: Function}} options lookup: the connect's DNS lookup (tests only; the default connects to public addresses only)
 * @returns {Promise<{reason: string, url: string, finalUrl?: string, statusCode?: number, contentType?: string|null,
 *   totalSize?: number|null, stream?: import('node:stream').Readable, abort?: () => void}>}
 */
export const guardedStream = async (url, { offset = 0, idleTimeoutMs = 30_000, maxRedirects = 5, headers = {}, guard = new AddressGuard(), lookup = publicOnlyLookup } = {}) => {
  let currentUrl = url;
  for (let hop = 0; hop <= maxRedirects; hop++) {
    const verdict = await guard.classifyUrl(currentUrl);
    if (verdict === 'LOCAL' || verdict === 'BLOCKED') return { reason: 'BLOCKED', url, finalUrl: currentUrl };
    if (verdict === 'UNRESOLVABLE') return { reason: 'UNRESOLVABLE', url, finalUrl: currentUrl };
    const answer = await openStream(currentUrl, { offset, headers: headersForHop(headers, currentUrl), idleTimeoutMs, lookup });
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
    return {
      reason: 'OK', url, finalUrl: currentUrl, statusCode: answer.statusCode,
      contentType: response.headers['content-type'] ?? null, totalSize,
      stream: partial || offset === 0 ? response : response.pipe(skipBytes(offset)),
      abort: () => response.destroy(),
    };
  }
  return { reason: 'TOO_MANY_REDIRECTS', url, finalUrl: currentUrl };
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
  const request = client.request(parsed, {
    method: 'GET',
    headers: { 'Accept': '*/*', 'Accept-Language': 'de-DE,de;q=0.9,en;q=0.8', ...(offset > 0 ? { 'Range': `bytes=${offset}-` } : {}), ...headers },
    lookup,
    timeout: idleTimeoutMs,
    rejectUnauthorized: false,
  }, response => {
    const statusCode = response.statusCode ?? 0;
    if (statusCode >= 300 && statusCode < 400) {
      response.resume();
      resolve({ reason: 'OK', statusCode, location: response.headers.location });
      return;
    }
    resolve({ reason: 'OK', statusCode, response });
  });
  request.on('timeout', () => {
    request.destroy(Object.assign(new Error('idle timeout'), { code: 'ETIMEDOUT' }));
    resolve({ reason: 'TIMEOUT' });
  });
  request.on('error', error => resolve({ reason: error.code === 'EBLOCKED' ? 'BLOCKED' : (error.code === 'ENOTFOUND' ? 'UNRESOLVABLE' : (error.code === 'ETIMEDOUT' ? 'TIMEOUT' : 'FETCH_FAILED')) }));
  request.end();
});
