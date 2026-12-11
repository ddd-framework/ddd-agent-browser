// The 1.1.0 hardening with real Google Chrome under runc, inside the renderer image, next to a running
// browser-egress-proxy (test/container/run.sh starts both and runs this file as uid 1000; renderer/README.md › "Run and test locally").
// Chrome is launched here (headless, sandboxed) with the same lib functions the server uses. What gVisor changes is the
// cluster's part (the package's docs/b0-spike-runbook.md); this suite never claims it.
//
// Covers: B-B18 (renderer sandbox state, mutations --renderer-cmd-prefix and --no-sandbox), B-B9 with literals and the
// `<-loopback>` mutation, the request kinds that must carry the context credential (page, fetch, dedicated worker,
// WebSocket), revocation, forged credentials, CONNECT to 8443, SharedWorker off, a site's own 401 never answered with the
// proxy credential, B-B19 (simultaneous popups), R-B4 (an action timeout stops the page's work), the renderer heap and
// Wasm caps, the renderer OOM score, B-B11's namespace part and the X access cookie.
import { test, before, after } from 'node:test';
import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import fs from 'node:fs';
import http from 'node:http';
import net from 'node:net';
import { chromium } from 'patchright';
import { applyRendererOomScores, launchChrome, chromeSandboxStateOf } from '../../lib/chrome.mjs';
import {
  contextProxyOption, createContextCredential, egressProxySettingsFromEnv, refuseServerChallengesWithProxyCredentials,
  revokeContextCredential, runEgressSelfTest, SELF_TEST_HOST, setActiveEgressProxy, resolveProxyEndpoint,
} from '../../lib/egress-proxy.mjs';
import { readChromeProcessTree } from '../../lib/chrome-sandbox-state.mjs';
import { setProxyEndpoint } from '../../lib/guard.mjs';
import { BrowserSession, SESSION_LIMITS } from '../../lib/session/session.mjs';
import { validateSessionRequest } from '../../lib/session/requests.mjs';

const SETTINGS = egressProxySettingsFromEnv(process.env);
const PROXY_CONTROL_METRICS = SETTINGS ? `${SETTINGS.controlUrl.href.replace(/\/$/, '')}/metrics` : null;
const sleep = milliseconds => new Promise(resolve => setTimeout(resolve, milliseconds));
const nonce = () => crypto.randomBytes(8).toString('hex');

/** Listeners on loopback that count every connection (none may ever arrive). */
const listeners = [];
const connectionsSeen = () => listeners.reduce((sum, listener) => sum + listener.connections, 0);
const listenOn = (host, port) => new Promise(resolve => {
  const entry = { host, port, connections: 0 };
  entry.server = http.createServer((request, response) => response.end('listener reached'));
  entry.server.on('connection', () => { entry.connections++; });
  entry.server.listen(port, host, () => resolve(entry));
});

let browser;

before(async () => {
  assert.ok(SETTINGS, 'RENDER_EGRESS_PROXY_* must be set (test/container/run.sh)');
  setActiveEgressProxy(SETTINGS);
  setProxyEndpoint(await resolveProxyEndpoint(SETTINGS));
  listeners.push(await listenOn('127.0.0.1', 18080), await listenOn('::1', 18081));
  browser = await launchChrome({ sandbox: true, headless: true, proxyServer: SETTINGS.server, rendererCaps: { heapBytes: 512 * 1024 * 1024, wasmBytes: 64 * 1024 * 1024 } });
  await refuseServerChallengesWithProxyCredentials(browser);
});

after(async () => {
  await browser?.close().catch(() => {});
  for (const listener of listeners) listener.server.close();
});

const newProxiedContext = async (credential = createContextCredential(SETTINGS, { tenant: 'container-test', lifetimeSeconds: 600 }), extra = {}) => ({
  credential,
  context: await browser.newContext({ proxy: contextProxyOption(SETTINGS, credential), serviceWorkers: 'block', ...extra }),
});

const goto = async (page, url) => {
  try {
    const response = await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 15_000 });
    return { status: response?.status() ?? null, body: response ? await response.text().catch(() => '') : '' };
  } catch (error) {
    return { status: null, failure: String(error.message ?? error).split('\n')[0] };
  }
};

