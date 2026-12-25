// The stateless render with `readWindowValue` and an own page, in a real headless Chrome in this process:
// `npm run test:local` (needs Google Chrome installed; no image, no Xvfb). The page and the image come from ONE load;
// innerWidth is the requested width; a 10,000 px page is captured whole at 1x. The own-page part needs a private IPv4
// address of this machine (a LAN address) and is skipped without one. The egress-proxy bypass of an own page is checked
// against a stand-in proxy: only the granted host on its port goes direct, a WebSocket to another port reaches the proxy.
import { test, before, after } from 'node:test';
import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import http from 'node:http';
import os from 'node:os';

process.env.RENDER_TEST_FIXTURE_HOSTS = 'fixtures.test';
const { chromium } = await import('patchright');
const { chromeArguments } = await import('../../lib/chrome-arguments.mjs');
const { PageRenderer } = await import('../../lib/renderer.mjs');
const { validateScreenshotJob } = await import('../../lib/job.mjs');
const { OWN_PAGE_TOKEN_PURPOSE, ownPageSecureOriginsOf, proxyOptionWithDirectHost } = await import('../../lib/own-page.mjs');

const OWN_PAGE_HOST = 'preview.example.com';
const KEY = crypto.createHmac('sha256', 'local-test-base-key-0123456789').update(`ddd-jwt-purpose:${OWN_PAGE_TOKEN_PURPOSE}`).digest();
const signToken = claims => {
  const encode = value => Buffer.from(JSON.stringify(value)).toString('base64url');
  const signingInput = `${encode({ typ: 'JWT', alg: 'HS256' })}.${encode(claims)}`;
  return `${signingInput}.${crypto.createHmac('sha256', KEY).update(signingInput).digest('base64url')}`;
};
const privateAddress = Object.values(os.networkInterfaces()).flat()
  .find(entry => entry && entry.family === 'IPv4' && !entry.internal && /^(10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/.test(entry.address))?.address ?? null;

/** The measurement page: the layout's own facts, written into window.pageMetrics after a short delay. */
const metricsPage = (height, delayMs = 300) => `<!doctype html><html><head><meta name="viewport" content="width=device-width">
<style>body{margin:0;font:16px sans-serif} .block{height:${height}px;background:linear-gradient(#fff,#36c)}</style></head>
<body><div class="block">draft</div><script>
setTimeout(() => { window.pageMetrics = { innerWidth: window.innerWidth, scrollHeight: document.documentElement.scrollHeight, label: 'Entwurf €' }; }, ${delayMs});
</script></body></html>`;

const PAGES = {
  '/metrics': () => metricsPage(1500),
  '/tall': () => metricsPage(10_000, 50),
  '/never': () => '<!doctype html><html><body><p>no metrics</p></body></html>',
  '/big': () => `<!doctype html><html><body><script>window.pageMetrics = 'x'.repeat(5000);</script></body></html>`,
  '/function': () => '<!doctype html><html><body><script>window.pageMetrics = function () {};</script></body></html>',
  // an own page with a stylesheet and a picture of its own origin: the page reports whether both loaded
  '/styled': () => `<!doctype html><html><head><link rel="stylesheet" href="/styled.css"></head><body>
<p id="mark">styled</p><img id="dot" src="/dot.png"><script>
window.addEventListener('load', () => { window.pageMetrics = {
  stylesheetApplied: getComputedStyle(document.getElementById('mark')).color === 'rgb(255, 0, 0)',
  pictureWidth: document.getElementById('dot').naturalWidth,
}; });
</script></body></html>`,
};
// a page with a classic 15 px scrollbar (a styled ::-webkit-scrollbar is never an overlay scrollbar, also on macOS): its
// own clientWidth and a centred block's position say at which width it was laid out
PAGES['/scrollbar'] = () => `<!doctype html><html><head><meta name="viewport" content="width=device-width"><style>
::-webkit-scrollbar { width: 15px; background: #ccc } body { margin: 0 } .tall { height: 3000px }
#centre { width: 100px; height: 40px; margin: 0 auto; background: #c00 }</style></head>
<body><div id="centre"></div><div class="tall"></div><script>
window.addEventListener('load', () => { const box = document.getElementById('centre').getBoundingClientRect();
  window.pageMetrics = { clientWidth: document.documentElement.clientWidth, centreX: box.left + box.width / 2 }; });
</script></body></html>`;
/** Subresources of the own page: a stylesheet and a 1x1 PNG. */
const ASSETS = {
  '/styled.css': ['text/css', '#mark { color: rgb(255, 0, 0); }'],
  '/dot.png': ['image/png', Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64')],
};

let server;
let port;
let browser;
let renderer;

before(async () => {
  server = http.createServer((request, response) => {
    const url = new URL(request.url, 'http://local');
    if (url.pathname === '/leave') {
      response.writeHead(302, { Location: `http://fixtures.test:${port}/metrics` });
      return response.end();
    }
    const asset = ASSETS[url.pathname];
    if (asset) {
      response.writeHead(200, { 'Content-Type': asset[0] });
      return response.end(asset[1]);
    }
    const page = PAGES[url.pathname];
    response.writeHead(page ? 200 : 404, { 'Content-Type': 'text/html; charset=utf-8' });
    response.end(page ? page() : 'not found');
  });
  await new Promise(resolve => server.listen(0, '0.0.0.0', resolve));
  port = server.address().port;
  // the own page's origin is treated as secure, as server.mjs launches Chrome (ownPageSecureOriginsOf())
  const args = chromeArguments({ sandbox: true, insecureOriginsTreatedAsSecure: privateAddress ? ownPageSecureOriginsOf({ hosts: new Map([[OWN_PAGE_HOST, new Set([String(port)])]]) }) : [] });
  args.push(`--host-resolver-rules=MAP fixtures.test 127.0.0.1${privateAddress ? `,MAP ${OWN_PAGE_HOST} ${privateAddress}` : ''}`);
  // headless Playwright adds --hide-scrollbars; the image runs Chrome headed in Xvfb, which draws scrollbars: leave it out
  browser = await chromium.launch({ channel: 'chrome', headless: true, chromiumSandbox: true, args, ignoreDefaultArgs: ['--hide-scrollbars'] });
  // the guard's resolver: the own-page host at this machine's private address (as Chrome's rule maps it)
  const lookup = async host => {
    if (host === OWN_PAGE_HOST && privateAddress) return [{ address: privateAddress, family: 4 }];
    throw Object.assign(new Error('not found'), { code: 'ENOTFOUND' });
  };
  renderer = new PageRenderer({ log: () => {}, sandbox: true, camoufoxEnabled: false, lookup,
    ownPage: { hosts: new Map([[OWN_PAGE_HOST, new Set([String(port)])]]), key: KEY } });
  await renderer.start(browser);
});

after(async () => {
  await browser?.close();
  server?.close();
});

const render = async body => renderer.render({ ...validateScreenshotJob(body), callerClass: 'dev' }, AbortSignal.timeout(90_000));
const pngSize = base64 => {
  const bytes = Buffer.from(base64, 'base64');
  return { width: bytes.readUInt32BE(16), height: bytes.readUInt32BE(20) };
};
const baseJob = path => ({ url: `http://fixtures.test:${port}${path}`, fullPage: true, viewportHeight: 900, minWaitSeconds: 0, format: 'png', density: 1 });

for (const width of [1440, 390]) {
  test(`window value and image of one load: innerWidth is exactly ${width}, the page's own measurement says the same`, async () => {
    const outcome = await render({ ...baseJob('/metrics'), viewportWidth: width, readWindowValue: 'pageMetrics' });
    assert.equal(outcome.reason, 'OK', JSON.stringify({ ...outcome, content: undefined }));
    assert.equal(outcome.viewport.innerWidth, width);
    assert.equal(outcome.viewport.devicePixelRatio, 1);
    assert.equal(outcome.windowValue.reason, 'OK');
    const metrics = JSON.parse(outcome.windowValue.json);
    assert.equal(metrics.innerWidth, width, 'the page measured the requested width');
    assert.equal(metrics.label, 'Entwurf €');
    assert.deepEqual(pngSize(outcome.content), { width, height: metrics.scrollHeight }, 'the image is the measured page at 1x');
  });
}

for (const width of [390, 1440]) {
  test(`a page with a classic scrollbar: no scrollbar on the stateless route, the image and the page's measurement are ${width} px wide`, async () => {
    const outcome = await render({ ...baseJob('/scrollbar'), viewportWidth: width, readWindowValue: 'pageMetrics' });
    assert.equal(outcome.reason, 'OK', JSON.stringify({ ...outcome, content: undefined }));
    assert.equal(outcome.viewport.clientWidth, width, 'no scrollbar takes width from the layout');
    const metrics = JSON.parse(outcome.windowValue.json);
    assert.deepEqual(metrics, { clientWidth: width, centreX: width / 2 }, 'the page was laid out at the requested width');
    assert.equal(pngSize(outcome.content).width, width, 'the image is the requested width, nothing cut on the right');
  });
}

test('a 10,000 px page is captured whole at 1x with its value', async () => {
  const outcome = await render({ ...baseJob('/tall'), viewportWidth: 1440, readWindowValue: 'pageMetrics' });
  assert.equal(outcome.reason, 'OK');
  assert.equal(outcome.truncated, false);
  const metrics = JSON.parse(outcome.windowValue.json);
  assert.ok(metrics.scrollHeight >= 10_000);
  assert.deepEqual(pngSize(outcome.content), { width: 1440, height: metrics.scrollHeight });
});

test('a value never set answers WINDOW_VALUE_NOT_SET beside the image; too large and a function have their own reasons', async () => {
  const never = await render({ ...baseJob('/never'), viewportWidth: 1024, readWindowValue: 'pageMetrics', readWindowValueTimeoutMs: 800 });
  assert.equal(never.reason, 'OK', 'the image still comes');
  assert.equal(never.windowValue.reason, 'WINDOW_VALUE_NOT_SET');
  assert.ok(never.windowValue.waitedMs >= 800);
  const big = await render({ ...baseJob('/big'), viewportWidth: 1024, readWindowValue: 'pageMetrics', readWindowValueMaxBytes: 1000 });
  assert.equal(big.windowValue.reason, 'WINDOW_VALUE_TOO_LARGE');
  const fn = await render({ ...baseJob('/function'), viewportWidth: 1024, readWindowValue: 'pageMetrics' });
  assert.equal(fn.windowValue.reason, 'WINDOW_VALUE_NOT_SERIALIZABLE');
});

test('own page: the private host renders with a token of exactly its URL; without one, with another URL or leaving the host it is refused', { skip: privateAddress ? false : 'no private IPv4 address on this machine' }, async () => {
  const url = `http://${OWN_PAGE_HOST}:${port}/metrics`;
  const expiresAt = Math.floor(Date.now() / 1000) + 120;
  const token = signToken({ url, expiresAt, jwtPurpose: OWN_PAGE_TOKEN_PURPOSE });
  const job = { url, fullPage: true, viewportWidth: 1440, viewportHeight: 900, minWaitSeconds: 0, readWindowValue: 'pageMetrics' };
  const own = await render({ ...job, ownPageToken: token });
  assert.equal(own.reason, 'OK', JSON.stringify({ ...own, content: undefined }));
  assert.equal(JSON.parse(own.windowValue.json).innerWidth, 1440);
  assert.equal((await render(job)).reason, 'BLOCKED', 'no token: the private host stays refused');
  const otherUrl = await render({ ...job, url: `http://${OWN_PAGE_HOST}:${port}/never`, ownPageToken: token });
  assert.equal(otherUrl.reason, 'OWN_PAGE_REFUSED');
  const leaveUrl = `http://${OWN_PAGE_HOST}:${port}/leave`;
  const leaving = await render({ ...job, url: leaveUrl, ownPageToken: signToken({ url: leaveUrl, expiresAt, jwtPurpose: OWN_PAGE_TOKEN_PURPOSE }) });
  assert.equal(leaving.reason, 'REDIRECT_BLOCKED', 'the main document never leaves the own host');
});

test('own page over http on a private host: its own stylesheet and picture load (Local Network Access)', { skip: privateAddress ? false : 'no private IPv4 address on this machine' }, async () => {
  const url = `http://${OWN_PAGE_HOST}:${port}/styled`;
  const token = signToken({ url, expiresAt: Math.floor(Date.now() / 1000) + 120, jwtPurpose: OWN_PAGE_TOKEN_PURPOSE });
  const outcome = await render({ url, fullPage: true, viewportWidth: 1024, viewportHeight: 900, minWaitSeconds: 0, readWindowValue: 'pageMetrics', ownPageToken: token });
  assert.equal(outcome.reason, 'OK', JSON.stringify({ ...outcome, content: undefined }));
  assert.equal(outcome.windowValue.reason, 'OK');
  assert.deepEqual(JSON.parse(outcome.windowValue.json), { stylesheetApplied: true, pictureWidth: 1 }, 'the stylesheet and the picture of the own origin loaded');
});

test('own page bypass: Chrome reaches the granted host directly on its port alone; HTTP and WebSockets to another port go to the egress proxy', async () => {
  const seen = [];
  const upgradeServer = port => {
    const target = http.createServer((request, response) => { seen.push(`direct ${port()} http ${request.url}`); response.writeHead(200, { 'Content-Type': 'text/html' }); response.end('<!doctype html><p>own</p>'); });
    target.on('upgrade', (request, socket) => { seen.push(`direct ${port()} ws ${request.url}`); socket.destroy(); });
    return target;
  };
  const granted = upgradeServer(() => 'granted');
  const other = upgradeServer(() => 'other');
  const proxy = http.createServer((request, response) => { seen.push(`proxy http ${request.url}`); response.writeHead(403); response.end(); });
  proxy.on('connect', (request, socket) => { seen.push(`proxy connect ${request.url}`); socket.end('HTTP/1.1 403 Forbidden\r\n\r\n'); });
  for (const server of [granted, other, proxy]) await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  const [grantedPort, otherPort, proxyPort] = [granted, other, proxy].map(server => server.address().port);
  const proxied = await chromium.launch({ channel: 'chrome', headless: true, args: [`--host-resolver-rules=MAP ${OWN_PAGE_HOST} 127.0.0.1`], proxy: { server: `http://127.0.0.1:${proxyPort}` } });
  try {
    const context = await proxied.newContext({ proxy: proxyOptionWithDirectHost({ server: `http://127.0.0.1:${proxyPort}`, bypass: '<-loopback>' }, OWN_PAGE_HOST, [String(grantedPort)]) });
    const page = await context.newPage();
    await page.goto(`http://${OWN_PAGE_HOST}:${grantedPort}/draft`);
    await page.evaluate(async ([host, grantedPort, otherPort]) => {
      const open = url => new Promise(resolve => { const socket = new WebSocket(url); socket.onerror = socket.onclose = socket.onopen = () => resolve(); setTimeout(resolve, 2000); });
      await open(`ws://${host}:${grantedPort}/live`);
      await open(`ws://${host}:${otherPort}/live`);
      await fetch(`http://${host}:${otherPort}/other`).catch(() => {});
    }, [OWN_PAGE_HOST, grantedPort, otherPort]);
  } finally {
    await proxied.close();
    for (const server of [granted, other, proxy]) server.close();
  }
  const ours = seen.filter(line => line.startsWith('direct') || line.includes(OWN_PAGE_HOST));
  assert.ok(ours.includes('direct granted http /draft'), JSON.stringify(ours));
  assert.ok(ours.includes('direct granted ws /live'), 'a WebSocket on the granted port goes direct');
  assert.ok(ours.includes(`proxy connect ${OWN_PAGE_HOST}:${otherPort}`), 'a WebSocket on another port of the host goes to the proxy');
  assert.ok(ours.includes(`proxy http http://${OWN_PAGE_HOST}:${otherPort}/other`), 'HTTP on another port goes to the proxy');
  assert.ok(!ours.some(line => line.startsWith('direct other')), 'nothing reached the other port directly');
});
