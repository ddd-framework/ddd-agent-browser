// ddd-browser renderer: renders public web pages and runs browser sessions (README.md has the contract).
//
//   node server.mjs        (in the image: docker-entrypoint.sh starts Xvfb first)
//
// RENDER_ROLE decides what the process serves, so one image runs as two deployments:
//   stateless (default)   POST /webPageRenderer/screenshot
//   session               POST /browser/session/<action>   (open, navigate, snapshot, act, screenshot, tabs, analyse, files, log, close,
//                                                            pageSnapshot, assets, saveAssets, logo)
//   all                   both (local runs and tests)
// Both roles: POST /browser/fetch   one public URL as a byte stream (downloads), continued at an offset
// GET /healthz                 {status, contractVersion, chromeVersion, role, features, …}: 200 once Chrome runs (and,
//                              with peers, the first peer round ended), else 503 (no auth; the per-class fields and
//                              the sandbox state only with a valid X-Render-Token: lib/endpoint-access.mjs)
// Every page outcome is HTTP 200 {status: 200, data: {reason, …}}; a renderer fault is {status: <code>, error}.
//
// Session roles also open the internal peer port (RENDER_PEER_PORT): the session routes answered only here, never
// forwarded, GET /peer/state and GET /metrics (RENDER_METRICS_TOKEN as a Bearer token; unset: loopback only). With RENDER_PEER_SERVICE set, sessions spread over every pod behind that
// headless service: a session key names the pod that holds it (lib/peer/session-key.mjs), the public port forwards a
// request there (lib/peer/forward.mjs) and places a create on a pod with room when this one is full or draining.
//
// Signals: lib/early-signals.mjs is the first import (the entrypoint preloads it with --import; it catches SIGTERM /
// SIGINT while the rest loads); the server takes them over at the end of this file. A signal during the start (Chrome
// not ready, first peer round) ends the process with 0 and opens nothing more.
import { takeOverSignals } from './lib/early-signals.mjs';
import http from 'node:http';
import fs from 'node:fs';
import crypto from 'node:crypto';
import { validateScreenshotJob } from './lib/job.mjs';
import { camoufoxEnabledFromEnv, PageRenderer } from './lib/renderer.mjs';
import { HostPacer } from './lib/pacer.mjs';
import { refererHeader } from './lib/referer.mjs';
import { getCookieFiltersEngine } from './lib/consent.mjs';
import { CallerRegistry } from './lib/callers.mjs';
import { FIXTURE_HOSTS } from './lib/guard.mjs';
import { chromeSandboxFromEnv, chromeSandboxStateOf, launchChrome, rendererCapsFromEnv, watchChromeSandbox, watchRendererOomScores } from './lib/chrome.mjs';
import {
  EgressFetchAgents, egressProxySettingsFromEnv, longestCredentialLifetimeSeconds, refuseServerChallengesWithProxyCredentials,
  resolveProxyEndpoint, runAsEgressTenant, runEgressFetchSelfTest, runEgressSelfTest, setActiveEgressProxy, startRevocationRetries,
} from './lib/egress-proxy.mjs';
import { setProxyEndpoint } from './lib/guard.mjs';
import { findDirectSecretVariables, forgetSecretEnvironment, secretFromEnvOrFile } from './lib/secret-files.mjs';
import { createMetricsAccess, healthViewFor } from './lib/endpoint-access.mjs';
import { SessionManager, sessionLimitsFromEnv } from './lib/session/manager.mjs';
import { SESSION_ACTIONS, validateSessionRequest } from './lib/session/requests.mjs';
import { formatCause, guardedStream, setEgressFetchAgents } from './lib/fetch.mjs';
import { createIncarnation, parseSessionKey } from './lib/peer/session-key.mjs';
import { createPeers, PEER_HEADER, PEER_TOKEN_HEADER, PEER_STATE_PATH } from './lib/peer/peers.mjs';
import { decideRoute, isCreate, placeOnPeers, TRY_NEXT_STATUSES } from './lib/peer/router.mjs';
import { callerGoneSignal, CLOSING_HEADER, isAnswerOfAClosingPod, relayResponse, sendToPeer } from './lib/peer/forward.mjs';
import { createDrain } from './lib/peer/drain.mjs';
import { createMetrics, METRICS_CONTENT_TYPE } from './lib/metrics.mjs';
import { SETTINGS, settingsView } from './lib/settings.mjs';
import { CAPTURE_STORE_BYTES } from './lib/session/capture-store.mjs';
import { DOWNLOAD_REFUSAL_MESSAGES, DOWNLOADS } from './lib/session/downloads.mjs';
import { ownPageSecureOriginsOf, ownPageSettingsFromEnv, statelessRouteFeatures } from './lib/own-page.mjs';

/**
 * The session features /healthz names (a caller offers a tool only for a named feature): pageCapture (the capture
 * analysis, files), pageSnapshot, assetList (assets, saveAssets, asset ids in text snapshots), clickDownloads
 * (acceptClickDownloads of open, downloads[] of act and navigate), logoCandidates (logo), requestCaps (maxFileBytes,
 * maxBytes, maxDownloadBytes per request; the session's limits), pictureContext (pictures, markPictures, saveAssets by
 * picture place `a5#2`). clickDownloads only with a downloads directory (the
 * size watch fails closed without it); `unavailableFeatures` then names why.
 */
const SESSION_FEATURES = ['pageCapture', 'pageSnapshot', 'assetList', 'clickDownloads', 'logoCandidates', 'requestCaps', 'fileUploads', 'configurableLimits', 'pictureContext'];
const UNAVAILABLE_SESSION_FEATURES = DOWNLOADS.directory ? {} : { clickDownloads: DOWNLOADS.reason };


const log = (level, message, fields = {}) =>
  process.stdout.write(JSON.stringify({ time: new Date().toISOString(), level, message, ...fields }) + '\n');

const integerFromEnv = (name, fallback) => {
  const value = Number.parseInt(process.env[name] ?? '', 10);
  return Number.isFinite(value) && value > 0 ? value : fallback;
};

/** A configuration error stops the start with its message (no silent correction). */
const configured = read => {
  try {
    return read();
  } catch (error) {
    log('error', 'startup failed', { error: String(error.message ?? error) });
    process.exit(1);
  }
};

/** 0 lets the system pick a free port (tests read it from the `listening` line). */
const portFromEnv = (name, fallback) => {
  const raw = (process.env[name] ?? '').trim();
  if (raw === '') return fallback;
  const value = Number(raw);
  if (!Number.isInteger(value) || value < 0 || value > 65535) throw new Error(`${name} must be a port number, not ${JSON.stringify(raw)}`);
  return value;
};

const secondsFromEnv = (name, fallback) => {
  const raw = (process.env[name] ?? '').trim();
  if (raw === '') return fallback;
  if (!/^\d+$/.test(raw)) throw new Error(`${name} must be a whole number of seconds, not ${JSON.stringify(raw)}`);
  return Number.parseInt(raw, 10);
};

/** The contract version is the package version; the release workflow sets it to the release tag. */
export const CONTRACT_VERSION = JSON.parse(fs.readFileSync(new URL('./package.json', import.meta.url), 'utf8')).version;

