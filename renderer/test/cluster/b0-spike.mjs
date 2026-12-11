// B0 spike of the browser's multi-tenant plan: run INSIDE a renderer session pod on the cluster (gVisor), as the pod's
// own user, with the image of this release. It reads what only the cluster can show and prints one JSON report; nothing
// is sent anywhere. The steps and how to read the report: the package's docs/b0-spike-runbook.md.
//
//   kubectl exec <pod> -- env XAUTHORITY=/tmp/.Xauthority node /app/test/cluster/b0-spike.mjs \
//     [--token-file /var/run/secrets/browser-renderer/prod] [--pages 5] [--oom]
//
// Sections: runtime (kernel, seccomp, cgroup memory), server (the pod's own Chrome: /healthz and every Chrome process
// from /proc — Seccomp, Seccomp_filters, NSpid, namespaces readable or not, oom_score_adj), sandbox (an own sandboxed
// Chrome launch: the state and its reasons), proxy (with RENDER_EGRESS_PROXY_*: every request kind with the context
// credential, `<-loopback>` literals), caps (heap and Wasm caps, renderer RSS against the JS heap: the per-renderer
// native allowance), focus (focus emulation on headed pages), downloads (a per-context download directory beside
// Playwright's own handling), memory (the pod's cgroup memory idle and with pages open), oom (only with --oom: native
// memory until something dies — may end the whole pod; read `kubectl get pod` afterwards).
import crypto from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { chromium } from 'patchright';
import { chromeSandboxStateOf, launchChrome } from '../../lib/chrome.mjs';
import { findForbiddenSandboxSwitches, readChromeProcessTree, splitCommandLine } from '../../lib/chrome-sandbox-state.mjs';
import {
  contextProxyOption, createContextCredential, egressProxySettingsFromEnv, refuseServerChallengesWithProxyCredentials,
  runEgressSelfTest, SELF_TEST_HOST,
} from '../../lib/egress-proxy.mjs';

const argument = (name, fallback = null) => {
  const index = process.argv.indexOf(name);
  return index >= 0 ? (process.argv[index + 1] ?? true) : fallback;
};
const TOKEN_FILE = argument('--token-file');
const PAGES = Number(argument('--pages', '5'));
const RUN_OOM = process.argv.includes('--oom');
const sleep = milliseconds => new Promise(resolve => setTimeout(resolve, milliseconds));
const read = file => { try { return fs.readFileSync(file, 'utf8'); } catch (error) { return `unreadable (${error.code})`; } };
const readLink = file => { try { return fs.readlinkSync(file); } catch (error) { return `unreadable (${error.code})`; } };
const statusField = (status, name) => (new RegExp(`^${name}:\\s*(.*)$`, 'm').exec(status) ?? [])[1] ?? null;
const report = { startedAt: new Date().toISOString(), node: process.version };
const step = async (name, run) => {
  const startedAt = Date.now();
  try {
    report[name] = { ...(await run()), ms: Date.now() - startedAt };
  } catch (error) {
    report[name] = { error: String(error?.message ?? error).split('\n')[0], ms: Date.now() - startedAt };
  }
};

/** cgroup v2 (or v1) memory of the pod as seen from inside. */
const cgroupMemory = () => {
  const v2 = '/sys/fs/cgroup';
  const current = read(`${v2}/memory.current`).trim();
  if (!current.startsWith('unreadable')) {
    return { cgroup: 'v2', currentBytes: Number(current), maxBytes: read(`${v2}/memory.max`).trim(), events: read(`${v2}/memory.events`).trim().split('\n') };
  }
  return { cgroup: 'v1', currentBytes: Number(read('/sys/fs/cgroup/memory/memory.usage_in_bytes').trim()) || null, maxBytes: read('/sys/fs/cgroup/memory/memory.limit_in_bytes').trim() };
};

/** Every Chrome process of the pod, as /proc shows it (gVisor names no NSpid and no Seccomp_filters). */
const describeChromeProcesses = () => fs.readdirSync('/proc').filter(pid => /^\d+$/.test(pid)).flatMap(pid => {
  const cmdline = read(`/proc/${pid}/cmdline`).replace(/\0/g, ' ');
  if (!cmdline.startsWith('/opt/google/chrome/chrome')) return [];
  const status = read(`/proc/${pid}/status`);
  return [{
    pid: Number(pid),
    type: (/--type=(\S+)/.exec(cmdline) ?? [])[1] ?? 'browser',
    parentPid: Number(statusField(status, 'PPid')),
    seccomp: statusField(status, 'Seccomp'),
    seccompFilters: statusField(status, 'Seccomp_filters'),
    nsPid: statusField(status, 'NSpid'),
    namespaces: Object.fromEntries(['pid', 'net', 'user', 'mnt'].map(name => [name, readLink(`/proc/${pid}/ns/${name}`)])),
    oomScoreAdj: read(`/proc/${pid}/oom_score_adj`).trim(),
    rssKb: Number((statusField(status, 'VmRSS') ?? '0').split(' ')[0]),
    forbiddenSwitches: findForbiddenSandboxSwitches(splitCommandLine(cmdline)),
  }];
});

