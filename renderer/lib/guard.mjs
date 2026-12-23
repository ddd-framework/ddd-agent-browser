// Address guard of the renderer: every request a page makes (and every redirect hop) must go to the PUBLIC internet,
// on the ports the NetworkPolicy lets out (80 and 443). Defense in depth next to the NetworkPolicy (which has a startup
// window while a pod starts, and which never applies to loopback inside the pod) and the URL guard of the calling
// application.
//
// Chrome resolves a host again itself, so a DNS answer that changes between this check and Chrome's connect
// (rebinding) is not stopped by the name check alone. Three layers close that:
//   1. the port rule: only 80 and 443 (the default ports of http, https, ws, wss) — nothing in the pod listens there,
//      so a host rebound to loopback or to a peer pod reaches no renderer port (8080, 8081);
//   2. the verdict of a host is kept for VERDICT_TTL_MS only, then resolved again;
//   3. the address Chrome actually connected to (`remoteIPAddress` of the response, `serverAddr()` in Firefox) is checked
//      again when the answer arrives (checkConnectedEndpoint()): a non-public one blocks the host for the rest of the
//      render or session, and the caller throws the document away (main frame: BLOCKED, a frame: about:blank).
import net from 'node:net';
import dns from 'node:dns/promises';
import { canonicalHost, effectivePortOfUrl, normaliseAddress } from './own-page.mjs';

const blockedRanges = new net.BlockList();
for (const [network, prefix] of [
  ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8], ['169.254.0.0', 16], ['172.16.0.0', 12],
  ['192.0.0.0', 24], ['192.0.2.0', 24], ['192.168.0.0', 16], ['198.18.0.0', 15], ['198.51.100.0', 24],
  ['203.0.113.0', 24], ['224.0.0.0', 4], ['240.0.0.0', 4],
  // Azure's WireServer (platform metadata and VM provisioning on port 80): public by its range, named on its own
  ['168.63.129.16', 32],
]) {
  blockedRanges.addSubnet(network, prefix, 'ipv4');
}
for (const [network, prefix] of [
  // ::/96 holds ::, ::1 and the deprecated IPv4-compatible addresses (::127.0.0.1)
  // 64:ff9b:1::/48 is the local-use NAT64 prefix (RFC 8215: may translate to private IPv4), 2002::/16 6to4 (deprecated;
  // embeds an IPv4 address of any range)
  // ::ffff:0:0:0/96 the IPv4-translated addresses (SIIT), fec0::/10 the deprecated site-local range, 2001::/23 the IETF
  // protocol assignments with Teredo (2001::/32, which embeds an IPv4 address of any range)
  ['::', 96], ['::ffff:0:0:0', 96], ['fc00::', 7], ['fe80::', 10], ['fec0::', 10], ['ff00::', 8], ['2001::', 23],
  ['2001:db8::', 32], ['100::', 64], ['64:ff9b::', 96], ['64:ff9b:1::', 48], ['2002::', 16],
]) {
  blockedRanges.addSubnet(network, prefix, 'ipv6');
}

/** Extra blocked addresses from the environment (the cluster's own public IPs), comma-separated IPs or CIDRs. */
for (const entry of (process.env.RENDER_BLOCKED_ADDRESSES ?? '').split(',').map(value => value.trim()).filter(Boolean)) {
  const [address, prefix] = entry.split('/');
  const family = net.isIPv6(address) ? 'ipv6' : 'ipv4';
  if (prefix) blockedRanges.addSubnet(address, Number(prefix), family);
  else blockedRanges.addAddress(address, family);
}

/**
 * Host names the integration tests serve their fixture pages under (RENDER_TEST_FIXTURE_HOSTS). Only names under the
 * reserved top-level domain `.test` are honoured: they never exist on the public internet, so the switch cannot open
 * a real address. Everything else, including the fixture server's own IP, stays guarded.
 */
