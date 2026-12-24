// Own pages of the host on a non-public host (a backend's draft preview on an internal name), for the stateless route
// only. The address guard refuses every non-public host; an own-page render opens exactly ONE host more, and only when
// BOTH sides agree:
//
//   1. the deployment: RENDER_OWN_PAGE_HOSTS names the host (exact names or IP literals, each with an optional port:
//      `host` opens 80 and 443, `host:port` / `[v6]:port` that port alone; comma-separated, no wildcard), read from the
//      renderer's own environment — a caller never sends an allow-list;
//   2. the backend: the request carries `ownPageToken`, a purpose JWT of mgamadeus/ddd (`JWTPayload` with the purpose
//      OWN_PAGE_TOKEN_PURPOSE, HS256, claim `jwtPurpose`, `expiresAt`) whose claim `url` is exactly the request's URL.
//      The renderer verifies it with the purpose's derived key (RENDER_OWN_PAGE_TOKEN_KEY[_FILE], 64 hex characters =
//      HMAC-SHA256 of `ddd-jwt-purpose:<purpose>` keyed with the backend's APP_SECURITY_JWT_SIGNING_KEY): it can check
//      tokens of this one purpose and nothing else. The backend mints the token only in its own-page call, never for
//      a URL of a conversation, a tool argument or a model.
//
// Where it runs: only on a renderer of RENDER_ROLE=stateless behind the egress proxy (RENDER_EGRESS_PROXY_URL); any
// other combination stops the start. The pod's NetworkPolicy has to let the pod reach the own-page host, and it cannot
// tell one context from another; the egress proxy can: every other context, and every other host and port of the
// own-page context — WebSockets included, which pass no interceptor — go through the proxy, which refuses private
// addresses. Only the granted host on its ports bypasses it.
//
// What the grant opens: the token's host, on the ports of its RENDER_OWN_PAGE_HOSTS entry (the token URL's port must be
// one of them), at the addresses it resolved to when the render started (pinned: a later answer naming another
// address, a connection to another address, is BLOCKED). Loopback, link-local, unspecified, multicast and cloud
// metadata addresses (AWS IPv6 IMDS, Alibaba, Azure WireServer) and NAT64 are never opened. The main document never
// leaves the host (a redirect to another host is REDIRECT_BLOCKED); other hosts of the page's resources stay under the
// public rule. IP literals are compared in their canonical form (WHATWG URL serialisation), so `[FD00:0::5]` and
// `fd00::5` are the same host.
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

/** The ports a RENDER_OWN_PAGE_HOSTS entry without a port opens. */
export const DEFAULT_OWN_PAGE_PORTS = Object.freeze(['80', '443']);

const neverOpened = new net.BlockList();
// unspecified, loopback, link-local (AWS / GCP / Azure IMDS 169.254.169.254), multicast, class E, Azure WireServer,
// Alibaba Cloud metadata
for (const [network, prefix] of [['0.0.0.0', 8], ['127.0.0.0', 8], ['169.254.0.0', 16], ['224.0.0.0', 4], ['240.0.0.0', 4], ['168.63.129.16', 32], ['100.100.100.200', 32]]) {
  neverOpened.addSubnet(network, prefix, 'ipv4');
}
// ::/96 (unspecified, loopback, IPv4-compatible), link-local, multicast, AWS IPv6 IMDS, NAT64 (well-known and local
// use: they translate to an IPv4 address of any range)
for (const [network, prefix] of [['::', 96], ['fe80::', 10], ['ff00::', 8], ['fd00:ec2::254', 128], ['64:ff9b::', 96], ['64:ff9b:1::', 48]]) {
  neverOpened.addSubnet(network, prefix, 'ipv6');
}

/**
 * A host in its canonical form: an IP literal as the WHATWG URL parser writes it (IPv6 compressed, lower case, without
 * brackets; IPv4 dotted), a name lower case without a trailing dot.
 *
 * @param {string} host
 * @returns {string}
 */
export const canonicalHost = host => {
  const bare = String(host ?? '').trim().replace(/^\[|\]$/g, '').toLowerCase().replace(/\.$/, '');
  const family = net.isIP(bare);
  if (family === 0) return bare;
  try {
    return new URL(family === 6 ? `http://[${bare}]/` : `http://${bare}/`).hostname.replace(/^\[|\]$/g, '');
  } catch {
    return bare;
  }
};

/** An address in its canonical form, an IPv4-mapped IPv6 address (dotted or hex) as its IPv4 address. */
export const normaliseAddress = address => {
  const canonical = canonicalHost(address);
  const mapped = canonical.match(/^::ffff:([0-9a-f]{1,4}):([0-9a-f]{1,4})$/);
  if (!mapped) return canonical.replace(/^::ffff:(?=\d+\.\d+\.\d+\.\d+$)/, '');
  const high = Number.parseInt(mapped[1], 16);
  const low = Number.parseInt(mapped[2], 16);
  return `${high >> 8}.${high & 255}.${low >> 8}.${low & 255}`;
};