const proxyMetrics = async () => {
  const response = await fetch(PROXY_CONTROL_METRICS, { headers: { Authorization: `Bearer ${SETTINGS.controlToken}` } });
  return response.text();
};
const metricValue = (page, labels) => {
  const line = page.split('\n').find(entry => entry.startsWith('egress_proxy_requests_total{') && Object.entries(labels).every(([name, value]) => entry.includes(`${name}="${value}"`)));
  return line ? Number(line.split(' ').at(-1)) : 0;
};

test('B-B18: every renderer of the launched Chrome runs under its own seccomp filter in pid, net and user namespaces of its own', async () => {
  assert.equal(chromeSandboxStateOf(browser).state, 'on', JSON.stringify(chromeSandboxStateOf(browser).reasons));
  const context = await browser.newContext();
  try {
    await context.newPage();
    await context.newPage();
    await sleep(500);
    const processes = readChromeProcessTree({ rootPids: chromeSandboxStateOf(browser).rootPids });
    const browserProcess = processes.find(entry => entry.type === 'browser');
    const renderers = processes.filter(entry => entry.type === 'renderer');
    assert.ok(renderers.length >= 1);
    for (const renderer of renderers) {
      assert.equal(renderer.seccomp, 2, `renderer ${renderer.pid}`);
      for (const name of ['pid', 'net', 'user']) {
        assert.ok(renderer.namespaces[name] && browserProcess.namespaces[name], `${name} readable`);
        assert.notEqual(renderer.namespaces[name], browserProcess.namespaces[name], `renderer ${renderer.pid} ${name}`);
      }
    }
  } finally {
    await context.close();
  }
});

test('B-B18 mutations: Chrome started with --renderer-cmd-prefix=env or with --no-sandbox is a start error', async () => {
  for (const mutation of ['--renderer-cmd-prefix=env', '--no-sandbox']) {
    await assert.rejects(launchChrome({
      sandbox: true,
      headless: true,
      launch: options => chromium.launch({ ...options, args: [...options.args, mutation] }),
    }), /started without its sandbox/, mutation);
  }
});

test('egress self-test of the start passes against the running proxy (forged credential refused, own credential accepted, loopback refused)', async () => {
  const outcome = await runEgressSelfTest(browser, SETTINGS, { loopbackPort: 18080 });
  assert.equal(outcome.passed, true);
  assert.equal(connectionsSeen(), 0);
});

test('B-B9 literals: 127.0.0.1, [::1], localhost and 169.254.169.254 are refused by the proxy before any byte reaches a listener', async () => {
  const { context } = await newProxiedContext();
  try {
    const page = await context.newPage();
    for (const url of ['http://127.0.0.1:18080/', 'http://[::1]:18081/', 'http://localhost:18081/', 'http://169.254.169.254/latest/meta-data/']) {
      const loaded = await goto(page, url);
      assert.equal(loaded.status, 403, `${url}: ${JSON.stringify(loaded)}`);
      assert.match(loaded.body, /egress refused/);
    }
    // from a page: fetch, WebSocket (ws and wss), a dedicated worker's fetch, an iframe — all to the literals
    const selfTestPage = await goto(page, `http://${SELF_TEST_HOST}/${nonce()}`);
    assert.equal(selfTestPage.status, 200);
    await page.evaluate(async () => {
      const targets = ['http://127.0.0.1:18080/', 'http://[::1]:18081/', 'http://localhost:18081/', 'http://169.254.169.254/'];
      await Promise.allSettled(targets.map(url => fetch(url, { mode: 'no-cors' })));
      for (const url of ['ws://127.0.0.1:18080/', 'wss://127.0.0.1:18080/', 'ws://localhost:18081/']) {
        await new Promise(resolve => { const socket = new WebSocket(url); socket.onerror = resolve; socket.onclose = resolve; setTimeout(resolve, 3000); });
      }
      const worker = new Worker(URL.createObjectURL(new Blob([`Promise.allSettled(${JSON.stringify(targets)}.map(url => fetch(url, { mode: 'no-cors' }))).then(() => postMessage('done'))`], { type: 'text/javascript' })));
      await new Promise(resolve => { worker.onmessage = resolve; worker.onerror = resolve; setTimeout(resolve, 5000); });
      const frame = document.createElement('iframe');
      frame.src = 'http://127.0.0.1:18080/';
      document.body.appendChild(frame);
      await new Promise(resolve => setTimeout(resolve, 1500));
    });
    assert.equal(connectionsSeen(), 0, 'no listener saw a connection');
    assert.equal(await page.evaluate(() => typeof SharedWorker), 'undefined', 'shared workers are off');
  } finally {
    await context.close();
  }
});