await step('runtime', async () => ({
  kernel: os.release(),
  uid: process.getuid(),
  ownSeccomp: statusField(read('/proc/self/status'), 'Seccomp'),
  ownSeccompFilters: statusField(read('/proc/self/status'), 'Seccomp_filters'),
  ownNsPid: statusField(read('/proc/self/status'), 'NSpid'),
  memoryIdle: cgroupMemory(),
}));

await step('server', async () => {
  const headers = TOKEN_FILE ? { 'X-Render-Token': fs.readFileSync(TOKEN_FILE, 'utf8').trim() } : {};
  const health = await (await fetch('http://127.0.0.1:8080/healthz', { headers })).json();
  if (TOKEN_FILE) {
    // a session with a page, so the server's Chrome has renderers to read
    await fetch('http://127.0.0.1:8080/browser/session/open', { method: 'POST', headers: { ...headers, 'Content-Type': 'application/json' }, body: '{}' });
    await sleep(6000);
  }
  return {
    health: { status: health.status, chromeVersion: health.chromeVersion, chromeSandboxState: health.chromeSandboxState ?? 'needs --token-file', egressProxy: health.egressProxy, rendererOomScore: health.rendererOomScore },
    processes: describeChromeProcesses(),
  };
});

let browser = null;
await step('sandbox', async () => {
  const settings = egressProxySettingsFromEnv(process.env);
  browser = await launchChrome({ sandbox: true, headless: false, proxyServer: settings?.server ?? null, rendererCaps: { heapBytes: 512 * 1024 * 1024, wasmBytes: 64 * 1024 * 1024 } });
  const state = chromeSandboxStateOf(browser);
  const context = await browser.newContext();
  await context.newPage();
  await sleep(1000);
  const tree = readChromeProcessTree({ rootPids: state.rootPids }) ?? [];
  await context.close();
  return { state: state.state, reasons: state.reasons, processes: tree.map(({ pid, type, seccomp, seccompFilters, namespaces, forbiddenSwitches }) => ({ pid, type, seccomp, seccompFilters, namespaces, forbiddenSwitches })) };
});

if (browser === null) {
  // without a sandboxed Chrome the rest is meaningless: the matrix row is "no-go" already
  process.stdout.write(`${JSON.stringify(report, null, 2)}\n`);
  process.exit(0);
}