const ROLE = process.env.RENDER_ROLE ?? 'stateless';
if (!['stateless', 'session', 'all'].includes(ROLE)) throw new Error(`RENDER_ROLE must be stateless, session or all, not ${ROLE}`);
const SERVES_SCREENSHOTS = ROLE === 'stateless' || ROLE === 'all';
const SERVES_SESSIONS = ROLE === 'session' || ROLE === 'all';

const PORT = configured(() => portFromEnv('PORT', 8080));
/** Chrome's sandbox (lib/chrome-arguments.mjs): off by default; on only where the runtime allows it (gVisor) */
const CHROME_SANDBOX = configured(() => chromeSandboxFromEnv(process.env));
/**
 * The state Chrome really runs with, read from its processes after its launch (lib/chrome-sandbox-state.mjs): `on`,
 * `off`, `mismatch`, `unknown`; null before Chrome runs. Health, metric and log report this, never the setting alone.
 */
const chromeSandboxState = () => chromeSandboxStateOf(renderer.chrome)?.state ?? null;
const isChromeSandboxOn = () => chromeSandboxState() === 'on';
/**
 * The Camoufox fallback after a bot challenge (stateless role): off unless RENDER_CAMOUFOX=1. Firefox has no CDP, so
 * its redirect hops are judged only after they were sent; the Chrome path checks every hop before.
 */
const CAMOUFOX_ENABLED = SERVES_SCREENSHOTS && configured(() => camoufoxEnabledFromEnv(process.env));
/** Own pages of the host on non-public hosts (lib/own-page.mjs), stateless role only: null without RENDER_OWN_PAGE_HOSTS */
const OWN_PAGE = SERVES_SCREENSHOTS ? configured(() => ownPageSettingsFromEnv(process.env)) : null;
const METRICS_TOKEN = configured(() => secretFromEnvOrFile(process.env, 'RENDER_METRICS_TOKEN'));
const metricsAccessAllowed = createMetricsAccess({ token: METRICS_TOKEN });
/** The pod-wide caps of every renderer (V8 heap and Wasm memory of one isolate; lib/chrome-arguments.mjs) */
const RENDERER_CAPS = configured(() => rendererCapsFromEnv(process.env));
/**
 * The egress proxy (lib/egress-proxy.mjs): null without RENDER_EGRESS_PROXY_URL. With it, every context gets its own
 * proxy credential, the renderer's own fetches go through it, and the start fails unless its self-test passes.
 */
const EGRESS_PROXY = configured(() => egressProxySettingsFromEnv(process.env));
// Camoufox (Firefox) is launched without the proxy settings of this renderer: with the proxy it would go around it
if (EGRESS_PROXY && CAMOUFOX_ENABLED) configured(() => { throw new Error('RENDER_CAMOUFOX=1 cannot run with RENDER_EGRESS_PROXY_URL (Camoufox would not use the egress proxy); set RENDER_CAMOUFOX=0'); });
/** The egress proxy's start check: null before it ran (or without a proxy), else 'passed' */
let egressSelfTest = null;
/** The renderer OOM policy watch (lib/chrome.mjs), once Chrome runs */
let rendererOomWatch = null;
const MAX_BODY_BYTES = 64 * 1024;
const REQUEST_TIMEOUT_MS = integerFromEnv('RENDER_REQUEST_TIMEOUT_MS', 60_000);
const FALLBACK_EXTRA_MS = integerFromEnv('RENDER_FALLBACK_EXTRA_MS', 30_000);
const SCREENSHOT_ROUTE = '/webPageRenderer/screenshot';
const SESSION_PREFIX = '/browser/session/';
const SESSION_ACTION_TIMEOUT_MS = SETTINGS.actionDeadlinesMs;
/** A page capture scrolls the whole page and takes its screenshot parts. */
const CAPTURE_TIMEOUT_MS = SETTINGS.captureDeadlineMs;
const FETCH_ROUTE = '/browser/fetch';
const FETCH_IDLE_TIMEOUT_MS = integerFromEnv('RENDER_FETCH_IDLE_TIMEOUT_MS', 30_000);

// ---- peers (session roles only; the stateless role ignores RENDER_PEER_*)
const INCARNATION = createIncarnation();
const PEER_SERVICE = SERVES_SESSIONS ? ((process.env.RENDER_PEER_SERVICE ?? '').trim() || null) : null;
const PEER_MODE = PEER_SERVICE !== null;
const PEER_PORT = SERVES_SESSIONS ? configured(() => portFromEnv('RENDER_PEER_PORT', 8081)) : null;
const PEER_TOKEN = SERVES_SESSIONS ? configured(() => secretFromEnvOrFile(process.env, 'RENDER_PEER_TOKEN')) : '';
// a registration on /peer/state is taken without asking back: only the token keeps a stranger from entering the table
if (PEER_MODE && PEER_TOKEN === '') configured(() => { throw new Error('RENDER_PEER_TOKEN is required with RENDER_PEER_SERVICE (the peers authenticate each other with it)'); });
const PEER_TOKEN_DIGEST = PEER_TOKEN ? crypto.createHash('sha256').update(PEER_TOKEN).digest() : null;
const SESSION_LIMITS = SERVES_SESSIONS ? configured(() => sessionLimitsFromEnv(process.env)) : null;
const DRAIN_TIMEOUT_MS = PEER_MODE ? configured(() => secondsFromEnv('RENDER_DRAIN_TIMEOUT_SECONDS', 600)) * 1000 : null;
if (SERVES_SESSIONS && PEER_PORT !== 0 && PEER_PORT === PORT) configured(() => { throw new Error(`RENDER_PEER_PORT (${PEER_PORT}) must differ from PORT`); });

// tests run the real server without Chrome: a stand-in session (test/fixtures/fake-sessions.mjs), never in production
const FAKE_SESSIONS = SERVES_SESSIONS && process.env.RENDER_TEST_FAKE_SESSIONS === '1';
const fakeSessions = FAKE_SESSIONS ? await import('./test/fixtures/fake-sessions.mjs') : null;

const callers = configured(() => new CallerRegistry());
// a secret in a variable stays in /proc/<pid>/environ for the life of this process (deleting it from process.env
// below does not change that): with the egress proxy (the hardened setup) only `_FILE` is accepted, else a warning
const DIRECT_SECRET_VARIABLES = findDirectSecretVariables(process.env);
if (EGRESS_PROXY && DIRECT_SECRET_VARIABLES.length > 0) configured(() => { throw new Error(`${DIRECT_SECRET_VARIABLES.join(', ')}: with RENDER_EGRESS_PROXY_URL every secret must come as <NAME>_FILE (a mounted Secret); a variable stays readable in /proc/<pid>/environ`); });
if (DIRECT_SECRET_VARIABLES.length > 0) log('warn', 'secrets set as variables stay readable in /proc/<pid>/environ for every process of this uid; set <NAME>_FILE instead', { variables: DIRECT_SECRET_VARIABLES });
// every secret was read: no child process this one starts inherits them (Chrome gets an environment of its own anyway);
// /proc/<pid>/environ of this process keeps what it started with
forgetSecretEnvironment(process.env);
const sessionCapFor = callerClass => callers.limit(callerClass, 'MAX_SESSIONS', 3, 1);