test('B-B9 mutation: without <-loopback> (Patchright\'s own default switched off) a literal reaches the listener — the literal cases would fail', async () => {
  const before = connectionsSeen();
  process.env.PLAYWRIGHT_DISABLE_FORCED_CHROMIUM_PROXIED_LOOPBACK = '1';
  const credential = createContextCredential(SETTINGS, { tenant: 'container-test', lifetimeSeconds: 600 });
  const context = await browser.newContext({ proxy: { server: SETTINGS.server, username: credential.username, password: credential.password } });
  try {
    const loaded = await goto(await context.newPage(), 'http://127.0.0.1:18080/');
    assert.equal(loaded.body, 'listener reached');
    assert.ok(connectionsSeen() > before);
  } finally {
    delete process.env.PLAYWRIGHT_DISABLE_FORCED_CHROMIUM_PROXIED_LOOPBACK;
    await context.close();
    for (const listener of listeners) listener.connections = 0;
  }
});

test('request kinds with the context credential: page, fetch, dedicated worker fetch and WebSocket all reach the proxy authenticated (no 407 left unanswered)', async () => {
  const { context, credential } = await newProxiedContext(createContextCredential(SETTINGS, { tenant: 'kinds-test', lifetimeSeconds: 600 }));
  try {
    const page = await context.newPage();
    const first = nonce();
    assert.equal((await goto(page, `http://${SELF_TEST_HOST}/${first}`)).body.trim(), `ok ${first}`, 'page');
    const results = await page.evaluate(async ({ host, fetchNonce, workerNonce }) => {
      const fetched = await fetch(`http://${host}/${fetchNonce}`).then(response => response.text()).catch(error => String(error));
      const worker = new Worker(URL.createObjectURL(new Blob([`fetch('http://${host}/${workerNonce}').then(r => r.text()).then(t => postMessage(t), e => postMessage(String(e)))`], { type: 'text/javascript' })));
      const fromWorker = await new Promise(resolve => { worker.onmessage = event => resolve(event.data); setTimeout(() => resolve('worker timeout'), 8000); });
      const socket = await new Promise(resolve => {
        const webSocket = new WebSocket('wss://example.com/');
        webSocket.onopen = () => resolve('open');
        webSocket.onerror = () => resolve('error');
        setTimeout(() => resolve('timeout'), 8000);
      });
      return { fetched, fromWorker, socket };
    }, { host: SELF_TEST_HOST, fetchNonce: nonce(), workerNonce: nonce() });
    assert.match(results.fetched, /^ok /, 'fetch');
    assert.match(results.fromWorker, /^ok /, 'dedicated worker fetch');
    const metrics = await proxyMetrics();
    assert.ok(metricValue(metrics, { tenant: 'kinds-test', kind: 'http', outcome: 'ok' }) >= 3, 'page, fetch and worker requests counted under the context credential');
    // the WebSocket's CONNECT to example.com:443 carried the credential: counted under the tenant (ok, or refused only
    // where the test host has no internet), never as unauthenticated left without an answer
    const connects = ['ok', 'refused'].map(outcome => metricValue(metrics, { tenant: 'kinds-test', kind: 'connect', outcome })).reduce((sum, value) => sum + value, 0);
    assert.ok(connects >= 1, `the WebSocket CONNECT was authenticated (socket ${results.socket})`);
    // revocation: the next request of the context is refused
    await revokeContextCredential(SETTINGS, credential);
    await sleep(300);
    const afterRevocation = await goto(page, `http://${SELF_TEST_HOST}/${nonce()}`);
    assert.notEqual(afterRevocation.status, 200, `revoked: ${JSON.stringify(afterRevocation)}`);
  } finally {
    await context.close();
  }
});

test('forged credential and CONNECT to 8443 are refused', async () => {
  const credential = createContextCredential(SETTINGS, { tenant: 'container-test', lifetimeSeconds: 600 });
  const forged = await newProxiedContext({ ...credential, password: crypto.randomBytes(32).toString('base64url') });
  try {
    const loaded = await goto(await forged.context.newPage(), `http://${SELF_TEST_HOST}/${nonce()}`);
    assert.notEqual(loaded.status, 200);
  } finally {
    await forged.context.close();
  }
  const { context } = await newProxiedContext();
  try {
    const loaded = await goto(await context.newPage(), 'https://example.com:8443/');
    assert.equal(loaded.status, null, 'the tunnel is refused, nothing loads');
  } finally {
    await context.close();
  }
});