await step('proxy', async () => {
  const settings = egressProxySettingsFromEnv(process.env);
  if (!settings) return { skipped: 'RENDER_EGRESS_PROXY_* not set in this pod' };
  await refuseServerChallengesWithProxyCredentials(browser);
  const selfTest = await runEgressSelfTest(browser, settings, { loopbackPort: 8080 }).catch(error => ({ passed: false, error: String(error.message) }));
  const metrics = async () => (await fetch(`${settings.controlUrl.href.replace(/\/$/, '')}/metrics`, { headers: { Authorization: `Bearer ${settings.controlToken}` } })).text();
  const tenant = `b0-${crypto.randomBytes(3).toString('hex')}`;
  const credential = createContextCredential(settings, { tenant, lifetimeSeconds: 600 });
  const context = await browser.newContext({ proxy: contextProxyOption(settings, credential), serviceWorkers: 'block' });
  const page = await context.newPage();
  const kinds = {};
  const nonce = () => crypto.randomBytes(8).toString('hex');
  const pageNonce = nonce();
  const loaded = await page.goto(`http://${SELF_TEST_HOST}/${pageNonce}`).then(response => response.text()).catch(error => String(error.message));
  kinds.page = loaded.trim() === `ok ${pageNonce}` ? 'authenticated' : `failed: ${loaded.slice(0, 80)}`;
  Object.assign(kinds, await page.evaluate(async ({ host, nonces }) => {
    const outcome = {};
    outcome.fetch = await fetch(`http://${host}/${nonces[0]}`).then(response => response.text()).then(text => (text.startsWith('ok') ? 'authenticated' : text), error => String(error));
    const worker = new Worker(URL.createObjectURL(new Blob([`fetch('http://${host}/${nonces[1]}').then(r => r.text()).then(t => postMessage(t), e => postMessage(String(e)))`], { type: 'text/javascript' })));
    outcome.dedicatedWorker = await new Promise(resolve => { worker.onmessage = event => resolve(String(event.data).startsWith('ok') ? 'authenticated' : event.data); setTimeout(() => resolve('timeout'), 8000); });
    const nested = new Worker(URL.createObjectURL(new Blob([`const inner = new Worker(URL.createObjectURL(new Blob([\"fetch('http://${host}/${nonces[2]}').then(r => r.text()).then(t => postMessage(t), e => postMessage(String(e)))\"], { type: 'text/javascript' }))); inner.onmessage = event => postMessage(event.data);`], { type: 'text/javascript' })));
    outcome.nestedWorker = await new Promise(resolve => { nested.onmessage = event => resolve(String(event.data).startsWith('ok') ? 'authenticated' : event.data); setTimeout(() => resolve('timeout'), 8000); });
    outcome.webSocket = await new Promise(resolve => { const socket = new WebSocket('wss://example.com/'); socket.onopen = () => resolve('open'); socket.onerror = () => resolve('error (see proxy counts)'); setTimeout(() => resolve('timeout'), 8000); });
    const link = document.createElement('link');
    link.rel = 'prefetch';
    link.href = `http://${host}/${nonces[3]}`;
    document.head.appendChild(link);
    const frame = document.createElement('iframe');
    frame.src = `http://${host}/${nonces[4]}`;
    document.body.appendChild(frame);
    await new Promise(resolve => setTimeout(resolve, 3000));
    outcome.sharedWorker = typeof SharedWorker;
    return outcome;
  }, { host: SELF_TEST_HOST, nonces: [nonce(), nonce(), nonce(), nonce(), nonce()] }));
  const literals = {};
  for (const url of ['http://127.0.0.1:8080/healthz', 'http://[::1]:8081/metrics', 'http://localhost:8081/peer/state', 'http://169.254.169.254/']) {
    const response = await page.goto(url, { timeout: 15_000 }).catch(error => ({ status: () => `error ${String(error.message).split('\n')[0]}`, text: async () => '' }));
    literals[url] = { status: response.status(), proxyRefusal: (await response.text().catch(() => '')).includes('egress refused') };
  }
  const page2 = await metrics();
  await context.close();
  return {
    selfTest,
    kinds,
    literals,
    proxyCounts: page2.split('\n').filter(line => line.includes(`tenant="${tenant}"`) || line.startsWith('egress_proxy_requests_total{tenant=""')),
    note: 'every kind must read authenticated (or its CONNECT/http count under the tenant); a 407 count under tenant="" with outcome unauthenticated is a request kind Chrome sent without the credential',
  };
});

await step('caps', async () => {
  const context = await browser.newContext();
  const page = await context.newPage();
  const cdp = await context.newCDPSession(page);
  await cdp.send('Performance.enable');
  const wasm = await page.evaluate(() => { try { new WebAssembly.Memory({ initial: 2048 }); return 'grew past 64 MiB'; } catch (error) { return error.name; } });
  const rendererOf = () => (readChromeProcessTree({ rootPids: chromeSandboxStateOf(browser).rootPids }) ?? []).filter(entry => entry.type === 'renderer');
  const rss = pid => Number((statusField(read(`/proc/${pid}/status`), 'VmRSS') ?? '0').split(' ')[0]) * 1024;
  const samples = [];
  for (const nativeMiB of [0, 64, 256]) {
    await page.evaluate(megabytes => {
      window.heldBuffers = [];
      const canvas = document.createElement('canvas');
      canvas.width = 4096; canvas.height = Math.max(1, Math.floor((megabytes * 1024 * 1024) / (4096 * 4 * 2)));
      canvas.getContext('2d').fillRect(0, 0, canvas.width, canvas.height);
      window.heldCanvas = canvas;
      for (let index = 0; index < megabytes / 2; index++) window.heldBuffers.push(new Uint8Array(1024 * 1024).fill(1));
    }, nativeMiB);
    await sleep(1000);
    const metrics = Object.fromEntries((await cdp.send('Performance.getMetrics')).metrics.map(entry => [entry.name, entry.value]));
    samples.push({ nativeMiB, renderers: rendererOf().map(entry => ({ pid: entry.pid, rssBytes: rss(entry.pid) })), jsHeapUsedBytes: metrics.JSHeapUsedSize });
  }
  const crashed = new Promise(resolve => page.once('crash', () => resolve('renderer crashed at the heap cap')));
  void page.evaluate(() => { const held = []; for (;;) held.push(new Array(1e6).fill(Math.random())); }).catch(() => {});
  const heap = await Promise.race([crashed, sleep(90_000).then(() => 'no crash within 90 s')]);
  await context.close().catch(() => {});
  return { wasmAbove64MiB: wasm, heapAbove512MiB: heap, nativeAllowanceSamples: samples, note: 'per-renderer native allowance ≈ renderer RSS − JS heap at the page sizes the hosts expect; RSS under gVisor is the Sentry\'s accounting' };
});

