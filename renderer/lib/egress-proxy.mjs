// The egress proxy of the renderer (browser-egress-proxy, egress-proxy/ of this package): when configured, it is the
// only way out of the pod. Every browser context gets its own proxy credential (a context id signed with a key the
// proxy shares), Chrome answers the proxy's 407 with it from its own network stack, for plain http and CONNECT alike,
// and the proxy resolves, checks and pins every address, refuses loopback, private and cluster addresses and counts
// each caller's bytes. Loopback and link-local are not bypassed (`<-loopback>`): they reach the proxy, which refuses
// them. The renderer's own fetches (assets, files, downloads) go through it with a credential of their caller class.
// No fallback: without a working proxy the renderer does not start (runEgressSelfTest()).
//
// Credential (the proxy's README has the same text): username `v1.<tenant>.<contextId>.<expiresAt>`, password
// base64url(HMAC-SHA256(signingKey, `v1|<tenant>|<contextId>|<expiresAt>`)), signingKey = HMAC-SHA256(baseKey,
// `ddd-egress-proxy:context-credential`) — the base key is only HMAC input, derived per purpose like Core's purpose
// tokens. In 1.1.0 the tenant is the caller class.
import { AsyncLocalStorage } from 'node:async_hooks';
import crypto from 'node:crypto';
import dns from 'node:dns/promises';
import http from 'node:http';
import https from 'node:https';
import net from 'node:net';
import { isProxyEndpoint } from './guard.mjs';
import { readSharedSecretFileBytes } from './secret-files.mjs';

/** What the signing key of context credentials is derived for. */
export const CREDENTIAL_KEY_PURPOSE = 'ddd-egress-proxy:context-credential';
export const CREDENTIAL_VERSION = 'v1';
/** The bypass list of every proxy setting: nothing bypasses the proxy, loopback and link-local included. */
export const PROXY_BYPASS = '<-loopback>';
/** The host the proxy answers itself (never resolved, `.invalid` exists nowhere). */
export const SELF_TEST_HOST = 'selftest.egress-proxy.invalid';
/** The body of every refusal of the proxy (blocked, unresolvable, port, refused). */
export const PROXY_REFUSAL_BODY = 'egress refused';
const MINIMUM_BASE_KEY_BYTES = 32;
const MINIMUM_CONTROL_TOKEN_BYTES = 16;
const TENANT_PATTERN = /^[a-z0-9][a-z0-9-]{0,62}$/;
/** How long a credential of the renderer's own fetches lives, and when it is renewed. */
export const FETCH_CREDENTIAL_SECONDS = 3600;
/** How long the credential of a stateless render's context lives (lib/renderer.mjs). */
export const RENDER_CONTEXT_CREDENTIAL_SECONDS = 15 * 60;
/** What a session context's credential lives beyond the session's maximum age (lib/session/session.mjs). */
export const SESSION_CREDENTIAL_EXTRA_SECONDS = 300;
/**
 * The first Node release whose http.Agent honours `proxyEnv` (Node's http docs, `new Agent()` history: "v24.5.0: Add
 * support for proxyEnv"). An older Node ignores the option without an error and connects to the host itself.
 */
export const MINIMUM_NODE_VERSION_FOR_PROXY_ENV = '24.5.0';
/** How often revocations that did not reach every proxy replica are sent again. */
export const REVOCATION_RETRY_INTERVAL_MS = 30_000;
const FETCH_CREDENTIAL_RENEW_SECONDS = 300;

/**
 * @param {string} version e.g. `24.22.2`
 * @returns {boolean} whether this Node honours `proxyEnv` on http.Agent
 */
export const supportsAgentProxyEnv = (version = process.versions.node) => {
  const [major, minor] = String(version).split('.').map(part => Number.parseInt(part, 10));
  const [minimumMajor, minimumMinor] = MINIMUM_NODE_VERSION_FOR_PROXY_ENV.split('.').map(Number);
  return major > minimumMajor || (major === minimumMajor && minor >= minimumMinor);
};

