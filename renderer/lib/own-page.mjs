// Own pages of the host on a non-public host (a backend's draft preview on an internal name), for the stateless route
// only. The address guard refuses every non-public host; an own-page render opens exactly ONE host more, and only when
// BOTH sides agree:
//
//   1. the deployment: RENDER_OWN_PAGE_HOSTS names the host (exact names or IP literals, comma-separated, no wildcard),
//      read from the renderer's own environment — a caller never sends an allow-list;
//   2. the backend: the request carries `ownPageToken`, a purpose JWT of mgamadeus/ddd (`JWTPayload` with the purpose
//      OWN_PAGE_TOKEN_PURPOSE, HS256, claim `jwtPurpose`, `expiresAt`) whose claim `url` is exactly the request's URL.
//      The renderer verifies it with the purpose's derived key (RENDER_OWN_PAGE_TOKEN_KEY[_FILE], 64 hex characters =
//      HMAC-SHA256 of `ddd-jwt-purpose:<purpose>` keyed with the backend's APP_SECURITY_JWT_SIGNING_KEY): it can check
//      tokens of this one purpose and nothing else. The backend mints the token only in its own-page call, never for
//      a URL of a conversation, a tool argument or a model.
//
// What the grant opens: the token's host, on the token URL's port (or 80 / 443), at the addresses it resolved to when
// the render started (pinned: a later answer naming another address, a connection to another address, is BLOCKED).
// Loopback, link-local, unspecified and multicast addresses are never opened (the pod itself, cloud metadata). The main
// document never leaves the host (a redirect to another host is REDIRECT_BLOCKED); other hosts of the page's resources
// stay under the public rule. With the egress proxy the context reaches this one host directly (proxy bypass), so the
// pod's NetworkPolicy must let it reach the host's address and port.
import crypto from 'node:crypto';
import dns from 'node:dns/promises';
import net from 'node:net';
import { secretFromEnvOrFile } from './secret-files.mjs';

/** The purpose of an own-page token (the backend's `BrowserRendererContract::OWN_PAGE_TOKEN_PURPOSE`). */
export const OWN_PAGE_TOKEN_PURPOSE = 'agentbrowser.own-page';

/** The claim naming a purpose token's purpose (Core's `JWTPayload::PURPOSE_CLAIM`). */
export const PURPOSE_CLAIM = 'jwtPurpose';

/** A longer token is refused unread (Core's `JWTPayload::PURPOSE_MAX_JWT_LENGTH`). */
export const OWN_PAGE_TOKEN_MAX_LENGTH = 4096;

/** The longest validity a token may still have: a token minted for longer is refused (a render takes seconds). */
export const OWN_PAGE_TOKEN_MAX_REMAINING_SECONDS = 900;

/** The page reason of a refused own-page request. */
export const OWN_PAGE_REFUSED = 'OWN_PAGE_REFUSED';

const HOST_NAME_PATTERN = /^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/;

const neverOpened = new net.BlockList();
for (const [network, prefix] of [['0.0.0.0', 8], ['127.0.0.0', 8], ['169.254.0.0', 16], ['224.0.0.0', 4], ['240.0.0.0', 4], ['168.63.129.16', 32]]) {
  neverOpened.addSubnet(network, prefix, 'ipv4');
}
for (const [network, prefix] of [['::', 96], ['fe80::', 10], ['ff00::', 8]]) {
  neverOpened.addSubnet(network, prefix, 'ipv6');
}

/** An address without brackets, IPv4-mapped IPv6 as IPv4, lower case. */
export const normaliseAddress = address => String(address ?? '').replace(/^\[|\]$/g, '').toLowerCase().replace(/^::ffff:(?=\d+\.\d+\.\d+\.\d+$)/, '');

/**
 * @param {string} address
 * @returns {boolean} whether an own page may be reached at this address (not loopback, link-local, unspecified, multicast)
 */
export const isOpenableOwnPageAddress = address => {
  const bare = normaliseAddress(address);
  const family = net.isIP(bare);
  if (family === 0) return false;
  return !neverOpened.check(bare, family === 6 ? 'ipv6' : 'ipv4');
};

/**
 * @param {string} entry one entry of RENDER_OWN_PAGE_HOSTS
 * @returns {string} the host, lower case
 * @throws {Error} a wildcard, a port, a path or no host name / IP literal
 */
