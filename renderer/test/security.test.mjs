// Unit tests of the renderer's security fences: the port and loopback rule of the address guard and its check of the
// address an answer came from (DNS rebinding), the Chrome sandbox setting (both values, no fallback), the access to
// /metrics and the /healthz view, the Camoufox default, the stateless intake. `npm test`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { AddressGuard, isPublicAddress } from '../lib/guard.mjs';
import { chromeArguments, chromeSandboxFromEnv } from '../lib/chrome-arguments.mjs';
import { launchChrome } from '../lib/chrome.mjs';
import { createMetricsAccess, healthViewFor, isLoopbackAddress } from '../lib/endpoint-access.mjs';
import { camoufoxEnabledFromEnv, PageRenderer } from '../lib/renderer.mjs';
import { validateScreenshotJob } from '../lib/job.mjs';
import fs from 'node:fs';

const publicLookup = async () => [{ address: '93.184.215.14', family: 4 }];

test('guard: only ports 80 and 443 (what the NetworkPolicy lets out), for every scheme a page uses', async () => {
  const guard = new AddressGuard(publicLookup);
  for (const url of ['https://public.example.org/', 'http://public.example.org/', 'https://public.example.org:443/', 'http://public.example.org:80/', 'http://public.example.org:443/']) {
    assert.equal(await guard.classifyUrl(url), 'PUBLIC', url);
  }
  for (const url of ['http://public.example.org:8080/', 'https://public.example.org:8081/peer/state', 'http://public.example.org:6379/', 'https://public.example.org:8443/', 'http://public.example.org:22/']) {
    assert.equal(await guard.classifyUrl(url), 'BLOCKED', url);
  }
  assert.equal(await guard.classifyWebSocketUrl('wss://public.example.org/socket'), 'PUBLIC');
  assert.equal(await guard.classifyWebSocketUrl('ws://public.example.org/socket'), 'PUBLIC');
  assert.equal(await guard.classifyWebSocketUrl('ws://public.example.org:8081/'), 'BLOCKED');
  assert.equal(await guard.classifyWebSocketUrl('ws://127.0.0.1/'), 'BLOCKED');
  assert.equal(await guard.classifyWebSocketUrl('https://public.example.org/'), 'BLOCKED', 'not a WebSocket address');
});

test('guard: loopback and link-local in every spelling are refused at request time', async () => {
  const guard = new AddressGuard(publicLookup);
  for (const url of [
    'http://127.0.0.1/', 'http://127.1/', 'http://2130706433/', 'http://0x7f000001/', 'http://0177.0.0.1/', 'http://[::1]/',
    'http://[::ffff:127.0.0.1]/', 'http://[::127.0.0.1]/', 'http://[0:0:0:0:0:0:0:1]/', 'http://169.254.169.254/latest/meta-data/',
    'http://[fe80::1]/', 'http://localhost/', 'http://LOCALHOST./', 'http://app.localhost/', 'http://0.0.0.0/',
  ]) {
    assert.equal(await guard.classifyUrl(url), 'BLOCKED', url);
  }
  for (const address of ['::7f00:1', '::a00:1', '::']) assert.equal(isPublicAddress(address), false, address);
  // NAT64 (well-known and local-use, RFC 8215) and 6to4 embed an IPv4 address of any range
  for (const address of ['64:ff9b::7f00:1', '64:ff9b:1::a00:1', '2002:7f00:1::', '2002:a00:1::1']) assert.equal(isPublicAddress(address), false, address);
  assert.equal(isPublicAddress('2606:4700::6810:84e5'), true, 'a public IPv6 address stays public');
  // a name that resolves to loopback or link-local
  const rebound = new AddressGuard(async host => [{ address: host === 'loop.example.org' ? '127.0.0.1' : '169.254.10.1', family: 4 }]);
  assert.equal(await rebound.classifyUrl('https://loop.example.org/'), 'BLOCKED');
  assert.equal(await rebound.classifyUrl('https://link.example.org/'), 'BLOCKED');
});

test('guard: the verdict of a host expires and the host is resolved again', async () => {
  let now = 1_000;
  let answer = '93.184.215.14';
  let lookups = 0;
  const guard = new AddressGuard(async () => { lookups++; return [{ address: answer, family: 4 }]; }, { verdictTtlMs: 30_000, now: () => now });
  assert.equal(await guard.classifyUrl('https://flip.example.org/'), 'PUBLIC');
  answer = '10.0.0.7';
  now += 10_000;
  assert.equal(await guard.classifyUrl('https://flip.example.org/a'), 'PUBLIC', 'within the TTL the verdict holds');
  now += 25_000;
  assert.equal(await guard.classifyUrl('https://flip.example.org/b'), 'BLOCKED', 'after it the name is resolved again');
  assert.equal(lookups, 2);
});