/** The port a URL is reached on: its own, else its scheme's default (http / ws 80, https / wss 443). */
export const effectivePortOfUrl = parsedUrl => parsedUrl.port || (parsedUrl.protocol === 'https:' || parsedUrl.protocol === 'wss:' ? '443' : '80');

/**
 * @param {string} address
 * @returns {boolean} whether an own page may be reached at this address (not loopback, link-local, unspecified,
 *   multicast, cloud metadata or NAT64)
 */
export const isOpenableOwnPageAddress = address => {
  const bare = normaliseAddress(address);
  const family = net.isIP(bare);
  if (family === 0) return false;
  return !neverOpened.check(bare, family === 6 ? 'ipv6' : 'ipv4');
};

/**
 * @param {string} entry one entry of RENDER_OWN_PAGE_HOSTS: `host`, `host:port`, an IP literal, `[ipv6]:port`
 * @returns {{host: string, ports: string[]}} the canonical host; the entry's port, or 80 and 443 without one
 * @throws {Error} a wildcard, a path, a scheme, a bad port, a loopback / link-local / metadata address or no host
 */
export const parseOwnPageHostEntry = entry => {
  const text = String(entry).trim().toLowerCase();
  if (text.includes('*')) throw new Error(`RENDER_OWN_PAGE_HOSTS: ${JSON.stringify(entry)} — wildcards are not allowed, name each host`);
  const noHost = () => new Error(`RENDER_OWN_PAGE_HOSTS: ${JSON.stringify(entry)} is no host name or IP literal with an optional port (no path or scheme; an IPv6 address with a port in brackets)`);
  let hostText;
  let portText = null;
  const bracketed = text.match(/^\[([^\]]+)\](?::([^:]*))?$/);
  if (bracketed) {
    [, hostText, portText = null] = bracketed;
    if (net.isIP(hostText) !== 6) throw noHost();
  } else if (net.isIP(text) === 6) {
    hostText = text;
  } else {
    const withPort = text.match(/^([^:]+)(?::([^:]*))?$/);
    if (!withPort) throw noHost();
    [, hostText, portText = null] = withPort;
  }
  let ports = [...DEFAULT_OWN_PAGE_PORTS];
  if (portText !== null) {
    if (!/^\d*$/.test(portText)) throw noHost();
    const port = /^\d{1,5}$/.test(portText) ? Number(portText) : 0;
    if (port < 1 || port > 65535) throw new Error(`RENDER_OWN_PAGE_HOSTS: ${JSON.stringify(entry)} has no valid port (1-65535)`);
    ports = [String(port)];
  }
  const host = canonicalHost(hostText);
  if (net.isIP(host) !== 0) {
    if (!isOpenableOwnPageAddress(host)) throw new Error(`RENDER_OWN_PAGE_HOSTS: ${JSON.stringify(entry)} is a loopback, link-local, multicast, metadata or NAT64 address`);
    return { host, ports };
  }
  if (!HOST_NAME_PATTERN.test(host) || host === 'localhost' || host.endsWith('.localhost')) throw noHost();
  return { host, ports };
};

/**
 * The own-page settings of this process: null when neither RENDER_OWN_PAGE_HOSTS nor the key is set. One without the
 * other is a start error (a list without a key would open nothing, a key without a list nothing either: both are a
 * forgotten half). Own pages run only on a renderer of RENDER_ROLE=stateless behind the egress proxy: with the
 * role `all` (sessions in the same pod would share its NetworkPolicy egress to the own-page host) or without
 * RENDER_EGRESS_PROXY_URL (every context and every WebSocket of the pod could reach that host) the start stops.
 *
 * @param {Record<string, string|undefined>} env
 * @returns {{hosts: Map<string, Set<string>>, key: Buffer}|null} hosts: canonical host => the ports it is opened on
 * @throws {Error} half a setting, a malformed host or key, another role, no egress proxy
 */