const urlFromEnv = (env, name, { required }) => {
  const raw = String(env[name] ?? '').trim();
  if (raw === '') {
    if (required) throw new Error(`${name} is required with RENDER_EGRESS_PROXY_URL`);
    return null;
  }
  let parsed;
  try {
    parsed = new URL(raw);
  } catch {
    throw new Error(`${name} must be an http URL with host and port, not ${JSON.stringify(raw)}`);
  }
  if (parsed.protocol !== 'http:' || parsed.hostname === '' || parsed.port === '' || parsed.username || parsed.password || (parsed.pathname !== '/' && parsed.pathname !== '')) {
    throw new Error(`${name} must be http://<host>:<port> (no credentials, no path), not ${JSON.stringify(raw)}`);
  }
  return parsed;
};

/**
 * The derived signing key.
 *
 * @param {Buffer|string} baseKey
 * @returns {Buffer}
 */
export const deriveSigningKey = baseKey => crypto.createHmac('sha256', baseKey).update(CREDENTIAL_KEY_PURPOSE).digest();

/**
 * The egress proxy settings, or null when RENDER_EGRESS_PROXY_URL is unset (no proxy: the pod's NetworkPolicy is the
 * only egress fence, as before 1.1.0).
 *
 * - `RENDER_EGRESS_PROXY_URL`: `http://<host>:<port>` of the proxy (its Service);
 * - `RENDER_EGRESS_PROXY_KEY_FILE`: the base key shared with the proxy, at least 32 bytes (the variable
 *   `RENDER_EGRESS_PROXY_KEY` itself is refused: it would stay in /proc/<pid>/environ);
 * - `RENDER_EGRESS_PROXY_CONTROL_URL`: `http://<host>:<port>` of the proxy's control port, a headless Service so a
 *   revocation reaches every replica;
 * - `RENDER_EGRESS_PROXY_CONTROL_TOKEN_FILE`: its Bearer token (the variable itself is refused as well).
 *
 * Node must be MINIMUM_NODE_VERSION_FOR_PROXY_ENV or later (the renderer's own fetches use http.Agent `proxyEnv`).
 *
 * @param {Record<string, string|undefined>} env
 * @returns {{server: string, host: string, port: number, signingKey: Buffer, controlUrl: URL, controlToken: string}|null}
 * @throws {Error} an incomplete or invalid setting (a start error, never a silent start without the proxy)
 */