test('guard: the address an answer came from is checked again; a rebound host stays blocked', async () => {
  const guard = new AddressGuard(publicLookup);
  assert.equal(await guard.classifyUrl('https://rebind.example.org/'), 'PUBLIC');
  assert.equal(guard.checkConnectedEndpoint({ url: 'https://rebind.example.org/', address: '93.184.215.14', port: 443 }), 'PUBLIC');
  assert.equal(guard.checkConnectedEndpoint({ url: 'https://rebind.example.org/x', address: '', port: 443 }), 'UNKNOWN', 'from the cache: no address');
  assert.equal(guard.checkConnectedEndpoint({ url: 'data:text/plain,x', address: '127.0.0.1', port: 0 }), 'UNKNOWN');
  // Chrome resolved the name once more and connected to loopback (DNS rebinding)
  assert.equal(guard.checkConnectedEndpoint({ url: 'https://rebind.example.org/admin', address: '127.0.0.1', port: 443 }), 'BLOCKED');
  assert.equal(await guard.classifyUrl('https://rebind.example.org/next'), 'BLOCKED', 'the host is blocked for the rest of the session');
  assert.equal(guard.checkConnectedEndpoint({ url: 'https://other.example.org/', address: '[::1]', port: 443 }), 'BLOCKED');
  assert.equal(guard.checkConnectedEndpoint({ url: 'https://third.example.org/', address: '93.184.215.14', port: 8081 }), 'BLOCKED', 'a port the policy does not let out');
  assert.equal(guard.checkConnectedEndpoint({ url: 'https://fourth.example.org/', address: '10.42.0.12', port: 443 }), 'BLOCKED', 'a peer pod');
});

test('chrome sandbox: off by default (--no-sandbox), on drops it; site isolation stays off either way; a bad value stops the start', () => {
  assert.equal(chromeSandboxFromEnv({}), false);
  assert.equal(chromeSandboxFromEnv({ RENDER_CHROME_SANDBOX: '0' }), false);
  assert.equal(chromeSandboxFromEnv({ RENDER_CHROME_SANDBOX: '1' }), true);
  assert.equal(chromeSandboxFromEnv({ RENDER_CHROME_NO_SANDBOX: '0' }), true, 'the older switch still keeps the sandbox');
  assert.equal(chromeSandboxFromEnv({ RENDER_CHROME_SANDBOX: '0', RENDER_CHROME_NO_SANDBOX: '0' }), false, 'the new setting wins');
  assert.throws(() => chromeSandboxFromEnv({ RENDER_CHROME_SANDBOX: 'yes' }), /RENDER_CHROME_SANDBOX must be 1 or 0/);

  const off = chromeArguments({ sandbox: false });
  const on = chromeArguments({ sandbox: true });
  assert.ok(off.includes('--no-sandbox'));
  assert.ok(!on.includes('--no-sandbox'));
  // the guard's CDP layer sees every frame only in one process per page (see chrome-arguments.mjs)
  for (const args of [off, on]) {
    assert.ok(args.includes('--disable-site-isolation-trials'));
    // a shared worker's requests pass neither the tab's CDP layer nor the context route
    assert.ok(args.includes('--disable-shared-workers'));
    assert.deepEqual(args.filter(arg => arg.startsWith('--disable-features=')), ['--disable-features=IsolateOrigins,site-per-process,BackForwardCache']);
  }
  assert.deepEqual(on, off.filter(arg => arg !== '--no-sandbox'), 'the sandbox is the only difference');
});

test('chrome sandbox on: a Chrome that cannot start sandboxed fails the launch once, never again with --no-sandbox', async () => {
  const launches = [];
  const refusing = async options => {
    launches.push(options.args);
    throw new Error('Failed to launch: No usable sandbox! Update your kernel or see https://chromium.googlesource.com/…');
  };
  const inspectSandbox = async () => ({ state: 'on', reasons: [] });
  await assert.rejects(launchChrome({ sandbox: true, headless: true, launch: refusing, inspectSandbox }), /did not start with its sandbox \(RENDER_CHROME_SANDBOX=1\).*never falls back to --no-sandbox.*No usable sandbox/);
  assert.equal(launches.length, 1, 'no second launch');
  assert.ok(!launches[0].includes('--no-sandbox'));
  // with the sandbox off a launch error is passed on as it is
  await assert.rejects(launchChrome({ sandbox: false, headless: true, launch: async () => { throw new Error('no display'); }, inspectSandbox }), /^Error: no display$/);
  const started = await launchChrome({ sandbox: true, headless: true, launch: async options => ({ args: options.args }), inspectSandbox });
  assert.ok(!started.args.includes('--no-sandbox'));
});

const requestFrom = (remoteAddress, headers = {}) => ({ socket: { remoteAddress }, headers });