// ---- stateless: per class concurrent pages and a bounded queue (beyond it: 429 + Retry-After)
const QUEUE_MAX = integerFromEnv('RENDER_QUEUE_MAX', 10);
const lanes = new Map();
const laneFor = callerClass => {
  if (!lanes.has(callerClass)) lanes.set(callerClass, { maxActive: callers.limit(callerClass, 'MAX_PAGES', 2, 1), active: 0, waiting: [] });
  return lanes.get(callerClass);
};

const acquireSlot = (lane, signal) =>
  new Promise((resolve, reject) => {
    if (lane.active < lane.maxActive) {
      lane.active++;
      resolve();
      return;
    }
    const waiter = () => {
      lane.active++;
      resolve();
    };
    lane.waiting.push(waiter);
    signal.addEventListener('abort', () => {
      const index = lane.waiting.indexOf(waiter);
      if (index >= 0) lane.waiting.splice(index, 1);
      reject(new Error('timed out while queued'));
    }, { once: true });
  });

const releaseSlot = lane => {
  lane.active--;
  lane.waiting.shift()?.();
};

const pacer = new HostPacer({ minimumGapMs: integerFromEnv('RENDER_HOST_GAP_MS', 5000) });
const renderer = new PageRenderer({
  log,
  sandbox: CHROME_SANDBOX,
  camoufoxEnabled: CAMOUFOX_ENABLED,
  ownPage: OWN_PAGE,
});
/** The stand-in "Chrome" of the tests is ready once its start ended (test/fixtures/fake-sessions.mjs). */
let fakeChromeReady = false;
const isChromeReady = () => (FAKE_SESSIONS ? fakeChromeReady : renderer.isReady());
/** Set by the first step of the shutdown (closeAndExit): the start opens nothing more, /healthz is never ready again. */
let closing = false;
const sessions = SERVES_SESSIONS
  ? new SessionManager({
    incarnation: INCARNATION,
    getBrowser: () => renderer.chrome,
    maxSessionsFor: sessionCapFor,
    log,
    limits: SESSION_LIMITS,
    ...(fakeSessions ? { createSession: fakeSessions.createFakeSession } : {}),
  })
  : null;

// requests running on either port (the drain waits for them)
let inFlight = 0;
const trackInFlight = response => {
  inFlight++;
  response.once('close', () => { inFlight--; });
};
const drain = PEER_MODE ? createDrain({ timeoutMs: DRAIN_TIMEOUT_MS, countOpen: () => sessions.countOpen(), countInFlight: () => inFlight }) : null;
const isDraining = () => drain !== null && drain.state !== 'running';

/** @type {ReturnType<typeof createPeers>|null} made once the peer port listens (its port is the peers' target) */
let peers = null;

const metrics = createMetrics();
const sessionCaps = () => Object.fromEntries(callers.classes.map(callerClass => [callerClass, sessionCapFor(callerClass)]));
if (SERVES_SESSIONS) {
  // every known series from the start with 0 (a fresh pod shows its counters before the first event)
  for (const result of ['placed', 'full', 'timeout', 'aborted']) metrics.count('renderer_session_placements_total', { result }, 0);
  for (const code of [400, 401, 413, 429, 503]) metrics.count('renderer_session_refusals_total', { code }, 0);
  for (const result of ['ok', 'podGone', 'timeout', 'broken', 'brokenBody', 'aborted', 'peerTokenRefused']) metrics.count('renderer_session_forwards_total', { result }, 0);
  metrics.gauge('renderer_sessions_open', () => {
    const open = sessions.openByClass();
    return callers.classes.map(callerClass => ({ labels: { class: callerClass }, value: open[callerClass] ?? 0 }));
  });
  metrics.gauge('renderer_sessions_cap', () => Object.entries(sessionCaps()).map(([callerClass, value]) => ({ labels: { class: callerClass }, value })));
  metrics.gauge('renderer_peers_seen', () => peers?.stats().seen ?? 0);
  metrics.gauge('renderer_peers_reachable', () => peers?.stats().reachable ?? 0);
  metrics.gauge('renderer_draining', () => (isDraining() ? 1 : 0));
  metrics.gauge('renderer_chrome_sandbox', () => (isChromeSandboxOn() ? 1 : 0));
}

// ---- HTTP
const sendJson = (response, statusCode, body, headers = {}) => {
  const payload = JSON.stringify(body);
  response.writeHead(statusCode, { 'Content-Type': 'application/json', 'Content-Length': Buffer.byteLength(payload), ...headers });
  response.end(payload);
};
const sendError = (response, statusCode, error, headers = {}) => sendJson(response, statusCode, { status: statusCode, error }, headers);
/** A session route's own refusal (counted by status code). */
const refuseSession = (response, statusCode, error, headers = {}) => {
  metrics.count('renderer_session_refusals_total', { code: statusCode });
  sendError(response, statusCode, error, headers);
};

const readBody = request =>
  new Promise((resolve, reject) => {
    const chunks = [];
    let size = 0;
    request.on('data', chunk => {
      size += chunk.length;
      if (size > MAX_BODY_BYTES) {
        reject(Object.assign(new Error(`body larger than ${MAX_BODY_BYTES} bytes`), { statusCode: 413 }));
        request.destroy();
        return;
      }
      chunks.push(chunk);
    });
    request.on('end', () => resolve(Buffer.concat(chunks)));
    request.on('error', reject);
  });

const parseJson = raw => {
  const text = raw.toString('utf8');
  try {
    return text.trim() === '' ? {} : JSON.parse(text);
  } catch (error) {
    throw Object.assign(error, { statusCode: 400 });
  }
};

const readJson = async request => {
  try {
    return parseJson(await readBody(request));
  } catch (error) {
    throw Object.assign(error, { statusCode: error.statusCode ?? 400 });
  }
};

/** The raw body and its session key; a body too large, no JSON or a malformed key throws with its status code. */
const readSessionBody = async request => {
  const raw = await readBody(request);
  const body = parseJson(raw);
  return { raw, body, ...parseSessionKey(body) };
};