export const FIXTURE_HOSTS = new Set((process.env.RENDER_TEST_FIXTURE_HOSTS ?? '')
  .split(',').map(value => value.trim().toLowerCase()).filter(value => /^[a-z0-9.-]+\.test$/.test(value)));

/**
 * The egress proxy's endpoint (setProxyEndpoint(), from the server's start when the proxy is configured): through the
 * proxy every answer comes from the proxy's own address and port, and the proxy checked and pinned the real one. Any
 * other remote address then means a request went around the proxy, and is blocked.
 */
const proxyEndpoint = { addresses: null, port: null };

/**
 * @param {{addresses: Set<string>, port: number}|null} endpoint null: no proxy
 */
export const setProxyEndpoint = endpoint => {
  proxyEndpoint.addresses = endpoint ? new Set([...endpoint.addresses].map(address => address.toLowerCase())) : null;
  proxyEndpoint.port = endpoint ? String(endpoint.port) : null;
};

/**
 * Whether a connection went to the egress proxy's own endpoint (an address of its Service on its port). Without a
 * proxy endpoint set this is false: a caller that expects the proxy fails closed.
 *
 * @param {string|undefined|null} address the socket's remote address
 * @param {number|string|undefined|null} port the socket's remote port
 * @returns {boolean}
 */
export const isProxyEndpoint = (address, port) => {
  if (proxyEndpoint.addresses === null) return false;
  const bareAddress = String(address ?? '').replace(/^\[|\]$/g, '').toLowerCase().replace(/^::ffff:(?=\d+\.\d+\.\d+\.\d+$)/, '');
  if (bareAddress === '' || port === undefined || port === null || port === '') return false;
  return (proxyEndpoint.addresses.has(bareAddress) || proxyEndpoint.addresses.has(`::ffff:${bareAddress}`)) && String(port) === proxyEndpoint.port;
};

/** The schemes a page may load besides http(s) (they never reach the network). */
const LOCAL_SCHEMES = new Set(['data:', 'blob:', 'about:']);

/**
 * The ports a page may reach: the ones the NetworkPolicy lets out. `URL` drops a scheme's default port, so `''` is
 * 80 for http / ws and 443 for https / wss; 80 and 443 are allowed under either scheme.
 */
export const ALLOWED_PORTS = new Set(['', '80', '443']);

/** How long the verdict on a host holds before the host is resolved again (a session lives for minutes). */
export const VERDICT_TTL_MS = 30_000;

/**
 * @param {string} port The port of a URL (`URL#port`: '' for the scheme's default) or of a connection
 * @returns {boolean} Whether a page may reach it
 */
export const isAllowedPort = port => ALLOWED_PORTS.has(String(port ?? ''));

/**
 * @param {string} address An IPv4 or IPv6 address
 * @returns {boolean} Whether the address is routable on the public internet
 */
export const isPublicAddress = address => {
  const family = net.isIP(address);
  if (family === 0) return false;
  if (family === 6) {
    const lower = address.toLowerCase();
    // IPv4-mapped (::ffff:a.b.c.d) and NAT64 (64:ff9b::a.b.c.d): judge the embedded IPv4 address
    const embedded = lower.match(/^(?:::ffff:)(\d+\.\d+\.\d+\.\d+)$/);
    if (embedded) return isPublicAddress(embedded[1]);
    if (lower.startsWith('::ffff:')) return false;
    return !blockedRanges.check(address, 'ipv6');
  }
  return !blockedRanges.check(address, 'ipv4');
};

/** An address in its canonical form, IPv4-mapped IPv6 as IPv4 (the pinned addresses of an own page). */
const normaliseGuardAddress = normaliseAddress;

/** The host of a parsed URL without IPv6 brackets and without a trailing dot. */
const hostOfUrl = parsedUrl => parsedUrl.hostname.replace(/^\[|\]$/g, '').replace(/\.$/, '');

/**
 * One guard per render or session: the verdict of a host is kept for VERDICT_TTL_MS (a page asks for the same hosts
 * again and again), then the host is resolved again.
 */