test('/metrics: with a token only its Bearer; without one only from inside the pod', () => {
  const open = createMetricsAccess({ token: '' });
  assert.equal(open(requestFrom('127.0.0.1')), true);
  assert.equal(open(requestFrom('::1')), true);
  assert.equal(open(requestFrom('::ffff:127.0.0.1')), true);
  assert.equal(open(requestFrom('10.42.0.7')), false, 'a peer pod or the scraper needs the token');
  assert.equal(open(requestFrom('::ffff:10.42.0.7')), false);
  const tokened = createMetricsAccess({ token: 'scrape-secret' });
  assert.equal(tokened(requestFrom('10.42.0.7', { authorization: 'Bearer scrape-secret' })), true);
  assert.equal(tokened(requestFrom('10.42.0.7', { authorization: 'Bearer wrong' })), false);
  assert.equal(tokened(requestFrom('10.42.0.7', { authorization: 'scrape-secret' })), false);
  assert.equal(tokened(requestFrom('127.0.0.1')), false, 'with a token set, loopback needs it too (Chrome runs in the pod)');
  assert.equal(isLoopbackAddress('127.8.9.10'), true);
  assert.equal(isLoopbackAddress(undefined), false);
});

test('/healthz: the class names and the sandbox state only for an authenticated caller', () => {
  const health = { status: 'ok', contractVersion: '1.0.2', role: 'session', features: ['fileFetch'], limits: {}, sessions: { 'acme-prod': 2 }, caps: { 'acme-prod': 4 }, chromeSandbox: false, pod: { incarnation: 'a'.repeat(16) }, draining: false };
  const publicView = healthViewFor(health, false);
  assert.ok(!JSON.stringify(publicView).includes('acme-prod'));
  assert.equal('chromeSandbox' in publicView, false);
  assert.deepEqual(Object.keys(publicView).sort(), ['contractVersion', 'draining', 'features', 'limits', 'pod', 'role', 'status']);
  assert.deepEqual(healthViewFor(health, true), health);
});

test('camoufox: off unless RENDER_CAMOUFOX=1; off means no fallback after a bot challenge', async () => {
  assert.equal(camoufoxEnabledFromEnv({}), false);
  assert.equal(camoufoxEnabledFromEnv({ RENDER_CAMOUFOX: '0' }), false);
  assert.equal(camoufoxEnabledFromEnv({ RENDER_CAMOUFOX: '1' }), true);
  assert.throws(() => camoufoxEnabledFromEnv({ RENDER_CAMOUFOX: 'on' }), /RENDER_CAMOUFOX must be 1 or 0/);

  const renderer = new PageRenderer({ log: () => {}, sandbox: false, camoufoxEnabled: false });
  const engines = [];
  renderer.renderWithEngine = async engine => {
    engines.push(engine);
    return { reason: 'BOT_CHALLENGE', engine };
  };
  const job = validateScreenshotJob({ url: 'https://challenged.example.org/' });
  const outcome = await renderer.render(job, new AbortController().signal);
  assert.equal(outcome.reason, 'BOT_CHALLENGE');
  assert.deepEqual(engines, ['chrome'], 'Camoufox never runs');
  assert.equal(await renderer.getCamoufox(), null);
  await assert.rejects(renderer.render({ ...job, engine: 'camoufox' }, new AbortController().signal), /camoufox is disabled/);
});

test('stateless intake: only http(s) addresses', () => {
  for (const url of ['file:///etc/passwd', 'javascript:alert(1)', 'data:text/html,<h1>x</h1>', 'ws://example.org/', 'chrome://settings', 'view-source:https://example.org/', 'about:blank', 'not a url', 'ftp://example.org/']) {
    assert.throws(() => validateScreenshotJob({ url }), error => error.statusCode === 400, url);
  }
  assert.equal(validateScreenshotJob({ url: 'https://example.org' }).url, 'https://example.org/');
  assert.equal(validateScreenshotJob({ url: 'HTTP://Example.org/a' }).url, 'http://example.org/a');
});

test('chrome policy: preloading off (speculation-rules prefetch and prerender pass no guard layer); the image installs it as a managed policy', () => {
  const policy = JSON.parse(fs.readFileSync(new URL('../lib/chrome-policy.json', import.meta.url), 'utf8'));
  assert.equal(policy.NetworkPredictionOptions, 2);
  // the Dockerfile is not part of the image (the image build runs these tests in /app): checked in the source tree only
  const dockerfileUrl = new URL('../Dockerfile', import.meta.url);
  if (fs.existsSync(dockerfileUrl)) {
    assert.match(fs.readFileSync(dockerfileUrl, 'utf8'), /^COPY lib\/chrome-policy\.json \/etc\/opt\/chrome\/policies\/managed\/[\w.-]+\.json$/m);
  }
});