const handleScreenshot = async (request, response) => {
  const callerClass = callers.resolve(request);
  if (!callerClass) return sendError(response, 401, 'missing or unknown X-Render-Token');
  const lane = laneFor(callerClass);
  if (lane.waiting.length >= QUEUE_MAX) {
    log('warn', 'queue full', { callerClass, queued: lane.waiting.length });
    return sendError(response, 429, 'renderer busy', { 'Retry-After': '30' });
  }
  const startedAt = Date.now();
  const abortController = new AbortController();
  // the Camoufox fallback after a challenge gets extra time; callers wait 100 s
  const timer = setTimeout(() => abortController.abort(), REQUEST_TIMEOUT_MS + FALLBACK_EXTRA_MS);
  let hasSlot = false;
  let releaseHost = null;
  let job = null;
  try {
    job = validateScreenshotJob(await readJson(request));
    await acquireSlot(lane, abortController.signal);
    hasSlot = true;
    releaseHost = await pacer.acquire(new URL(job.url).hostname, abortController.signal);
    const queuedMs = Date.now() - startedAt;
    const data = await renderer.render({ ...job, callerClass }, abortController.signal);
    const { content, ...logged } = data;
    sendJson(response, 200, { status: 200, data });
    // the value is the page's data: logged by its reason and size only
    const windowValueLog = logged.windowValue ? { windowValue: { reason: logged.windowValue.reason, bytes: logged.windowValue.bytes ?? null } } : {};
    log('info', 'rendered', { callerClass, queuedMs, totalMs: Date.now() - startedAt, host: new URL(job.url).hostname, bytes: content ? Math.round(content.length * 0.75) : 0, ...logged, ...windowValueLog, ownPage: job.ownPageToken ? true : undefined, title: undefined });
  } catch (error) {
    const statusCode = abortController.signal.aborted ? 504 : (error.statusCode ?? 500);
    log(statusCode >= 500 ? 'error' : 'warn', 'render failed', { callerClass, statusCode, host: job ? new URL(job.url).hostname : null, error: String(error.message ?? error) });
    if (!response.headersSent) sendError(response, statusCode, String(error.message ?? error));
  } finally {
    clearTimeout(timer);
    releaseHost?.();
    if (hasSlot) releaseSlot(lane);
  }
};

const hostOf = url => {
  try {
    return new URL(url).hostname;
  } catch {
    return null;
  }
};

const GONE_MESSAGES = {
  podGone: 'the pod that held the session is gone: navigate again',
  default: 'the session is closed or unknown: navigate again',
};
const sendGone = (response, sessionKey, cause) =>
  sendJson(response, 200, { status: 200, data: { reason: 'SESSION_GONE', sessionKey, cause, message: GONE_MESSAGES[cause] ?? GONE_MESSAGES.default } });

/**
 * Runs a session action in this process (both ports end here).
 *
 * @param {object} logFields via (public|peer), placedOn
 */
const runSessionLocally = async (response, action, callerClass, body, logFields = {}) => {
  const startedAt = Date.now();
  let reason = null;
  try {
    if (!isChromeReady()) {
      reason = 'HTTP_503';
      return refuseSession(response, 503, 'chrome is not running yet', { 'Retry-After': '5' });
    }
    const request = validateSessionRequest(action, body);
    let session;
    if (isCreate(action, request.sessionKey)) {
      session = await sessions.open(callerClass, request);
    } else {
      const found = sessions.get(callerClass, request.sessionKey);
      if (!found.session) {
        reason = 'SESSION_GONE';
        return sendGone(response, request.sessionKey, found.cause ?? 'unknown');
      }
      session = found.session;
    }
    const timeoutMs = action === 'analyse' && request.name === 'capture' ? CAPTURE_TIMEOUT_MS : (SESSION_ACTION_TIMEOUT_MS[action] ?? 30_000);
    const work = {
      open: async () => ({ reason: 'OK', limits: session.limitsView(), tabs: await session.tabList() }),
      navigate: () => session.navigateAction(request),
      snapshot: () => session.snapshotAction(request),
      act: () => session.act(request),
      screenshot: () => session.screenshotAction(request),
      tabs: () => session.tabsAction(request),
      analyse: () => session.analyseAction(request),
      files: async () => session.filesAction(request),
      pageSnapshot: () => session.pageSnapshotAction(request),
      assets: () => session.assetsAction(request),
      saveAssets: () => session.saveAssetsAction(request),
      logo: () => session.logoAction(request),
      pictures: () => session.picturesAction(request),
      markPictures: () => session.markPicturesAction(request),
      upload: async () => session.uploadAction(request),
      log: async () => session.logAction(request),
      close: async () => {
        await sessions.closeSession(session, 'closed');
        return { reason: 'CLOSED' };
      },
    }[action];
    const data = action === 'close' ? await work() : await session.run(work, timeoutMs);
    reason = data.reason;
    sendJson(response, 200, { status: 200, data: { sessionKey: session.key, ...data, ...(action === 'navigate' && !request.sessionKey ? { limits: session.limitsView() } : {}) } });
  } catch (error) {
    const statusCode = error.statusCode ?? 500;
    reason = `HTTP_${statusCode}`;
    log(statusCode >= 500 ? 'error' : 'warn', 'session action failed', { callerClass, action, statusCode, error: String(error.message ?? error).split('\n')[0] });
    if (!response.headersSent) refuseSession(response, statusCode, String(error.message ?? error).split('\n')[0], error.retryAfter ? { 'Retry-After': String(error.retryAfter) } : {});
  } finally {
    log('info', 'session action', { callerClass, action, reason, totalMs: Date.now() - startedAt, ...logFields });
  }
};

/** The headers a forwarded request carries: built fresh, nothing of the caller's besides its token. */
const peerRequestHeaders = request => ({
  'Content-Type': 'application/json',
  ...(typeof request.headers['x-render-token'] === 'string' ? { 'X-Render-Token': request.headers['x-render-token'] } : {}),
  ...(PEER_TOKEN ? { 'X-Render-Peer-Token': PEER_TOKEN } : {}),
});

const notePeerUnreachable = (entry, code) => {
  peers.drop(entry.incarnation, code);
  log('warn', 'peer unreachable', { peer: entry.incarnation, address: entry.address, code });
};

/** The owner names itself in X-Render-Incarnation: another name means the address now belongs to a new pod. */
const noteAnsweringPod = (entry, upstream) => {
  const answeredBy = upstream.headers['x-render-incarnation'];
  if (typeof answeredBy === 'string' && answeredBy !== entry.incarnation) peers.drop(entry.incarnation, 'the address names another incarnation');
};

const forwardSession = async (request, response, action, callerClass, parsed, entry) => {
  const startedAt = Date.now();
  const signal = callerGoneSignal(response);
  let result;
  let statusCode = null;
  const outcome = await sendToPeer({ address: entry.address, port: peers.port, path: SESSION_PREFIX + action, headers: peerRequestHeaders(request), body: parsed.raw, signal });
  if (outcome.kind === 'aborted') {
    result = 'aborted';
  } else if (outcome.kind === 'unreachable') {
    notePeerUnreachable(entry, outcome.code);
    result = 'podGone';
    statusCode = 200;
    sendGone(response, parsed.sessionKey, 'podGone');
  } else if (outcome.kind === 'timeout') {
    result = 'timeout';
    statusCode = 504;
    sendError(response, 504, 'the pod that holds the session did not answer in time');
  } else if (outcome.kind === 'broken') {
    result = 'broken';
    statusCode = 502;
    sendError(response, 502, 'the pod that holds the session closed the connection');
  } else if (outcome.upstream.statusCode === 401) {
    outcome.request.destroy();
    log('error', 'peer refused the peer token', { peer: entry.incarnation, address: entry.address });
    result = 'peerTokenRefused';
    statusCode = 502;
    sendError(response, 502, 'the peer refused the peer token');
  } else if (isAnswerOfAClosingPod(outcome.upstream)) {
    // the holder is in its shutdown phase: as before its port closed, podGone and the entry falls
    outcome.request.destroy();
    peers.drop(entry.incarnation, 'the pod is shutting down');
    result = 'podGone';
    statusCode = 200;
    sendGone(response, parsed.sessionKey, 'podGone');
  } else {
    noteAnsweringPod(entry, outcome.upstream);
    statusCode = outcome.upstream.statusCode;
    const relayed = await relayResponse(outcome.upstream, outcome.request, response);
    result = relayed === 'ok' ? 'ok' : relayed;
  }
  metrics.count('renderer_session_forwards_total', { result });
  log('info', 'session action', { callerClass, action, reason: null, statusCode, forwardedTo: entry.incarnation, forward: result, totalMs: Date.now() - startedAt });
};