export class AddressGuard {
  /**
   * @param {Function} lookup the resolver (tests stub it)
   * @param {{verdictTtlMs?: number, now?: () => number, allowedPorts?: Set<string>|null}} options allowedPorts: null
   *   allows every port (only the unit tests, whose servers listen on a free port)
   */
  constructor(lookup = dns.lookup, { verdictTtlMs = VERDICT_TTL_MS, now = Date.now, allowedPorts = ALLOWED_PORTS, ownPageGrant = null } = {}) {
    this.lookup = lookup;
    // an own page of the host (lib/own-page.mjs): ONE host, the ports of its entry and the addresses pinned when the
    // render started
    this.ownPageGrant = ownPageGrant
      ? {
        host: canonicalHost(ownPageGrant.host),
        ports: new Set([...ownPageGrant.ports].map(String)),
        addresses: new Set([...ownPageGrant.addresses].map(normaliseGuardAddress)),
      }
      : null;
    this.allowedPorts = allowedPorts;
    this.verdictTtlMs = verdictTtlMs;
    this.now = now;
    this.verdictsByHost = new Map();
    // hosts whose connection went to a non-public address: blocked for the life of this guard (one render or session)
    this.reboundHosts = new Set();
  }

  /**
   * @param {string} url Any URL a page loads
   * @returns {Promise<'PUBLIC'|'LOCAL'|'BLOCKED'|'UNRESOLVABLE'>} PUBLIC/LOCAL may load, the others are refused
   */
  async classifyUrl(url) {
    let parsedUrl;
    try {
      parsedUrl = new URL(url);
    } catch {
      return 'BLOCKED';
    }
    if (LOCAL_SCHEMES.has(parsedUrl.protocol)) return 'LOCAL';
    if (parsedUrl.protocol !== 'http:' && parsedUrl.protocol !== 'https:') return 'BLOCKED';
    const host = hostOfUrl(parsedUrl);
    if (host === '') return 'BLOCKED';
    if (this.isOwnPageHost(host)) return this.classifyOwnPageUrl(host, effectivePortOfUrl(parsedUrl));
    const isFixtureHost = FIXTURE_HOSTS.has(host.toLowerCase());
    if (!isFixtureHost && !this.isPortAllowed(parsedUrl.port)) return 'BLOCKED';
    if (this.reboundHosts.has(host.toLowerCase())) return 'BLOCKED';
    const cached = this.verdictsByHost.get(host);
    if (cached && this.now() - cached.at < this.verdictTtlMs) return cached.verdict;
    const verdict = this.classifyHost(host);
    this.verdictsByHost.set(host, { verdict, at: this.now() });
    if (this.verdictsByHost.size > 500) this.verdictsByHost.delete(this.verdictsByHost.keys().next().value);
    return verdict;
  }

  /** @param {string} host without brackets */
  isOwnPageHost(host) {
    return this.ownPageGrant !== null && canonicalHost(host) === this.ownPageGrant.host;
  }

  /**
   * The granted own-page host: only on the ports of its entry, and every address it resolves to NOW among the pinned
   * ones (a host that turns to another address during the render is blocked for the rest of it).
   *
   * @param {string} host
   * @param {string} port the effective port (the scheme's default when the URL names none)
   * @returns {Promise<'PUBLIC'|'BLOCKED'|'UNRESOLVABLE'>}
   */
  async classifyOwnPageUrl(host, port) {
    const lowerHost = host.toLowerCase();
    if (this.reboundHosts.has(lowerHost)) return 'BLOCKED';
    if (!this.ownPageGrant.ports.has(String(port ?? ''))) return 'BLOCKED';
    if (net.isIP(host)) return this.ownPageGrant.addresses.has(normaliseGuardAddress(host)) ? 'PUBLIC' : 'BLOCKED';
    const cached = this.verdictsByHost.get(lowerHost);
    if (cached && this.now() - cached.at < this.verdictTtlMs) return cached.verdict;
    let verdict;
    try {
      const addresses = await this.lookup(host, { all: true, verbatim: true });
      verdict = Array.isArray(addresses) && addresses.length > 0
        ? (addresses.every(entry => this.ownPageGrant.addresses.has(normaliseGuardAddress(entry.address))) ? 'PUBLIC' : 'BLOCKED')
        : 'UNRESOLVABLE';
    } catch (error) {
      verdict = error?.code === 'ENOTFOUND' || error?.code === 'ENODATA' ? 'UNRESOLVABLE' : 'BLOCKED';
    }
    this.verdictsByHost.set(lowerHost, { verdict, at: this.now() });
    return verdict;
  }