export const egressProxySettingsFromEnv = (env = process.env, { nodeVersion = process.versions.node } = {}) => {
  const proxyUrl = urlFromEnv(env, 'RENDER_EGRESS_PROXY_URL', { required: false });
  if (proxyUrl === null) {
    for (const name of ['RENDER_EGRESS_PROXY_KEY', 'RENDER_EGRESS_PROXY_KEY_FILE', 'RENDER_EGRESS_PROXY_CONTROL_URL', 'RENDER_EGRESS_PROXY_CONTROL_TOKEN', 'RENDER_EGRESS_PROXY_CONTROL_TOKEN_FILE']) {
      if (String(env[name] ?? '').trim() !== '') throw new Error(`${name} is set but RENDER_EGRESS_PROXY_URL is not: set both or neither`);
    }
    return null;
  }
  if (!supportsAgentProxyEnv(nodeVersion)) {
    throw new Error(`the egress proxy needs Node ${MINIMUM_NODE_VERSION_FOR_PROXY_ENV} or later (this is ${nodeVersion}): an older Node ignores the proxy of the renderer's own fetches`);
  }
  // the proxy's key and control token only as files: a variable stays readable in /proc/<pid>/environ for the life of
  // the process, whatever the renderer deletes from process.env
  for (const name of ['RENDER_EGRESS_PROXY_KEY', 'RENDER_EGRESS_PROXY_CONTROL_TOKEN']) {
    if (String(env[name] ?? '').trim() !== '') throw new Error(`${name} is refused: set ${name}_FILE (a mounted Secret); a secret in a variable stays readable in /proc/<pid>/environ`);
  }
  // both read as the proxy reads its copies: raw bytes, only trailing CR / LF removed (readSharedSecretFileBytes())
  const sharedSecretBytes = name => {
    const file = String(env[name] ?? '').trim();
    if (file === '') throw new Error(`${name} is required with RENDER_EGRESS_PROXY_URL`);
    return readSharedSecretFileBytes(file, name);
  };
  const baseKey = sharedSecretBytes('RENDER_EGRESS_PROXY_KEY_FILE');
  if (baseKey.length < MINIMUM_BASE_KEY_BYTES) throw new Error(`RENDER_EGRESS_PROXY_KEY_FILE must hold at least ${MINIMUM_BASE_KEY_BYTES} bytes`);
  const controlUrl = urlFromEnv(env, 'RENDER_EGRESS_PROXY_CONTROL_URL', { required: true });
  const controlTokenBytes = sharedSecretBytes('RENDER_EGRESS_PROXY_CONTROL_TOKEN_FILE');
  if (controlTokenBytes.length < MINIMUM_CONTROL_TOKEN_BYTES) throw new Error(`RENDER_EGRESS_PROXY_CONTROL_TOKEN_FILE must hold at least ${MINIMUM_CONTROL_TOKEN_BYTES} bytes`);
  // latin1: Node writes a header string byte for byte, so the proxy compares the file's own bytes
  const controlToken = controlTokenBytes.toString('latin1');
  return {
    server: `http://${proxyUrl.host}`,
    host: proxyUrl.hostname.replace(/^\[|\]$/g, ''),
    port: Number(proxyUrl.port),
    signingKey: deriveSigningKey(baseKey),
    controlUrl,
    controlToken,
  };
};

/**
 * @param {Buffer} signingKey
 * @param {{tenant: string, contextId: string, expiresAt: number}} fields
 * @returns {string} the password of the credential
 */
export const signCredential = (signingKey, { tenant, contextId, expiresAt }) => crypto
  .createHmac('sha256', signingKey).update(`${CREDENTIAL_VERSION}|${tenant}|${contextId}|${expiresAt}`).digest('base64url');

/**
 * A new credential for one browser context (or for one caller class's own fetches).
 *
 * @param {{signingKey: Buffer}} settings
 * @param {{tenant: string, lifetimeSeconds: number, now?: number}} options
 * @returns {{tenant: string, contextId: string, expiresAt: number, username: string, password: string}}
 */
export const createContextCredential = ({ signingKey }, { tenant, lifetimeSeconds, now = Date.now() }) => {
  if (!TENANT_PATTERN.test(tenant)) throw new Error(`the egress tenant ${JSON.stringify(tenant)} is no valid name (a-z, 0-9, -)`);
  const contextId = crypto.randomBytes(16).toString('hex');
  const expiresAt = Math.floor(now / 1000) + Math.max(60, Math.ceil(lifetimeSeconds));
  return { tenant, contextId, expiresAt, username: `${CREDENTIAL_VERSION}.${tenant}.${contextId}.${expiresAt}`, password: signCredential(signingKey, { tenant, contextId, expiresAt }) };
};

/**
 * The `proxy` option of `browser.newContext()` for one credential.
 *
 * @param {{server: string}} settings
 * @param {{username: string, password: string}} credential
 * @returns {{server: string, username: string, password: string, bypass: string}}
 */
export const contextProxyOption = ({ server }, { username, password }) => ({ server, username, password, bypass: PROXY_BYPASS });

/**
 * Tells every replica of the proxy that a credential is dead (its context closed): the control URL's host is resolved
 * to all its addresses (a headless Service) and each gets the revocation. Defence in depth: the credential lives only in
 * Chrome's network stack of a closed context and expires anyway; a failure is logged, never thrown.
 *
 * @param {{controlUrl: URL, controlToken: string}} settings
 * @param {{contextId: string, expiresAt: number, tenant: string}} credential
 * @param {{log?: Function, lookup?: Function, request?: Function}} options
 * @returns {Promise<{sent: number, failed: number}>}
 */