const placeSession = async (request, response, action, callerClass, raw) => {
  const startedAt = Date.now();
  let statusCode = null;
  // before the first await: a caller that hangs up during the round gets no session created anywhere
  const signal = callerGoneSignal(response);
  const { result, placed, candidates } = await placeOnPeers({
    round: () => peers.round(),
    entries: () => peers.entries(),
    callerClass,
    signal,
    tryCandidate: async candidate => {
      const outcome = await sendToPeer({ attempts: 1, address: candidate.address, port: peers.port, path: SESSION_PREFIX + action, headers: peerRequestHeaders(request), body: raw, signal });
      if (outcome.kind === 'aborted') return 'aborted';
      if (outcome.kind === 'unreachable') {
        notePeerUnreachable(candidate, outcome.code);
        return 'next';
      }
      if (outcome.kind === 'broken') return 'next';
      if (outcome.kind === 'timeout') {
        statusCode = 504;
        sendError(response, 504, 'the pod that holds the session did not answer in time');
        return 'timeout';
      }
      if (TRY_NEXT_STATUSES.has(outcome.upstream.statusCode)) {
        if (outcome.upstream.statusCode === 401) log('error', 'peer refused the peer token', { peer: candidate.incarnation, address: candidate.address });
        outcome.request.destroy();
        return 'next';
      }
      noteAnsweringPod(candidate, outcome.upstream);
      statusCode = outcome.upstream.statusCode;
      await relayResponse(outcome.upstream, outcome.request, response);
      return 'placed';
    },
  });
  if (result === 'full') {
    statusCode = 429;
    refuseSession(response, 429, 'all sessions of this caller are open on every pod; close one or retry later', { 'Retry-After': '60' });
  }
  metrics.count('renderer_session_placements_total', { result });
  log('info', 'session action', { callerClass, action, reason: null, statusCode, placedOn: placed ? placed.incarnation : null, placement: result, candidates, totalMs: Date.now() - startedAt });
};

/** The public port: token, then only the session key decides where the request runs. */
const handlePublicSession = async (request, response, action) => {
  const callerClass = callers.resolve(request);
  if (!callerClass) return refuseSession(response, 401, 'missing or unknown X-Render-Token');
  let parsed;
  try {
    parsed = await readSessionBody(request);
  } catch (error) {
    return refuseSession(response, error.statusCode ?? 400, String(error.message ?? error).split('\n')[0]);
  }
  const facts = {
    action,
    sessionKey: parsed.sessionKey,
    incarnation: parsed.incarnation,
    ownIncarnation: INCARNATION,
    peerMode: PEER_MODE,
    peerKnown: PEER_MODE && parsed.incarnation !== null && peers.find(parsed.incarnation) !== null,
    rediscovered: false,
    hasLocalRoom: sessions.hasRoomFor(callerClass),
    draining: isDraining(),
  };
  let decision = decideRoute(facts);
  if (decision.route === 'rediscover') {
    const entry = await peers.resolve(parsed.incarnation);
    decision = decideRoute({ ...facts, peerKnown: entry !== null, rediscovered: true });
  }
  switch (decision.route) {
    case 'local':
      return runSessionLocally(response, action, callerClass, parsed.body, { via: 'public' });
    case 'gone':
      log('info', 'session action', { callerClass, action, reason: 'SESSION_GONE', cause: decision.cause, ...(parsed.incarnation ? { pod: parsed.incarnation } : {}) });
      return sendGone(response, parsed.sessionKey, decision.cause);
    case 'forward':
      return forwardSession(request, response, action, callerClass, parsed, peers.find(parsed.incarnation));
    case 'place':
      return placeSession(request, response, action, callerClass, parsed.raw);
    default:
      throw new Error(`unknown route ${decision.route}`);
  }
};

const peerTokenMatches = request => {
  if (!PEER_TOKEN_DIGEST) return true;
  const presented = request.headers[PEER_TOKEN_HEADER];
  return crypto.timingSafeEqual(crypto.createHash('sha256').update(typeof presented === 'string' ? presented : '').digest(), PEER_TOKEN_DIGEST);
};

/** The internal port: only this pod's sessions, never forwarded, never placed elsewhere. */
const handlePeerSession = async (request, response, action) => {
  const callerClass = callers.resolve(request);
  if (!callerClass) return refuseSession(response, 401, 'missing or unknown X-Render-Token');
  let parsed;
  try {
    parsed = await readSessionBody(request);
  } catch (error) {
    return refuseSession(response, error.statusCode ?? 400, String(error.message ?? error).split('\n')[0]);
  }
  if (closing && !isCreate(action, parsed.sessionKey)) {
    // the shutdown phase: every session of this pod is gone; the forwarding pod answers podGone and drops this pod
    log('info', 'session action', { callerClass, action, reason: 'SESSION_GONE', cause: 'podGone', via: 'peer', closing: true });
    response.setHeader(CLOSING_HEADER, '1');
    return sendGone(response, parsed.sessionKey, 'podGone');
  }
  if (isCreate(action, parsed.sessionKey)) {
    if (isDraining() || closing || !sessions.hasRoomFor(callerClass)) {
      log('info', 'session action', { callerClass, action, reason: 'HTTP_429', via: 'peer', draining: isDraining() || closing });
      return refuseSession(response, 429, isDraining() || closing ? 'this pod is draining' : `all ${sessionCapFor(callerClass)} sessions of this caller are open on this pod`, { 'Retry-After': '60' });
    }
  } else if (parsed.sessionKey !== null && parsed.incarnation !== INCARNATION) {
    // checked before Chrome's readiness: an address reused by a new pod must not look like a busy owner
    const cause = parsed.incarnation === null ? 'unknown' : 'podGone';
    log('info', 'session action', { callerClass, action, reason: 'SESSION_GONE', cause, via: 'peer' });
    return sendGone(response, parsed.sessionKey, cause);
  }
  return runSessionLocally(response, action, callerClass, parsed.body, { via: 'peer' });
};

const peerState = () => ({
  incarnation: INCARNATION,
  ready: isChromeReady() && !closing,
  // a pod in its shutdown phase still answers /peer/state until it exits: its peers name it draining, not unreachable
  draining: isDraining() || closing,
  closing,
  open: sessions.openByClass(),
  cap: sessionCaps(),
  peers: peers ? peers.told() : [],
});