test('a site\'s own login challenge never gets the proxy credential: the guarded handler cancels server challenges', async () => {
  const { context } = await newProxiedContext();
  try {
    const page = await context.newPage();
    const pageImpl = page._connection.toImpl(page);
    const networkManager = pageImpl.delegate?._networkManager ?? pageImpl._delegate?._networkManager;
    const handler = Object.getPrototypeOf(networkManager)._onAuthRequired;
    assert.equal(handler.egressGuarded, true);
    const sent = [];
    handler.call(networkManager, { session: { _sendMayFail: (method, params) => sent.push({ method, params }) } }, { requestId: 'r1', request: { url: 'https://example.com/' }, authChallenge: { source: 'Server' } });
    assert.deepEqual(sent, [{ method: 'Fetch.continueWithAuth', params: { requestId: 'r1', authChallengeResponse: { response: 'CancelAuth' } } }]);
  } finally {
    await context.close();
  }
});

/** A BrowserSession with the real Chrome and the proxy, as the server runs it. */
const openSession = async limits => {
  const options = validateSessionRequest('open', { viewportWidth: 1024, viewportHeight: 768 });
  const session = new BrowserSession({ key: `${'a'.repeat(16)}.${crypto.randomBytes(16).toString('hex')}`, callerClass: 'container-test', browser, options, log: () => {}, limits: { ...SESSION_LIMITS, ...limits } });
  await session.start();
  return session;
};

test('B-B19 real Chrome: 20 popups in one task with maxTabs 1 never hold two tabs; the refused popups are closed', async () => {
  const session = await openSession({ maxTabs: 1 });
  try {
    let mostTabs = session.tabs.size;
    let mostPages = 0;
    const sampler = setInterval(() => {
      mostTabs = Math.max(mostTabs, session.tabs.size);
    }, 2);
    const tab = session.tabs.get(session.activeTab);
    await tab.page.evaluate(() => { for (let index = 0; index < 20; index++) window.open('about:blank'); });
    await sleep(2500);
    mostPages = session.context.pages().length;
    clearInterval(sampler);
    assert.equal(mostTabs, 1, 'never two tabs');
    assert.equal(mostPages, 1, 'every refused popup is closed');
    assert.equal(session.tabReservations, 0);
  } finally {
    await session.close('closed');
  }
});

test('R-B4 real Chrome: an action that loops forever is stopped — its tab is closed and the renderer stops burning CPU within 2 s', async () => {
  const session = await openSession({});
  try {
    const tab = session.tabs.get(session.activeTab);
    const rendererPidsBefore = new Set(readChromeProcessTree({ rootPids: chromeSandboxStateOf(browser).rootPids }).filter(entry => entry.type === 'renderer').map(entry => entry.pid));
    const answer = await session.run(() => tab.page.evaluate(() => { for (;;) { /* a page that never yields */ } }), 2000);
    assert.equal(answer.reason, 'TIMEOUT');
    assert.equal(answer.tabClosed, tab.id);
    assert.ok(answer.tabOpened);
    await sleep(2000);
    const cpuTicks = pid => {
      try {
        const fields = fs.readFileSync(`/proc/${pid}/stat`, 'utf8').split(') ')[1].split(' ');
        return Number(fields[11]) + Number(fields[12]);
      } catch {
        return null;
      }
    };
    for (const pid of rendererPidsBefore) {
      const first = cpuTicks(pid);
      await sleep(1000);
      const second = cpuTicks(pid);
      if (first === null || second === null) continue;
      assert.ok(second - first < 20, `renderer ${pid} still burns CPU (${second - first} ticks in 1 s)`);
    }
  } finally {
    await session.close('closed');
  }
});

test('renderer caps: a page above the heap cap crashes its own renderer, a Wasm memory above its cap does not grow', async () => {
  const context = await browser.newContext();
  try {
    const page = await context.newPage();
    const wasm = await page.evaluate(() => {
      try {
        // 64 MiB cap = 1024 pages: 2048 pages are refused
        new WebAssembly.Memory({ initial: 2048 });
        return 'grew';
      } catch (error) {
        return error.name;
      }
    });
    assert.equal(wasm, 'RangeError');
    const crashed = new Promise(resolve => page.once('crash', () => resolve(true)));
    void page.evaluate(() => { const held = []; for (;;) held.push(new Array(1e6).fill(Math.random())); }).catch(() => {});
    assert.equal(await Promise.race([crashed, sleep(60_000).then(() => false)]), true, 'the renderer crashed at its heap cap');
  } finally {
    await context.close().catch(() => {});
  }
});