export const revokeContextCredential = async ({ controlUrl, controlToken }, { contextId, expiresAt, tenant }, { log = () => {}, lookup = dns.lookup, request = http.request } = {}) => {
  const host = controlUrl.hostname.replace(/^\[|\]$/g, '');
  let addresses;
  try {
    addresses = net.isIP(host) ? [{ address: host }] : await lookup(host, { all: true });
  } catch (error) {
    log('warn', 'egress credential not revoked: the proxy control host does not resolve', { tenant, error: String(error.code ?? error.message ?? error) });
    return { sent: 0, failed: 1 };
  }
  const body = JSON.stringify({ contextId, expiresAt });
  const outcomes = await Promise.all(addresses.map(({ address }) => new Promise(resolve => {
    const outgoing = request({
      host: address, port: Number(controlUrl.port), method: 'POST', path: '/revocations', timeout: 5000,
      headers: { 'Content-Type': 'application/json', 'Content-Length': Buffer.byteLength(body), Authorization: `Bearer ${controlToken}`, Host: controlUrl.host },
    }, response => {
      response.resume();
      resolve(response.statusCode === 204);
    });
    outgoing.on('timeout', () => outgoing.destroy(new Error('timeout')));
    outgoing.on('error', () => resolve(false));
    outgoing.end(body);
  })));
  const failed = outcomes.filter(ok => !ok).length;
  if (failed > 0) log('warn', 'egress credential not revoked on every proxy replica', { tenant, failed, replicas: addresses.length });
  return { sent: outcomes.length - failed, failed };
};

/**
 * Revocations that did not reach every replica the control host named (a replica restarting, a timeout): sent again
 * every REVOCATION_RETRY_INTERVAL_MS to every replica the host names then, until one round reaches all of them or the
 * credential expired. A replica that starts after a revocation reached all the others never learns it: the credential
 * stays valid there until its expiry (it lives only in the closed context's network stack).
 */
export class PendingRevocations {
  /**
   * @param {{now?: () => number, revoke?: Function}} options revoke: revokeContextCredential() (tests stub it)
   */
  constructor({ now = Date.now, revoke = revokeContextCredential } = {}) {
    this.now = now;
    this.revoke = revoke;
    this.byContext = new Map();
  }

  /** @param {{contextId: string, expiresAt: number, tenant: string}} credential */
  add(credential) {
    this.byContext.set(credential.contextId, credential);
  }

  /** @returns {number} */
  count() {
    return this.byContext.size;
  }

  /**
   * One round: expired ones are dropped, the others sent again; a revocation that reached every replica leaves.
   *
   * @param {{controlUrl: URL, controlToken: string}} settings
   * @param {{log?: Function}} options
   * @returns {Promise<{retried: number, done: number, expired: number}>}
   */
  async retry(settings, { log = () => {} } = {}) {
    let expired = 0;
    let done = 0;
    const nowSeconds = Math.floor(this.now() / 1000);
    const due = [];
    for (const [contextId, credential] of this.byContext) {
      if (credential.expiresAt < nowSeconds) {
        this.byContext.delete(contextId);
        expired++;
      } else due.push(credential);
    }
    for (const credential of due) {
      const outcome = await this.revoke(settings, credential, { log }).catch(() => ({ sent: 0, failed: 1 }));
      if (outcome.failed === 0 && outcome.sent > 0) {
        this.byContext.delete(credential.contextId);
        done++;
      }
    }
    return { retried: due.length, done, expired };
  }
}

// ---- the renderer's own fetches

/** The caller class whose work runs now (session actions, the fetch route): its credential carries the fetch. */
const egressTenantStore = new AsyncLocalStorage();

/**
 * Runs `work` as work of one caller class: a guarded fetch inside it goes through the proxy with that class's credential.
 *
 * @template T
 * @param {string} tenant
 * @param {() => T} work
 * @returns {T}
 */