// ---- fetch: per class concurrent transfers (beyond them: 429 + Retry-After)
const activeFetches = new Map();
const fetchSlotsFor = callerClass => callers.limit(callerClass, 'MAX_FETCHES', 4, 2);

const validateFetchRequest = body => {
  if (!body || typeof body !== 'object' || Array.isArray(body)) throw Object.assign(new Error('send a JSON object'), { statusCode: 400 });
  let parsed;
  try {
    parsed = new URL(String(body.url ?? ''));
  } catch {
    throw Object.assign(new Error('url is not a URL'), { statusCode: 400 });
  }
  if ((parsed.protocol !== 'http:' && parsed.protocol !== 'https:') || parsed.href.length > 4096) throw Object.assign(new Error('url must be http or https, at most 4096 characters'), { statusCode: 400 });
  const offset = body.offset ?? 0;
  if (!Number.isSafeInteger(offset) || offset < 0) throw Object.assign(new Error('offset must be a whole number of bytes'), { statusCode: 400 });
  const userAgent = typeof body.userAgent === 'string' && body.userAgent.length <= 400 ? body.userAgent : null;
  const referer = typeof body.referer === 'string' && body.referer.length <= 2048 && /^https?:\/\//.test(body.referer) ? body.referer : null;
  if (body.maxBytes !== undefined && body.maxBytes !== null && (!Number.isSafeInteger(body.maxBytes) || body.maxBytes < 1)) {
    throw Object.assign(new Error('maxBytes must be a whole number of bytes above 0'), { statusCode: 400 });
  }
  // the caller may ask for less than the renderer's ceiling, never for more
  const maxBytes = Math.min(body.maxBytes ?? SETTINGS.fetchMaxBytes, SETTINGS.fetchMaxBytes);
  return { url: parsed.href, offset, userAgent, referer, maxBytes };
};

/** The sentence of a fetch over its cap: the one a click download over its cap answers */
const FETCH_TOO_LARGE_MESSAGE = DOWNLOAD_REFUSAL_MESSAGES.TOO_LARGE;

/**
 * One public file as a byte stream, capped for the whole file (`maxBytes` of the request, at most
 * RENDER_FETCH_MAX_BYTES). Outcome headers: X-Fetch-Reason OK, X-Fetch-Final-Url, X-Fetch-Status, X-Fetch-Content-Type
 * (what the server claimed; the caller types by the bytes), X-Fetch-Offset, X-Fetch-Total-Size (when the server named
 * it), X-Fetch-Max-Bytes (the cap in force). A file announced over the cap is the JSON outcome TOO_LARGE before a byte
 * is read; a file without an announced size streams up to the cap, then the connection is cut without the end of the
 * chunked body (never a complete-looking answer): the caller reads a cut stream at the cap as TOO_LARGE. Every other
 * outcome is the usual JSON {status: 200, data: {reason, …}}; FETCH_FAILED, TIMEOUT and TLS_INVALID (the server's
 * certificate does not verify) carry `cause` {phase, code, family, address}.
 */
const handleFetch = async (request, response) => {
  const callerClass = callers.resolve(request);
  if (!callerClass) return sendError(response, 401, 'missing or unknown X-Render-Token');
  const active = activeFetches.get(callerClass) ?? 0;
  if (active >= fetchSlotsFor(callerClass)) return sendError(response, 429, 'all transfers of this caller are running', { 'Retry-After': '10' });
  activeFetches.set(callerClass, active + 1);
  const startedAt = Date.now();
  let job = null;
  let reason = null;
  let cause = null;
  let userAgentRepeated = false;
  let bytes = 0;
  try {
    job = validateFetchRequest(await readJson(request));
    const headers = {};
    if (job.userAgent) headers['User-Agent'] = job.userAgent;
    // the page that showed or linked the file, as Chrome would send it (strict-origin-when-cross-origin, no fragment)
    Object.assign(headers, refererHeader(job.referer, job.url));
    const answer = await runAsEgressTenant(callerClass, () => guardedStream(job.url, { offset: job.offset, maxBytes: job.maxBytes, idleTimeoutMs: FETCH_IDLE_TIMEOUT_MS, headers }));
    reason = answer.reason;
    cause = answer.cause ?? null;
    userAgentRepeated = answer.userAgentRepeated === true;
    if (answer.reason !== 'OK') {
      return sendJson(response, 200, { status: 200, data: {
        reason: answer.reason, url: job.url, finalUrl: answer.finalUrl ?? null, statusCode: answer.statusCode ?? null,
        ...(answer.reason === 'TOO_LARGE' ? { maxBytes: job.maxBytes, totalSize: answer.totalSize ?? null, message: FETCH_TOO_LARGE_MESSAGE } : {}),
        ...(answer.cause ? { cause: answer.cause } : {}),
      } });
    }
    response.writeHead(200, {
      'Content-Type': 'application/octet-stream',
      'X-Fetch-Reason': 'OK',
      'X-Fetch-Final-Url': encodeURI(answer.finalUrl),
      'X-Fetch-Status': String(answer.statusCode),
      'X-Fetch-Content-Type': String(answer.contentType ?? '').slice(0, 200).replace(/[^\x20-\x7e]/g, ''),
      'X-Fetch-Offset': String(job.offset),
      'X-Fetch-Max-Bytes': String(job.maxBytes),
      ...(answer.totalSize !== null ? { 'X-Fetch-Total-Size': String(answer.totalSize) } : {}),
    });
    await new Promise(resolve => {
      answer.stream.on('data', chunk => { bytes += chunk.length; });
      answer.stream.on('error', () => { reason = 'FETCH_INTERRUPTED'; response.destroy(); resolve(); });
      response.on('close', () => { answer.abort(); resolve(); });
      answer.stream.on('end', () => {
        if (answer.isOverCap()) {
          // over the cap: the bytes up to it are written, then the connection ends without the chunked body's end
          reason = 'TOO_LARGE';
          response.socket?.end();
        } else {
          response.end();
        }
        resolve();
      });
      answer.stream.pipe(response, { end: false });
    });
  } catch (error) {
    const statusCode = error.statusCode ?? 500;
    reason = `HTTP_${statusCode}`;
    if (!response.headersSent) sendError(response, statusCode, String(error.message ?? error).split('\n')[0]);
  } finally {
    activeFetches.set(callerClass, (activeFetches.get(callerClass) ?? 1) - 1);
    log('info', 'fetch', { callerClass, reason, host: job ? hostOf(job.url) : null, offset: job?.offset ?? null, maxBytes: job?.maxBytes ?? null, bytes, totalMs: Date.now() - startedAt,
      ...(cause ? { cause: formatCause(cause) } : {}), ...(userAgentRepeated ? { userAgentRepeated } : {}) });
  }
};

/**
 * Ready once Chrome runs (with RENDER_CHROME_SANDBOX=1: while its processes read `on`) and, with peers, the first peer
 * round ended (whatever it found); a lost peer never changes it, a drain neither. Never again once the shutdown began.
 */
const isReady = () => !closing && isChromeReady() && (FAKE_SESSIONS || !CHROME_SANDBOX || isChromeSandboxOn()) && (!PEER_MODE || (peers?.hasRun ?? false));