await step('focus', async () => {
  const context = await browser.newContext();
  const watched = await context.newPage();
  const other = await context.newPage();
  await watched.setContent('<p>watched</p>');
  await watched.evaluate(() => { window.focusLog = []; for (const type of ['focus', 'blur', 'visibilitychange']) window.addEventListener(type, () => window.focusLog.push(`${type}:${document.visibilityState}:${document.hasFocus()}`)); });
  const round = async () => {
    for (let index = 0; index < 5; index++) {
      await other.bringToFront();
      await sleep(150);
      await watched.bringToFront();
      await sleep(150);
    }
    return watched.evaluate(() => ({ events: window.focusLog.splice(0), hasFocus: document.hasFocus(), visibilityState: document.visibilityState }));
  };
  const withoutEmulation = await round();
  const cdp = await context.newCDPSession(watched);
  await cdp.send('Emulation.setFocusEmulationEnabled', { enabled: true });
  const withEmulation = await round();
  await context.close();
  return { withoutEmulation, withEmulation, note: 'with emulation the watched page must record no blur/visibilitychange caused by the other window' };
});

await step('downloads', async () => {
  const perContextDirectory = fs.mkdtempSync(path.join(os.tmpdir(), 'b0-context-downloads-'));
  const context = await browser.newContext({ acceptDownloads: true });
  const page = await context.newPage();
  const contextId = context._connection?.toImpl?.(context)?._browserContextId ?? null;
  const browserSession = await browser.newBrowserCDPSession();
  let setResult = 'not tried (no browserContextId)';
  if (contextId) {
    setResult = await browserSession.send('Browser.setDownloadBehavior', { behavior: 'allowAndName', browserContextId: contextId, downloadPath: perContextDirectory, eventsEnabled: true }).then(() => 'accepted', error => `refused: ${error.message}`);
  }
  const downloading = page.waitForEvent('download', { timeout: 15_000 });
  await page.setContent('<a id="d" download="b0.txt">x</a>');
  await page.evaluate(() => { const link = document.getElementById('d'); link.href = URL.createObjectURL(new Blob(['b0 download'])); link.click(); });
  const download = await downloading.catch(error => ({ error: error.message }));
  await sleep(1500);
  const playwrightPath = download.path ? await download.path().catch(error => `error: ${error.message}`) : download.error;
  const inPerContextDirectory = fs.readdirSync(perContextDirectory);
  await context.close();
  fs.rmSync(perContextDirectory, { recursive: true, force: true });
  return { setDownloadBehavior: setResult, filesInPerContextDirectory: inPerContextDirectory, playwrightPath, note: 'the renderer keeps the shared 0700 directory unless the file lands in the per-context directory AND Playwright still names it' };
});

await step('memory', async () => {
  const idle = cgroupMemory();
  const contexts = [];
  for (let index = 0; index < PAGES; index++) {
    const context = await browser.newContext();
    const page = await context.newPage();
    await page.evaluate(() => { window.held = Array.from({ length: 32 }, () => new Uint8Array(1024 * 1024).fill(2)); });
    contexts.push(context);
  }
  await sleep(2000);
  const loaded = cgroupMemory();
  const processes = describeChromeProcesses();
  for (const context of contexts) await context.close();
  return { idleBytes: idle.currentBytes, loadedBytes: loaded.currentBytes, pagesOpen: PAGES, chromeRssKb: processes.reduce((sum, entry) => sum + entry.rssKb, 0), limit: loaded.maxBytes };
});

if (RUN_OOM) {
  // printed first: the pod may not survive this step
  process.stdout.write(`${JSON.stringify(report, null, 2)}\n`);
  await step('oom', async () => {
    const events = [];
    browser.on('disconnected', () => events.push({ at: Date.now(), event: 'browser process gone' }));
    const contexts = [];
    for (let index = 0; index < 20; index++) {
      const context = await browser.newContext();
      const page = await context.newPage();
      page.on('crash', () => events.push({ at: Date.now(), event: `renderer of page ${index} crashed` }));
      void page.evaluate(() => { window.native = []; setInterval(() => { const canvas = document.createElement('canvas'); canvas.width = 8192; canvas.height = 8192; canvas.getContext('2d').fillRect(0, 0, 8192, 8192); window.native.push(canvas); }, 50); }).catch(() => {});
      contexts.push(context);
    }
    await sleep(60_000);
    return { events, memory: cgroupMemory(), note: 'if this line is missing, the whole pod ended: kubectl get pod -o jsonpath={.status.containerStatuses[0].lastState}' };
  });
}

await browser.close().catch(() => {});
process.stdout.write(`${JSON.stringify(report, null, 2)}\n`);
process.exit(0);