export const runAsEgressTenant = (tenant, work) => egressTenantStore.run(tenant, work);

/** @returns {string|null} the caller class of the running work */
export const currentEgressTenant = () => egressTenantStore.getStore() ?? null;

/**
 * The agents of the renderer's own fetches through the proxy: one credential per caller class, renewed before it
 * expires; the connection to the proxy is a plain connect to its Service (the guarded lookup would refuse its private
 * address), every address check of the fetched host is the proxy's.
 */
export class EgressFetchAgents {
  /**
   * @param {{server: string, signingKey: Buffer}} settings
   * @param {{now?: () => number}} options
   */
  constructor(settings, { now = Date.now } = {}) {
    this.settings = settings;
    this.now = now;
    this.byTenant = new Map();
  }

  /**
   * @param {string} tenant
   * @returns {{http: http.Agent, https: https.Agent}}
   */
  agentsFor(tenant) {
    const held = this.byTenant.get(tenant);
    if (held && held.credential.expiresAt - this.now() / 1000 > FETCH_CREDENTIAL_RENEW_SECONDS) return held.agents;
    // the old agents are only replaced, never destroyed: a fetch still running on one keeps its socket (with
    // keepAlive off there is no idle socket to close), its credential lives FETCH_CREDENTIAL_RENEW_SECONDS longer
    const credential = createContextCredential(this.settings, { tenant, lifetimeSeconds: FETCH_CREDENTIAL_SECONDS, now: this.now() });
    const agents = createProxyAgents(this.settings, credential);
    this.byTenant.set(tenant, { credential, agents });
    return agents;
  }
}

/**
 * The http and https agents of one credential through the proxy (`proxyEnv`, Node MINIMUM_NODE_VERSION_FOR_PROXY_ENV).
 *
 * @param {{server: string}} settings
 * @param {{username: string, password: string}} credential
 * @returns {{http: http.Agent, https: https.Agent}}
 */
export const createProxyAgents = ({ server }, { username, password }) => {
  const proxyUrl = new URL(server);
  proxyUrl.username = username;
  proxyUrl.password = password;
  const proxyEnv = { HTTP_PROXY: proxyUrl.href, HTTPS_PROXY: proxyUrl.href, NO_PROXY: '' };
  return { http: new http.Agent({ proxyEnv, keepAlive: false }), https: new https.Agent({ proxyEnv, keepAlive: false }) };
};

// ---- Chrome's answer to a site's own login challenge

/**
 * With a context proxy credential, Patchright keeps the credential as the context's HTTP credentials and answers EVERY
 * authentication challenge with it — also a site's own `401 WWW-Authenticate`, which would hand the proxy credential to
 * that site. This wraps Patchright's handler once: a challenge from a server (not the proxy) is cancelled, as Chrome
 * does without credentials (the page shows the 401). Found through one probe page; when Patchright's internals moved,
 * it throws and the renderer does not start with the proxy.
 *
 * @param {import('playwright-core').Browser} browser
 * @returns {Promise<void>}
 */
export const refuseServerChallengesWithProxyCredentials = async browser => {
  const context = await browser.newContext();
  try {
    const page = await context.newPage();
    const pageImpl = page._connection?.toImpl?.(page);
    const networkManager = pageImpl?.delegate?._networkManager ?? pageImpl?._delegate?._networkManager;
    const prototype = networkManager ? Object.getPrototypeOf(networkManager) : null;
    if (!prototype || typeof prototype._onAuthRequired !== 'function') {
      throw new Error('the browser library no longer has the auth challenge handler the renderer guards (Patchright internals moved): the proxy credential could reach a site that asks for a login');
    }
    if (prototype._onAuthRequired.egressGuarded) return;
    const original = prototype._onAuthRequired;
    const guarded = function onAuthRequiredWithoutServerChallenges(sessionInfo, event) {
      if (event?.authChallenge?.source !== 'Proxy') {
        sessionInfo.session._sendMayFail('Fetch.continueWithAuth', { requestId: event.requestId, authChallengeResponse: { response: 'CancelAuth' } });
        return;
      }
      return original.call(this, sessionInfo, event);
    };
    guarded.egressGuarded = true;
    prototype._onAuthRequired = guarded;
  } finally {
    await context.close().catch(() => {});
  }
};