  /** @param {string|number} port */
  isPortAllowed(port) {
    return this.allowedPorts === null || this.allowedPorts.has(String(port ?? ''));
  }

  /**
   * A WebSocket address: ws / wss are judged like http / https (same hosts, same ports).
   *
   * @param {string} url
   * @returns {Promise<'PUBLIC'|'BLOCKED'|'UNRESOLVABLE'>}
   */
  async classifyWebSocketUrl(url) {
    let parsedUrl;
    try {
      parsedUrl = new URL(url);
    } catch {
      return 'BLOCKED';
    }
    if (parsedUrl.protocol !== 'ws:' && parsedUrl.protocol !== 'wss:') return 'BLOCKED';
    // the default port moves with the scheme (ws 80 → http 80, wss 443 → https 443)
    const httpUrl = `${parsedUrl.protocol === 'wss:' ? 'https:' : 'http:'}//${parsedUrl.host}${parsedUrl.pathname}`;
    const verdict = await this.classifyUrl(httpUrl);
    return verdict === 'LOCAL' ? 'BLOCKED' : verdict;
  }

  /**
   * The address a connection actually went to (the response's remote address and port), checked again: the request
   * check resolved the name on its own, Chrome resolved it once more. A non-public address or a port other than 80 /
   * 443 blocks the host for the rest of this guard's life. An answer without an address (cache, service worker, data)
   * is not judged.
   *
   * @param {{url: string, address?: string|null, port?: number|string|null}} endpoint
   * @returns {'PUBLIC'|'BLOCKED'|'UNKNOWN'}
   */
  checkConnectedEndpoint({ url, address, port }) {
    let parsedUrl;
    try {
      parsedUrl = new URL(url);
    } catch {
      return 'UNKNOWN';
    }
    if (parsedUrl.protocol !== 'http:' && parsedUrl.protocol !== 'https:') return 'UNKNOWN';
    const host = hostOfUrl(parsedUrl);
    if (FIXTURE_HOSTS.has(host.toLowerCase())) return 'PUBLIC';
    const bareAddress = String(address ?? '').replace(/^\[|\]$/g, '');
    if (bareAddress === '' || net.isIP(bareAddress) === 0) return 'UNKNOWN';
    const portText = port === null || port === undefined || port === '' ? '' : String(port);
    if (this.isOwnPageHost(host)) {
      // reached directly (never through the egress proxy): only a pinned address on one of the grant's ports
      const portAllowed = portText === '' || this.ownPageGrant.ports.has(portText);
      if (this.ownPageGrant.addresses.has(normaliseGuardAddress(bareAddress)) && portAllowed) return 'PUBLIC';
      this.reboundHosts.add(host.toLowerCase());
      this.verdictsByHost.delete(host.toLowerCase());
      return 'BLOCKED';
    }
    if (proxyEndpoint.addresses !== null) {
      // through the egress proxy: only the proxy's own endpoint is expected, the proxy judged the real address
      if (proxyEndpoint.addresses.has(bareAddress.toLowerCase()) && portText === proxyEndpoint.port) return 'PUBLIC';
      this.reboundHosts.add(host.toLowerCase());
      this.verdictsByHost.delete(host);
      return 'BLOCKED';
    }
    if (isPublicAddress(bareAddress) && (portText === '' || this.isPortAllowed(portText))) return 'PUBLIC';
    this.reboundHosts.add(host.toLowerCase());
    this.verdictsByHost.delete(host);
    return 'BLOCKED';
  }