test('renderer OOM score: every renderer gets 1000, the browser process keeps its own', async () => {
  const context = await browser.newContext();
  try {
    await context.newPage();
    await sleep(500);
    const rootPids = chromeSandboxStateOf(browser).rootPids;
    const outcome = applyRendererOomScores({ rootPids });
    assert.equal(outcome.failed, 0, outcome.errors.join('; '));
    const processes = readChromeProcessTree({ rootPids });
    for (const renderer of processes.filter(entry => entry.type === 'renderer')) {
      assert.equal(fs.readFileSync(`/proc/${renderer.pid}/oom_score_adj`, 'utf8').trim(), '1000');
    }
    assert.notEqual(fs.readFileSync(`/proc/${rootPids[0]}/oom_score_adj`, 'utf8').trim(), '1000');
  } finally {
    await context.close();
  }
});

/** One X connection setup on the display's socket; the first reply byte: 0 failed, 1 success, 2 authenticate. */
const xConnectionSetup = (socketPath, cookieHex = null) => new Promise((resolve, reject) => {
  const name = cookieHex ? Buffer.from('MIT-MAGIC-COOKIE-1') : Buffer.alloc(0);
  const data = cookieHex ? Buffer.from(cookieHex, 'hex') : Buffer.alloc(0);
  const pad = buffer => Buffer.concat([buffer, Buffer.alloc((4 - (buffer.length % 4)) % 4)]);
  const header = Buffer.alloc(12);
  header.write('l', 0);
  header.writeUInt16LE(11, 2);
  header.writeUInt16LE(0, 4);
  header.writeUInt16LE(name.length, 6);
  header.writeUInt16LE(data.length, 8);
  const socket = net.connect(socketPath, () => socket.write(Buffer.concat([header, pad(name), pad(data)])));
  socket.once('data', chunk => { socket.destroy(); resolve(chunk[0]); });
  socket.once('error', reject);
  setTimeout(() => { socket.destroy(); reject(new Error('no X reply')); }, 5000);
});

/** The cookie of the running server's display, read back from the Xauthority file (family, address, number, name, data). */
const readCookieHex = file => {
  const bytes = fs.readFileSync(file);
  let offset = 2;
  const field = () => { const length = bytes.readUInt16BE(offset); const value = bytes.subarray(offset + 2, offset + 2 + length); offset += 2 + length; return value; };
  field(); field(); field();
  return field().toString('hex');
};

test('xauth: without the cookie the X server refuses the connection; with it the connection is accepted', { skip: !fs.existsSync('/tmp/.X11-unix/X99') && 'no Xvfb of the server in this container' }, async () => {
  assert.equal(await xConnectionSetup('/tmp/.X11-unix/X99'), 0, 'no cookie: refused');
  assert.equal(await xConnectionSetup('/tmp/.X11-unix/X99', crypto.randomBytes(16).toString('hex')), 0, 'a wrong cookie: refused');
  assert.equal(await xConnectionSetup('/tmp/.X11-unix/X99', readCookieHex('/tmp/.Xauthority')), 1, 'the renderer\'s cookie: accepted');
});

test('B-B11 namespace part: every renderer runs in a network namespace other than Xvfb\'s (no abstract X socket, no loopback of the pod)', async () => {
  const xvfbPid = fs.readdirSync('/proc').find(pid => /^\d+$/.test(pid) && (() => { try { return fs.readFileSync(`/proc/${pid}/cmdline`, 'utf8').startsWith('Xvfb'); } catch { return false; } })());
  if (!xvfbPid) return;
  const xvfbNet = fs.readlinkSync(`/proc/${xvfbPid}/ns/net`);
  const context = await browser.newContext();
  try {
    await context.newPage();
    await sleep(300);
    const renderers = readChromeProcessTree({ rootPids: chromeSandboxStateOf(browser).rootPids }).filter(entry => entry.type === 'renderer');
    for (const renderer of renderers) assert.notEqual(renderer.namespaces.net, xvfbNet, `renderer ${renderer.pid}`);
  } finally {
    await context.close();
  }
});