// ---- the start self-test

/**
 * The start check of the proxy with the launched Chrome (a start error when any step fails):
 *  1. a context with a forged credential is refused by the proxy (no `ok <nonce>`);
 *  2. a context with its own credential reaches the proxy's self-test host (`ok <nonce>` from the proxy itself: the
 *     credential is answered from Chrome's network stack, the request went to the proxy);
 *  3. with that credential, `http://127.0.0.1:<port>/` and `http://localhost:<port>/` (this renderer's own port) are
 *     refused by the proxy (its refusal body): loopback is not bypassed.
 *
 * @param {import('playwright-core').Browser} browser
 * @param {ReturnType<typeof egressProxySettingsFromEnv>} settings
 * @param {{loopbackPort: number, timeoutMs?: number}} options
 * @returns {Promise<{passed: true, steps: string[]}>}
 * @throws {Error} the step that failed
 */
export const runEgressSelfTest = async (browser, settings, { loopbackPort, timeoutMs = 15_000 }) => {
  const steps = [];
  const nonce = crypto.randomBytes(12).toString('hex');
  const selfTestUrl = `http://${SELF_TEST_HOST}/${nonce}`;
  const load = async (credential, url) => {
    const context = await browser.newContext({ proxy: contextProxyOption(settings, credential), serviceWorkers: 'block' });
    try {
      const page = await context.newPage();
      let response = null;
      let failure = null;
      try {
        response = await page.goto(url, { waitUntil: 'domcontentloaded', timeout: timeoutMs });
      } catch (error) {
        failure = String(error?.message ?? error).split('\n')[0];
      }
      const status = response?.status() ?? null;
      const body = response ? await response.text().catch(() => '') : '';
      return { status, body, failure };
    } finally {
      await context.close().catch(() => {});
    }
  };
  const credential = createContextCredential(settings, { tenant: 'renderer-self-test', lifetimeSeconds: 120 });
  const forged = { ...credential, password: crypto.randomBytes(32).toString('base64url') };
  const refused = await load(forged, selfTestUrl);
  if (refused.status === 200 && refused.body.includes(`ok ${nonce}`)) throw new Error('egress proxy self-test: a forged credential was accepted');
  steps.push(`forged credential refused (${refused.status ?? refused.failure})`);
  const reached = await load(credential, selfTestUrl);
  if (reached.status !== 200 || !reached.body.includes(`ok ${nonce}`)) {
    throw new Error(`egress proxy self-test: a context with its own credential did not reach the proxy's self-test host (status ${reached.status}, ${reached.failure ?? reached.body.slice(0, 80)}); the proxy at ${settings.server} must run this release's browser-egress-proxy with the same key`);
  }
  steps.push('context credential accepted');
  for (const url of [`http://127.0.0.1:${loopbackPort}/healthz`, `http://localhost:${loopbackPort}/healthz`]) {
    const loopback = await load(credential, url);
    if (!(loopback.status === 403 && loopback.body.includes(PROXY_REFUSAL_BODY))) {
      throw new Error(`egress proxy self-test: ${url} was not refused by the proxy (status ${loopback.status}, ${loopback.failure ?? loopback.body.slice(0, 80)}): loopback bypasses the proxy`);
    }
    steps.push(`${new URL(url).hostname} refused by the proxy`);
  }
  return { passed: true, steps };
};