export const normaliseOwnPageHostEntry = entry => {
  const host = String(entry).trim().toLowerCase().replace(/^\[|\]$/g, '').replace(/\.$/, '');
  if (host.includes('*')) throw new Error(`RENDER_OWN_PAGE_HOSTS: ${JSON.stringify(entry)} — wildcards are not allowed, name each host`);
  if (net.isIP(host) !== 0) {
    if (!isOpenableOwnPageAddress(host)) throw new Error(`RENDER_OWN_PAGE_HOSTS: ${JSON.stringify(entry)} is a loopback, link-local or multicast address`);
    return host;
  }
  if (!HOST_NAME_PATTERN.test(host) || host === 'localhost' || host.endsWith('.localhost')) {
    throw new Error(`RENDER_OWN_PAGE_HOSTS: ${JSON.stringify(entry)} is no host name (no port, path or scheme)`);
  }
  return host;
};

/**
 * The own-page settings of this process: null when neither RENDER_OWN_PAGE_HOSTS nor the key is set. One without the
 * other is a start error (a list without a key would open nothing, a key without a list nothing either: both are a
 * forgotten half).
 *
 * @param {Record<string, string|undefined>} env
 * @returns {{hosts: Set<string>, key: Buffer}|null}
 * @throws {Error} half a setting, a malformed host or key
 */
export const ownPageSettingsFromEnv = (env = process.env) => {
  const rawHosts = String(env.RENDER_OWN_PAGE_HOSTS ?? '').trim();
  const rawKey = secretFromEnvOrFile(env, 'RENDER_OWN_PAGE_TOKEN_KEY');
  if (rawHosts === '' && rawKey === '') return null;
  if (rawHosts === '') throw new Error('RENDER_OWN_PAGE_TOKEN_KEY is set without RENDER_OWN_PAGE_HOSTS: name the hosts of the own pages');
  if (rawKey === '') throw new Error('RENDER_OWN_PAGE_HOSTS is set without RENDER_OWN_PAGE_TOKEN_KEY (or _FILE): the own-page token cannot be checked');
  if (!/^[0-9a-fA-F]{64}$/.test(rawKey)) throw new Error('RENDER_OWN_PAGE_TOKEN_KEY must be the 64 hex characters of the derived purpose key');
  const hosts = new Set(rawHosts.split(',').map(entry => entry.trim()).filter(Boolean).map(normaliseOwnPageHostEntry));
  return { hosts, key: Buffer.from(rawKey, 'hex') };
};

const base64UrlDecode = segment => {
  if (!/^[A-Za-z0-9_-]*$/.test(segment)) return null;
  return Buffer.from(segment, 'base64url');
};

const parseJsonSegment = segment => {
  const bytes = base64UrlDecode(segment);
  if (bytes === null) return null;
  try {
    const value = JSON.parse(bytes.toString('utf8'));
    return value && typeof value === 'object' && !Array.isArray(value) ? value : null;
  } catch {
    return null;
  }
};

/**
 * The claims of a valid own-page token, else null: HS256 only (`none` and every other algorithm refused), the
 * signature compared in constant time, the purpose claim exactly OWN_PAGE_TOKEN_PURPOSE, an integer `expiresAt` in the
 * future and at most OWN_PAGE_TOKEN_MAX_REMAINING_SECONDS ahead, a string `url`.
 *
 * @param {unknown} token
 * @param {Buffer} key the derived purpose key
 * @param {{nowSeconds?: number}} options
 * @returns {{url: string, expiresAt: number}|null}
 */
export const verifyOwnPageToken = (token, key, { nowSeconds = Math.floor(Date.now() / 1000) } = {}) => {
  if (typeof token !== 'string' || token === '' || token.length > OWN_PAGE_TOKEN_MAX_LENGTH) return null;
  const segments = token.split('.');
  if (segments.length !== 3) return null;
  const [headerSegment, payloadSegment, signatureSegment] = segments;
  const header = parseJsonSegment(headerSegment);
  if (!header || header.alg !== 'HS256' || (header.typ !== undefined && header.typ !== 'JWT') || header.crit !== undefined) return null;
  const signature = base64UrlDecode(signatureSegment);
  if (signature === null || signature.length !== 32) return null;
  const expected = crypto.createHmac('sha256', key).update(`${headerSegment}.${payloadSegment}`).digest();
  if (!crypto.timingSafeEqual(signature, expected)) return null;
  const claims = parseJsonSegment(payloadSegment);
  if (!claims || claims[PURPOSE_CLAIM] !== OWN_PAGE_TOKEN_PURPOSE) return null;
  if (!Number.isInteger(claims.expiresAt) || claims.expiresAt < nowSeconds || claims.expiresAt > nowSeconds + OWN_PAGE_TOKEN_MAX_REMAINING_SECONDS) return null;
  if (typeof claims.url !== 'string' || claims.url === '' || claims.url.length > 2048) return null;
  return { url: claims.url, expiresAt: claims.expiresAt };
};