const health = () => ({
  status: isReady() ? 'ok' : 'starting',
  contractVersion: CONTRACT_VERSION,
  chromeVersion: FAKE_SESSIONS ? null : (renderer.isReady() ? renderer.chrome.version() : null),
  role: ROLE,
  features: [...(SERVES_SESSIONS ? SESSION_FEATURES.filter(feature => !(feature in UNAVAILABLE_SESSION_FEATURES)) : []), 'fileFetch', ...(SERVES_SCREENSHOTS ? statelessRouteFeatures(OWN_PAGE) : [])],
  ...(SERVES_SESSIONS && Object.keys(UNAVAILABLE_SESSION_FEATURES).length ? { unavailableFeatures: UNAVAILABLE_SESSION_FEATURES } : {}),
  limits: { ...settingsView(), captureStoreBytes: CAPTURE_STORE_BYTES },
  chromeSandbox: isChromeSandboxOn(),
  chromeSandboxState: chromeSandboxState(),
  chromeSandboxRequired: CHROME_SANDBOX,
  egressProxy: { configured: EGRESS_PROXY !== null, selfTest: egressSelfTest },
  rendererCaps: { heapBytes: RENDERER_CAPS.heapBytes, wasmBytes: RENDERER_CAPS.wasmBytes },
  rendererOomScore: rendererOomWatch?.state() ?? null,
  ...(sessions ? {
    sessions: sessions.openByClass(),
    pod: { incarnation: INCARNATION },
    caps: sessionCaps(),
    draining: isDraining() || closing,
    peerService: PEER_SERVICE,
    ...(PEER_MODE ? { peers: peers?.stats() ?? { seen: 0, reachable: 0, checkedAt: null, drainingPeers: [], unreachablePeers: [] } } : {}),
  } : {}),
});

/** A handler that throws must not end the process: logged, and a 500 when no answer started yet. */
const guarded = (handle, request, response, ...args) =>
  void handle(request, response, ...args).catch(error => {
    log('error', 'request failed', { path: (request.url ?? '').split('?')[0], error: String(error.message ?? error).split('\n')[0] });
    if (!response.headersSent) sendError(response, 500, 'internal error');
    else response.destroy();
  });

const server = http.createServer((request, response) => {
  const url = new URL(request.url ?? '/', 'http://renderer');
  if (request.method === 'GET' && url.pathname === '/healthz') {
    return sendJson(response, isReady() ? 200 : 503, healthViewFor(health(), callers.resolve(request) !== null));
  }
  if (SERVES_SCREENSHOTS && request.method === 'POST' && (url.pathname === SCREENSHOT_ROUTE || url.pathname === '/api/batch' + SCREENSHOT_ROUTE)) {
    return guarded(handleScreenshot, request, response);
  }
  if (request.method === 'POST' && url.pathname === FETCH_ROUTE) {
    trackInFlight(response);
    return guarded(handleFetch, request, response);
  }
  if (SERVES_SESSIONS && request.method === 'POST' && url.pathname.startsWith(SESSION_PREFIX)) {
    const action = url.pathname.slice(SESSION_PREFIX.length);
    if (SESSION_ACTIONS.includes(action)) {
      trackInFlight(response);
      return guarded(handlePublicSession, request, response, action);
    }
  }
  sendError(response, 404, `not found (this process serves the role ${ROLE})`);
});
server.requestTimeout = REQUEST_TIMEOUT_MS + FALLBACK_EXTRA_MS + 10_000;
// no route takes a WebSocket: an upgrade (a page in the pod's own Chrome reaching loopback) is cut at once
server.on('upgrade', (request, socket) => socket.destroy());

const peerServer = SERVES_SESSIONS
  ? http.createServer((request, response) => {
    const url = new URL(request.url ?? '/', 'http://renderer');
    response.setHeader('X-Render-Incarnation', INCARNATION);
    if (request.method === 'GET' && url.pathname === '/metrics') {
      if (!metricsAccessAllowed(request)) return sendError(response, 401, 'metrics need the metrics token (Authorization: Bearer), or a request from inside the pod while RENDER_METRICS_TOKEN is unset');
      const page = metrics.render();
      response.writeHead(200, { 'Content-Type': METRICS_CONTENT_TYPE, 'Content-Length': Buffer.byteLength(page) });
      return void response.end(page);
    }
    if (!peerTokenMatches(request)) return sendError(response, 401, 'missing or wrong X-Render-Peer-Token');
    if (request.method === 'GET' && url.pathname === PEER_STATE_PATH) {
      if (!closing) peers?.register(request.headers[PEER_HEADER], request.socket.remoteAddress);
      return sendJson(response, 200, peerState());
    }
    // the shutdown phase: the peer port stays open until the process exits; a session route answers podGone (a create 429)
    if (request.method === 'POST' && url.pathname.startsWith(SESSION_PREFIX)) {
      const action = url.pathname.slice(SESSION_PREFIX.length);
      if (SESSION_ACTIONS.includes(action)) {
        trackInFlight(response);
        return guarded(handlePeerSession, request, response, action);
      }
    }
    sendError(response, 404, 'not found on the peer port');
  })
  : null;
if (peerServer) {
  peerServer.requestTimeout = server.requestTimeout;
  peerServer.on('upgrade', (request, socket) => socket.destroy());
}

const listen = (target, port) => new Promise((resolve, reject) => {
  target.once('error', reject);
  target.listen(port, () => {
    target.off('error', reject);
    resolve(target.address().port);
  });
});