export const ownPageSettingsFromEnv = (env = process.env) => {
  const rawHosts = String(env.RENDER_OWN_PAGE_HOSTS ?? '').trim();
  const rawKey = secretFromEnvOrFile(env, 'RENDER_OWN_PAGE_TOKEN_KEY');
  if (rawHosts === '' && rawKey === '') return null;
  if (rawHosts === '') throw new Error('RENDER_OWN_PAGE_TOKEN_KEY is set without RENDER_OWN_PAGE_HOSTS: name the hosts of the own pages');
  if (rawKey === '') throw new Error('RENDER_OWN_PAGE_HOSTS is set without RENDER_OWN_PAGE_TOKEN_KEY (or _FILE): the own-page token cannot be checked');
  if (!/^[0-9a-fA-F]{64}$/.test(rawKey)) throw new Error('RENDER_OWN_PAGE_TOKEN_KEY must be the 64 hex characters of the derived purpose key');
  const role = String(env.RENDER_ROLE ?? 'stateless').trim();
  if (role !== 'stateless') {
    throw new Error(`RENDER_OWN_PAGE_HOSTS needs RENDER_ROLE=stateless, not ${JSON.stringify(role)}: own pages run on a stateless renderer of their own, never in a pod that also serves sessions`);
  }
  if (String(env.RENDER_EGRESS_PROXY_URL ?? '').trim() === '') {
    throw new Error('RENDER_OWN_PAGE_HOSTS needs the egress proxy (RENDER_EGRESS_PROXY_URL): without it every context and every WebSocket of the pod could reach the own-page host the NetworkPolicy opens');
  }
  const hosts = new Map();
  for (const entry of rawHosts.split(',').map(value => value.trim()).filter(Boolean)) {
    const { host, ports } = parseOwnPageHostEntry(entry);
    const knownPorts = hosts.get(host) ?? new Set();
    for (const port of ports) knownPorts.add(port);
    hosts.set(host, knownPorts);
  }
  return { hosts, key: Buffer.from(rawKey, 'hex') };
};

/**
 * The http origins of the own-page hosts, for Chrome's `--unsafely-treat-insecure-origin-as-secure` (chromeArguments()):
 * `http://<host>` for port 80, `http://<host>:<port>` for every other granted port, an IPv6 host in brackets. Without
 * them an own page over plain http is no secure context, and Chrome's Local Network Access check refuses its own
 * stylesheets, scripts, fonts and pictures on the private host (the page itself answers 200). An https own page is a
 * secure context already. Only the granted origins: every other page keeps the check.
 *
 * @param {{hosts: Map<string, Set<string>>}|null} ownPage ownPageSettingsFromEnv()
 * @returns {string[]}
 */
export const ownPageSecureOriginsOf = ownPage => {
  if (!ownPage) return [];
  const origins = [];
  for (const [host, ports] of ownPage.hosts) {
    const hostInUrl = net.isIP(host) === 6 ? `[${host}]` : host;
    for (const port of [...ports].sort((first, second) => Number(first) - Number(second))) {
      origins.push(port === '80' ? `http://${hostInUrl}` : `http://${hostInUrl}:${port}`);
    }
  }
  return origins;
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

/** The host of a parsed URL in its canonical form (canonicalHost()). */
export const hostOfUrl = parsedUrl => canonicalHost(parsedUrl.hostname);

/**
 * Whether a request asks for an own page, and the refusal when it may not have one.
 *
 * @param {{url: string, ownPageToken: string|null}} job
 * @param {{hosts: Map<string, Set<string>>, key: Buffer}|null} settings
 * @param {{nowSeconds?: number}} options
 * @returns {{host: string, ports: string[], url: string}|{refusal: string}} the grant (not yet resolved: the host and the
 *   ports its entry opens) or the refusal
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
  const ports = settings.hosts.get(host);
  if (!ports) return { refusal: 'the host is not one of this renderer\'s own-page hosts' };
  if (!ports.has(effectivePortOfUrl(tokenUrl))) return { refusal: 'the port is not one this renderer opens for the own-page host' };
  return { host, ports: [...ports], url: tokenUrl.href };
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
 * The context's proxy option with the granted host reached directly on its ports alone (the egress proxy refuses every
 * private address): Chrome's bypass rule `host:port` matches that port only, so another port of the host — an HTTP
 * request or a WebSocket — still goes to the proxy and is refused there.
 *
 * @param {{bypass: string}} proxyOption contextProxyOption()
 * @param {string} host canonical
 * @param {string[]} ports the grant's ports
 */
export const proxyOptionWithDirectHost = (proxyOption, host, ports) => {
  const bypassHost = host.includes(':') ? `[${host}]` : host;
  return { ...proxyOption, bypass: [proxyOption.bypass, ...ports.map(port => `${bypassHost}:${port}`)].join(',') };
};

/**
 * The /healthz features of the stateless route: `windowValue` (`readWindowValue`: a window property read from the same
 * load as the image, with the `viewport` of the capture), `ownPageHosts` (`ownPageToken`: own pages on the hosts of
 * RENDER_OWN_PAGE_HOSTS; only while it and the token key are set). The hosts themselves are never named there.
 *
 * @param {{hosts: Map<string, Set<string>>}|null} ownPage
 * @returns {string[]}
 */
export const statelessRouteFeatures = ownPage => ['windowValue', ...(ownPage ? ['ownPageHosts'] : [])];