/** The host of a parsed URL without IPv6 brackets and without a trailing dot, lower case. */
export const hostOfUrl = parsedUrl => parsedUrl.hostname.replace(/^\[|\]$/g, '').replace(/\.$/, '').toLowerCase();

/**
 * Whether a request asks for an own page, and the refusal when it may not have one.
 *
 * @param {{url: string, ownPageToken: string|null}} job
 * @param {{hosts: Set<string>, key: Buffer}|null} settings
 * @param {{nowSeconds?: number}} options
 * @returns {{host: string, port: string, url: string}|{refusal: string}} the grant (not yet resolved) or the refusal
 */
export const checkOwnPageRequest = (job, settings, options = {}) => {
  if (settings === null) return { refusal: 'this renderer opens no own pages (RENDER_OWN_PAGE_HOSTS unset)' };
  const claims = verifyOwnPageToken(job.ownPageToken, settings.key, options);
  if (claims === null) return { refusal: 'the own-page token is invalid, expired or of another purpose' };
  let tokenUrl;
  try {
    tokenUrl = new URL(claims.url);
  } catch {
    return { refusal: 'the own-page token names no URL' };
  }
  if (tokenUrl.href !== job.url) return { refusal: 'the own-page token names another URL' };
  const host = hostOfUrl(tokenUrl);
  if (!settings.hosts.has(host)) return { refusal: 'the host is not one of this renderer\'s own-page hosts' };
  return { host, port: tokenUrl.port, url: tokenUrl.href };
};

/**
 * The addresses the granted host resolves to, pinned for the render: every one must be openable (one loopback or
 * link-local address refuses the host).
 *
 * @param {string} host
 * @param {Function} lookup dns.lookup (tests stub it)
 * @returns {Promise<{addresses: Set<string>}|{refusal: string}>}
 */
export const resolveOwnPageAddresses = async (host, lookup = dns.lookup) => {
  let entries;
  if (net.isIP(host) !== 0) {
    entries = [{ address: host }];
  } else {
    try {
      entries = await lookup(host, { all: true, verbatim: true });
    } catch (error) {
      return { refusal: `the own-page host does not resolve (${error?.code ?? 'error'})`, unresolvable: true };
    }
  }
  if (!Array.isArray(entries) || entries.length === 0) return { refusal: 'the own-page host does not resolve', unresolvable: true };
  const addresses = new Set(entries.map(entry => normaliseAddress(entry.address)));
  if ([...addresses].some(address => !isOpenableOwnPageAddress(address))) return { refusal: 'the own-page host resolves to a loopback, link-local or multicast address' };
  return { addresses };
};

/**
 * The context's proxy option with the granted host reached directly (the egress proxy refuses every private address).
 *
 * @param {{bypass: string}} proxyOption contextProxyOption()
 * @param {string} host
 */
export const proxyOptionWithDirectHost = (proxyOption, host) => ({ ...proxyOption, bypass: `${proxyOption.bypass},${host.includes(':') ? `[${host}]` : host}` });

/**
 * The /healthz features of the stateless route: `windowValue` (`readWindowValue`: a window property read from the same
 * load as the image, with the `viewport` of the capture), `ownPageHosts` (`ownPageToken`: own pages on the hosts of
 * RENDER_OWN_PAGE_HOSTS; only while it and the token key are set). The hosts themselves are never named there.
 *
 * @param {{hosts: Set<string>}|null} ownPage
 * @returns {string[]}
 */
export const statelessRouteFeatures = ownPage => ['windowValue', ...(ownPage ? ['ownPageHosts'] : [])];