// Every await of the start checks `closing`: a signal during the start (handled like any signal: drain with nothing to
// wait for, then closeAndExit) leaves the rest undone, so no listener opens and no session is taken after it.
(async () => {
  // the peer port first: the peer table targets its port, and others may register before the public port opens
  const peerPort = peerServer ? await listen(peerServer, PEER_PORT) : null;
  if (closing) return;
  if (PEER_MODE) peers = createPeers({ serviceName: PEER_SERVICE, port: peerPort, incarnation: INCARNATION, peerToken: PEER_TOKEN, log });
  const port = await listen(server, PORT);
  if (closing) return;
  log('info', 'listening', {
    port,
    peerPort: peerPort ?? undefined,
    role: ROLE,
    contractVersion: CONTRACT_VERSION,
    auth: callers.isAuthEnabled ? 'on' : 'off (no RENDER_TOKENS_*)',
    callerClasses: callers.classes,
    pages: SERVES_SCREENSHOTS ? Object.fromEntries(callers.classes.map(callerClass => [callerClass, laneFor(callerClass).maxActive])) : undefined,
    sessions: SERVES_SESSIONS ? sessionCaps() : undefined,
    pod: SERVES_SESSIONS ? INCARNATION : undefined,
    peerService: PEER_SERVICE ?? undefined,
    peerToken: SERVES_SESSIONS ? (PEER_TOKEN ? 'on' : 'off') : undefined,
    sessionIdleSeconds: SESSION_LIMITS ? SESSION_LIMITS.idleMs / 1000 : undefined,
    sessionMaxSeconds: SESSION_LIMITS ? SESSION_LIMITS.maxAgeMs / 1000 : undefined,
    drainTimeoutSeconds: DRAIN_TIMEOUT_MS !== null ? DRAIN_TIMEOUT_MS / 1000 : undefined,
    queueMax: QUEUE_MAX,
    chromeSandboxRequired: CHROME_SANDBOX,
    camoufox: SERVES_SCREENSHOTS ? CAMOUFOX_ENABLED : undefined,
    ownPageHosts: SERVES_SCREENSHOTS ? (OWN_PAGE ? OWN_PAGE.hosts.size : 0) : undefined,
    metricsToken: SERVES_SESSIONS ? (METRICS_TOKEN ? 'on' : 'off (loopback only)') : undefined,
    egressProxy: EGRESS_PROXY ? EGRESS_PROXY.server : 'off',
    rendererHeapBytes: RENDERER_CAPS.heapBytes,
    rendererWasmBytes: RENDERER_CAPS.wasmBytes,
  });
  if (FIXTURE_HOSTS.size > 0) log('warn', 'test fixture hosts pass the address guard', { hosts: [...FIXTURE_HOSTS] });
  const peersStarted = peers ? peers.start().then(() => { if (!closing) log('info', 'first peer round', peers.stats()); }) : Promise.resolve();
  if (FAKE_SESSIONS) {
    await fakeSessions.startFakeChrome();
    if (closing) return;
    fakeChromeReady = true;
    log('warn', 'test sessions without Chrome (RENDER_TEST_FAKE_SESSIONS)');
  } else {
    // a shutdown during the launch exits without waiting for it: Patchright kills the Chrome it is starting on exit
    // with the sandbox on, a Chrome that cannot start sandboxed, or that runs without it by its processes, ends the
    // start (exit 1): never a silent --no-sandbox, never a sandbox reported that the processes do not have
    if (EGRESS_PROXY) {
      // the proxy's Service address: an answer from any other address went around the proxy (lib/guard.mjs)
      setProxyEndpoint(await resolveProxyEndpoint(EGRESS_PROXY));
      setActiveEgressProxy(EGRESS_PROXY);
      setEgressFetchAgents(new EgressFetchAgents(EGRESS_PROXY));
    }
    const launched = await launchChrome({ sandbox: CHROME_SANDBOX, rendererCaps: RENDERER_CAPS, proxyServer: EGRESS_PROXY?.server ?? null, insecureOriginsTreatedAsSecure: ownPageSecureOriginsOf(OWN_PAGE) });
    if (closing) return;
    if (EGRESS_PROXY) {
      // a site's own login challenge never gets the proxy credential; then the proxy must refuse a forged credential,
      // accept the context's own, and refuse loopback (no bypass) — else the start fails
      await refuseServerChallengesWithProxyCredentials(launched);
      const selfTest = await runEgressSelfTest(launched, EGRESS_PROXY, { loopbackPort: port });
      // the renderer's own fetches (Node, not Chrome) through the proxy too, with a credential as long as the longest
      // context's: Node honours proxyEnv, the connection ends at the proxy, the proxy accepts that lifetime
      const fetchSelfTest = await runEgressFetchSelfTest(EGRESS_PROXY, { loopbackPort: port, longestLifetimeSeconds: longestCredentialLifetimeSeconds({ sessionMaxAgeMs: SESSION_LIMITS?.maxAgeMs ?? null }) });
      if (closing) return;
      egressSelfTest = 'passed';
      startRevocationRetries({ log });
      log('info', 'egress proxy self-test passed', { proxy: EGRESS_PROXY.server, steps: [...selfTest.steps, ...fetchSelfTest.steps] });
    }
    rendererOomWatch = watchRendererOomScores(launched, { log });
    const chrome = await renderer.start(launched);
    chrome.on('disconnected', () => {
      // closeAndExit closes Chrome itself: a wanted shutdown ends with 0, only an unexpected loss with 1
      if (closing) return;
      log('error', 'chrome disconnected — exiting so the orchestrator restarts the service');
      process.exit(1);
    });
    const sandboxState = chromeSandboxStateOf(chrome);
    log('info', 'chrome ready', { version: chrome.version(), sandbox: sandboxState?.state ?? null, sandboxRequired: CHROME_SANDBOX, cookieList: getCookieFiltersEngine() !== null });
    // the processes Chrome starts later (a renderer per new page) are read again on a timer: a renderer without its
    // filter or a --no-sandbox turns the state to mismatch, and with the sandbox required ends the process (exit 1)
    watchChromeSandbox(chrome, {
      onViolation: (reasons, offenders) => {
        log('error', 'chrome runs a process without its sandbox', { sandbox: 'mismatch', sandboxRequired: CHROME_SANDBOX, reasons, offenders });
        if (!CHROME_SANDBOX) return;
        // the offending processes die at once, /healthz turns 503 (isReady() reads the state), and the process ends
        // after its sessions closed: the orchestrator starts a clean Chrome
        for (const pid of offenders) {
          try {
            process.kill(pid, 'SIGKILL');
          } catch (error) {
            log('error', 'an unsandboxed chrome process could not be killed', { pid, error: String(error.message ?? error) });
          }
        }
        void (sessions?.closeAll('sandboxLost') ?? Promise.resolve()).finally(() => process.exit(1));
      },
    });
    if (sandboxState?.state !== 'on') log('warn', 'chrome runs without its sandbox: one renderer exploit reaches every session of this pod (RENDER_CHROME_SANDBOX=1 under gVisor)', { sandbox: sandboxState?.state ?? null, reasons: sandboxState?.reasons ?? [] });
  }
  await peersStarted;
})().catch(error => {
  // a start that fails because the shutdown runs is no failure: closeAndExit ends the process with 0
  if (closing) return;
  log('error', 'startup failed', { error: String(error.message ?? error) });
  process.exit(1);
});

/** Sets `closing` before it closes Chrome (signals are handled in this file only: launchChrome leaves them to the server). */
const closeAndExit = async (signal, outcome) => {
  if (closing) return;
  const starting = !isReady();
  closing = true;
  log('info', 'shutting down', { signal, ...(starting ? { starting: true } : {}), ...(outcome ? { drain: outcome, open: sessions?.countOpen() ?? 0, inFlight } : {}) });
  server.close();
  // the peer port stays open until the exit: /peer/state names this pod `closing`, so its peers count it draining
  peers?.stop();
  await sessions?.closeAll('shutdown');
  // before the start ended there is no Chrome to close (renderer.close() is then a no-op)
  await renderer.close();
  process.exit(0);
};

/**
 * With peers the first signal drains (sessions stay reachable through the peer table), a second one closes at once.
 * During the start the drain finds no session and no request and ends at once ('empty').
 */
const onSignal = signal => {
  if (!drain) return void closeAndExit(signal, null);
  if (drain.state === 'running') {
    log('info', 'draining', { signal, open: sessions.countOpen(), inFlight, timeoutSeconds: DRAIN_TIMEOUT_MS / 1000 });
    void drain.begin().then(outcome => closeAndExit(signal, outcome));
    return;
  }
  void drain.force();
};
// a signal that arrived while the modules loaded is handled here as if it arrived now
takeOverSignals(onSignal);