  /**
   * @param {string} host A host name or IP literal
   * @returns {Promise<'PUBLIC'|'BLOCKED'|'UNRESOLVABLE'>}
   */
  async classifyHost(host) {
    if (net.isIP(host)) return isPublicAddress(host) ? 'PUBLIC' : 'BLOCKED';
    const lowerHost = host.toLowerCase();
    if (FIXTURE_HOSTS.has(lowerHost)) return 'PUBLIC';
    if (lowerHost === 'localhost' || lowerHost.endsWith('.localhost') || lowerHost.endsWith('.local')
      || lowerHost.endsWith('.internal') || lowerHost.endsWith('.cluster.local') || lowerHost.endsWith('.svc') || !lowerHost.includes('.')) {
      return 'BLOCKED';
    }
    let addresses;
    try {
      addresses = await this.lookup(host, { all: true, verbatim: true });
    } catch (error) {
      return error?.code === 'ENOTFOUND' || error?.code === 'ENODATA' ? 'UNRESOLVABLE' : 'BLOCKED';
    }
    if (!Array.isArray(addresses) || addresses.length === 0) return 'UNRESOLVABLE';
    return addresses.every(entry => isPublicAddress(entry.address)) ? 'PUBLIC' : 'BLOCKED';
  }
}

/**
 * The addresses of one host in the order a connect tries them: IPv4 before IPv6, each family in the resolver's order. A
 * host with both A and AAAA records is reached over IPv4 first, so a pod without an IPv6 route (an IPv4-only egress)
 * never starts with an address it cannot reach; an IPv6-only host keeps its addresses.
 *
 * @param {{address: string, family: number}[]} addresses
 * @returns {{address: string, family: number}[]}
 */
export const orderAddressesForConnect = addresses => [
  ...addresses.filter(entry => entry.family !== 6),
  ...addresses.filter(entry => entry.family === 6),
];

/**
 * A `lookup` for node:http(s) that refuses non-public answers at connect time: the address that is checked is the
 * address that is connected to, so a DNS answer cannot change between the check and the connect. Every address the
 * host resolves to must be public (one private address refuses the host); the connect gets all of them, IPv4 first
 * (orderAddressesForConnect), and with `autoSelectFamily` (set by the fetch) tries the next checked address when one
 * cannot be reached (ENETUNREACH, EHOSTUNREACH, ECONNREFUSED, a connect that does not answer within 250 ms).
 *
 * @param {(hostname: string, options: object) => Promise<{address: string, family: number}[]>} resolve the resolver
 *   (tests stub it; the default is the system resolver)
 * @returns {(hostname: string, options: object, callback: Function) => void}
 */
export const createPublicOnlyLookup = (resolve = dns.lookup) => (hostname, options, callback) => {
  const wantsAll = options?.all === true;
  // `hints` stays the caller's (Node sends ADDRCONFIG: no AAAA answer on a host without any IPv6 address)
  Promise.resolve(resolve(hostname, { ...options, all: true, verbatim: true }))
    .then(addresses => {
      const allowed = FIXTURE_HOSTS.has(String(hostname).toLowerCase())
        ? addresses
        : addresses.filter(entry => isPublicAddress(entry.address));
      if (allowed.length === 0 || allowed.length !== addresses.length) {
        callback(Object.assign(new Error(`${hostname} resolves to a non-public address`), { code: 'EBLOCKED' }));
        return;
      }
      const ordered = orderAddressesForConnect(allowed);
      if (wantsAll) callback(null, ordered);
      else callback(null, ordered[0].address, ordered[0].family);
    })
    .catch(error => callback(error));
};

/** The connect lookup of every guarded fetch: the system resolver, public addresses only, IPv4 first. */
export const publicOnlyLookup = createPublicOnlyLookup();