/**
 * The start check of the renderer's own fetches (the Node path, beside Chrome's): with a credential of the longest
 * lifetime any context gets (`longestLifetimeSeconds`),
 *  1. `http://<SELF_TEST_HOST>/<nonce>` answers `ok <nonce>` from the proxy, over a connection to the proxy's endpoint
 *     (isProxyEndpoint()): Node honoured `proxyEnv`, and the proxy accepts a credential that long
 *     (`EGRESS_PROXY_MAX_CREDENTIAL_SECONDS` of the proxy at least the session's maximum age + 300 s);
 *  2. `http://127.0.0.1:<port>/healthz` (this renderer's own port) is refused by the proxy (403 with its refusal body).
 *
 * @param {ReturnType<typeof egressProxySettingsFromEnv>} settings
 * @param {{loopbackPort: number, longestLifetimeSeconds: number, timeoutMs?: number, isEndpointOfProxy?: Function}} options
 * @returns {Promise<{passed: true, steps: string[]}>}
 * @throws {Error} the step that failed
 */
export const runEgressFetchSelfTest = async (settings, { loopbackPort, longestLifetimeSeconds, timeoutMs = 15_000, isEndpointOfProxy = isProxyEndpoint }) => {
  const steps = [];
  const nonce = crypto.randomBytes(12).toString('hex');
  const credential = createContextCredential(settings, { tenant: 'renderer-self-test', lifetimeSeconds: longestLifetimeSeconds });
  const agents = createProxyAgents(settings, credential);
  const get = url => new Promise(resolve => {
    const outgoing = http.request(url, { agent: agents.http, timeout: timeoutMs }, response => {
      const socket = response.socket;
      const viaProxy = isEndpointOfProxy(socket?.remoteAddress, socket?.remotePort);
      const chunks = [];
      response.on('data', chunk => { if (chunks.length < 16) chunks.push(chunk); });
      response.on('end', () => resolve({ status: response.statusCode, body: Buffer.concat(chunks).toString('utf8'), viaProxy, remote: `${socket?.remoteAddress}:${socket?.remotePort}` }));
      response.on('error', error => resolve({ failure: String(error.code ?? error.message) }));
    });
    outgoing.on('timeout', () => outgoing.destroy(Object.assign(new Error('timeout'), { code: 'ETIMEDOUT' })));
    outgoing.on('error', error => resolve({ failure: String(error.code ?? error.message) }));
    outgoing.end();
  });
  const reached = await get(`http://${SELF_TEST_HOST}/${nonce}`);
  if (reached.status === 407) {
    throw new Error(`egress proxy self-test (renderer fetch): a credential of ${longestLifetimeSeconds} s was refused (407): the proxy's EGRESS_PROXY_MAX_CREDENTIAL_SECONDS must be at least the session's maximum age (RENDER_SESSION_MAX_SECONDS) + ${SESSION_CREDENTIAL_EXTRA_SECONDS} s, else every session gets 407`);
  }
  if (reached.status !== 200 || !reached.body.includes(`ok ${nonce}`) || !reached.viaProxy) {
    throw new Error(`egress proxy self-test (renderer fetch): the renderer's own fetch did not go through the proxy (status ${reached.status ?? '-'}, ${reached.failure ?? `from ${reached.remote}`}); Node ${process.versions.node} must honour http.Agent proxyEnv (${MINIMUM_NODE_VERSION_FOR_PROXY_ENV} or later)`);
  }
  steps.push(`fetch credential of ${longestLifetimeSeconds} s accepted via the proxy`);
  const loopback = await get(`http://127.0.0.1:${loopbackPort}/healthz`);
  if (!(loopback.status === 403 && loopback.body.includes(PROXY_REFUSAL_BODY) && loopback.viaProxy)) {
    throw new Error(`egress proxy self-test (renderer fetch): http://127.0.0.1:${loopbackPort}/healthz was not refused by the proxy (status ${loopback.status ?? '-'}, ${loopback.failure ?? `from ${loopback.remote}`}): the renderer's own fetches bypass the proxy`);
  }
  steps.push('fetch to loopback refused by the proxy');
  return { passed: true, steps };
};

/**
 * The longest life any credential of this renderer gets: a session context (maximum age + 300 s), a stateless render
 * context (15 min), the own fetches (1 h).
 *
 * @param {{sessionMaxAgeMs?: number|null}} options
 * @returns {number} seconds
 */
export const longestCredentialLifetimeSeconds = ({ sessionMaxAgeMs = null } = {}) => Math.max(
  FETCH_CREDENTIAL_SECONDS,
  RENDER_CONTEXT_CREDENTIAL_SECONDS,
  sessionMaxAgeMs ? Math.ceil(sessionMaxAgeMs / 1000) + SESSION_CREDENTIAL_EXTRA_SECONDS : 0,
);

// ---- the address of an answer that came through the proxy

/**
 * The addresses the proxy's Service resolves to: an answer whose remote address is one of them on the proxy's port
 * came through the proxy (which checked and pinned the real address); any other remote address bypassed it.
 *
 * @param {{host: string, port: number}} settings
 * @param {Function} lookup
 * @returns {Promise<{addresses: Set<string>, port: number}>}
 */
export const resolveProxyEndpoint = async ({ host, port }, lookup = dns.lookup) => {
  const entries = net.isIP(host) ? [{ address: host }] : await lookup(host, { all: true });
  return { addresses: new Set(entries.map(entry => entry.address)), port };
};

// ---- the proxy of this process

/** The egress proxy settings of this process (setActiveEgressProxy() at the start; null: no proxy). */
let activeEgressProxy = null;

/** @param {ReturnType<typeof egressProxySettingsFromEnv>} settings */
export const setActiveEgressProxy = settings => {
  activeEgressProxy = settings;
};

/** @returns {ReturnType<typeof egressProxySettingsFromEnv>} */
export const getActiveEgressProxy = () => activeEgressProxy;

/**
 * The proxy setting and credential of a new browser context of one caller class, or null without a proxy.
 *
 * @param {string} tenant the caller class
 * @param {number} lifetimeSeconds at least the context's longest life (it is revoked when the context closes)
 * @returns {{proxy: object, credential: object}|null}
 */
export const createContextEgress = (tenant, lifetimeSeconds) => {
  if (activeEgressProxy === null) return null;
  const credential = createContextCredential(activeEgressProxy, { tenant, lifetimeSeconds });
  return { proxy: contextProxyOption(activeEgressProxy, credential), credential };
};

/**
 * Revokes the credential of a closed context (revokeContextCredential(), never throws).
 *
 * @param {{credential: object}|null} contextEgress
 * @param {Function} log
 */
export const revokeContextEgress = (contextEgress, log) => {
  if (contextEgress === null || activeEgressProxy === null) return;
  const settings = activeEgressProxy;
  void revokeContextCredential(settings, contextEgress.credential, { log })
    .then(outcome => { if (outcome.failed > 0 || outcome.sent === 0) pendingRevocations.add(contextEgress.credential); })
    .catch(() => pendingRevocations.add(contextEgress.credential));
};

/** The revocations of this process still to be sent again (PendingRevocations). */
export const pendingRevocations = new PendingRevocations();

/**
 * Sends the pending revocations again every REVOCATION_RETRY_INTERVAL_MS while the proxy is active.
 *
 * @param {{log?: Function, intervalMs?: number}} options
 * @returns {() => void} stops it
 */
export const startRevocationRetries = ({ log = () => {}, intervalMs = REVOCATION_RETRY_INTERVAL_MS } = {}) => {
  let running = false;
  const timer = setInterval(() => {
    if (running || activeEgressProxy === null || pendingRevocations.count() === 0) return;
    running = true;
    void pendingRevocations.retry(activeEgressProxy, { log })
      .then(round => { if (round.done > 0 || round.expired > 0) log('info', 'egress revocations sent again', { ...round, pending: pendingRevocations.count() }); })
      .catch(() => {})
      .finally(() => { running = false; });
  }, intervalMs);
  timer.unref?.();
  return () => clearInterval(timer);
};
