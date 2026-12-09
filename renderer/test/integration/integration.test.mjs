// Integration tests against the real image: a container with role `all` (screenshots and sessions in one process),
// two caller classes, and the fixture pages of fixtures.mjs served from this process. The fixture host names reach the
// host through Docker's host-gateway; only those `.test` names pass the guard (RENDER_TEST_FIXTURE_HOSTS). The
// gateway's own IP is a private address the guard must refuse, and it reaches the fixture server: a request that gets
// through the guard is recorded as a hit, so "no hit" proves the guard held.
//
//   docker build -t ddd-browser-renderer:test .
//   npm run test:integration                         (RENDER_IMAGE=… to test another image)
import { test, before, after, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import fs from 'node:fs';
import zlib from 'node:zlib';
import os from 'node:os';
import path from 'node:path';
import crypto from 'node:crypto';
import { CROSS_HOST_LARGE_FILE_BYTES, DOWNLOAD_SITE_FOLDERS, THROTTLED_FILE_BYTES_PER_SECOND, startFixtureServer } from './fixtures.mjs';
import { NAV_LOGO_SVG } from '../fixtures/logo-pictures.mjs';
import { PHOTO_LARGE, PRICE_LIST_PDF } from '../fixtures/tooling-pages.mjs';

const IMAGE = process.env.RENDER_IMAGE ?? 'ddd-browser-renderer:test';
const TOKENS = { prod: 'integration-prod-token', dev: 'integration-dev-token' };
const VERSION = JSON.parse(fs.readFileSync(new URL('../../package.json', import.meta.url), 'utf8')).version;
const PNG_SIGNATURE = '89504e470d0a1a0a';
/** The cap of one upload in the test container: a three-part file fits, a fourth part does not. */
const UPLOAD_MAX_BYTES = 120_000;
/** How long a click with expectDownload waits in the test container: longer than the waiting page's 3 s */
const CLICK_DOWNLOAD_WAIT_MS = 7000;
/** The downloads directory of the test container (RENDER_DOWNLOADS_DIR): the on-disk peak of a click download is read there */
const CONTAINER_DOWNLOADS_DIR = '/tmp/renderer-downloads';
/**
 * Runs inside the container: sums the sizes of the files in the downloads directory every 2 ms and writes the largest
 * sum to its output file, until a `.stop` file appears (or 60 s pass). argv: directory, output file.
 */
const DOWNLOADS_PEAK_WATCHER = `
const fs = require('node:fs'); const path = require('node:path');
const [directory, output] = process.argv.slice(1);
let peak = 0; const startedAt = Date.now();
const total = () => { let sum = 0; try { for (const name of fs.readdirSync(directory)) { try { sum += fs.statSync(path.join(directory, name)).size; } catch {} } } catch {} return sum; };
fs.writeFileSync(output, '0');
const timer = setInterval(() => {
  peak = Math.max(peak, total());
  if (fs.existsSync(output + '.stop') || Date.now() - startedAt > 60000) { clearInterval(timer); fs.writeFileSync(output, String(peak)); fs.writeFileSync(output + '.done', ''); }
}, 2);`;

let fixtures;
let containerId;
let endpoint;
let site;
/** The download sites (test/fixtures/build-download-sites.py), built into a temp folder before the container starts. */
const SITES_FOLDER = fs.mkdtempSync(path.join(os.tmpdir(), 'download-sites-'));
const DOWNLOAD_HOSTS = Object.keys(DOWNLOAD_SITE_FOLDERS);
let shop;

const docker = (...args) => execFileSync('docker', args, { encoding: 'utf8' }).trim();
const sleep = milliseconds => new Promise(resolve => setTimeout(resolve, milliseconds));

const call = async (path, body, token = TOKENS.prod) => {
  const response = await fetch(endpoint + path, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', ...(token ? { 'X-Render-Token': token } : {}) },
    body: JSON.stringify(body),
    signal: AbortSignal.timeout(120_000),
  });
  return { status: response.status, json: await response.json() };
};
const session = async (action, body, token = TOKENS.prod) => {
  const { status, json } = await call(`/browser/session/${action}`, body, token);
  assert.equal(status, 200, `${action}: HTTP ${status} ${JSON.stringify(json)}`);
  if (json.data?.sessionKey) openSessions.set(json.data.sessionKey, token);
  return json.data;
};
const openSessions = new Map();
/** A minimal PNG reader (8-bit RGB/RGBA, no interlace): colour type and an RGBA pixel getter. */
const readPng = buffer => {
  const width = buffer.readUInt32BE(16);
  const height = buffer.readUInt32BE(20);
  const colourType = buffer[25];
  const channels = colourType === 6 ? 4 : 3;
  const chunks = [];
  for (let offset = 8; offset < buffer.length;) {
    const length = buffer.readUInt32BE(offset);
    if (buffer.toString('ascii', offset + 4, offset + 8) === 'IDAT') chunks.push(buffer.subarray(offset + 8, offset + 8 + length));
    offset += length + 12;
  }
  const data = zlib.inflateSync(Buffer.concat(chunks));
  const stride = width * channels;
  const pixels = Buffer.alloc(height * stride);
  for (let row = 0; row < height; row++) {
    const filter = data[row * (stride + 1)];
    for (let index = 0; index < stride; index++) {
      const raw = data[row * (stride + 1) + 1 + index];
      const left = index >= channels ? pixels[row * stride + index - channels] : 0;
      const up = row > 0 ? pixels[(row - 1) * stride + index] : 0;
      const upLeft = row > 0 && index >= channels ? pixels[(row - 1) * stride + index - channels] : 0;
      const paeth = () => {
        const estimate = left + up - upLeft;
        const [a, b, c] = [Math.abs(estimate - left), Math.abs(estimate - up), Math.abs(estimate - upLeft)];
        return a <= b && a <= c ? left : b <= c ? up : upLeft;
      };
      const predictor = [0, left, up, Math.floor((left + up) / 2), paeth()][filter];
      pixels[row * stride + index] = (raw + predictor) & 0xff;
    }
  }
  const pixel = (x, y) => {
    const start = y * stride + x * channels;
    return [pixels[start], pixels[start + 1], pixels[start + 2], channels === 4 ? pixels[start + 3] : 255];
  };
  return { width, height, colourType, pixel };
};

/**
 * Watches the bytes in the container's downloads directory while `work` runs; answers the largest sum seen.
 *
 * @param {string} name
 * @param {() => Promise<object>} work
 * @returns {Promise<{result: object, peakBytes: number}>}
 */
const measureDownloadsPeak = async (name, work) => {
  const output = `/tmp/downloads-peak-${name}`;
  docker('exec', '-d', containerId, 'node', '-e', DOWNLOADS_PEAK_WATCHER, CONTAINER_DOWNLOADS_DIR, output);
  for (let attempt = 0; attempt < 100; attempt++) {
    try { docker('exec', containerId, 'test', '-f', output); break; } catch { await sleep(50); }
  }
  const result = await work();
  // the cancelled file may still grow for a moment after the answer: keep watching
  await sleep(1000);
  docker('exec', containerId, 'touch', `${output}.stop`);
  for (let attempt = 0; attempt < 100; attempt++) {
    try { docker('exec', containerId, 'test', '-f', `${output}.done`); break; } catch { await sleep(50); }
  }
  return { result, peakBytes: Number(docker('exec', containerId, 'cat', output)) };
};
/** The `click download` lines of the renderer log so far */
const clickDownloadLogLines = () => execFileSync('docker', ['logs', containerId], { encoding: 'utf8', maxBuffer: 256 * 1024 * 1024 }).split('\n')
  .filter(line => line.includes('"click download"')).map(line => JSON.parse(line));

const hitsFor = prefix => fixtures.hits.filter(hit => hit.path.startsWith(prefix));
const refOf = (text, pattern) => {
  const match = text.match(new RegExp(`${pattern}[^\\n]*\\[ref=((?:f\\d+)?e\\d+)\\]`));
  assert.ok(match, `no ref for ${pattern} in:\n${text}`);
  return match[1];
};

before(async () => {
  fixtures = await startFixtureServer({ sitesFolder: SITES_FOLDER });
  execFileSync('python3', [fileURLToPath(new URL('../fixtures/build-download-sites.py', import.meta.url)), SITES_FOLDER,
    '--large-media-megabytes', '24', '--sponsor-a-url', `http://kettenwerk.test:${fixtures.port}/`], { stdio: 'ignore' });
  containerId = docker('run', '-d', '--rm', '-p', '127.0.0.1::8080', '--shm-size=1g',
    '--add-host', 'fixtures.test:host-gateway', '--add-host', 'other.test:host-gateway',
    ...DOWNLOAD_HOSTS.flatMap(host => ['--add-host', `${host}:host-gateway`]),
    '-e', 'RENDER_ROLE=all', '-e', `RENDER_TOKENS_PROD=${TOKENS.prod}`, '-e', `RENDER_TOKENS_DEV=${TOKENS.dev}`,
    '-e', `RENDER_DOWNLOADS_DIR=${CONTAINER_DOWNLOADS_DIR}`, '-e', 'RENDER_MAX_SESSIONS_PROD=2', '-e', 'RENDER_MAX_SESSIONS_DEV=1', '-e', `RENDER_UPLOAD_MAX_BYTES=${UPLOAD_MAX_BYTES}`, '-e', `RENDER_CLICK_DOWNLOAD_WAIT_MS=${CLICK_DOWNLOAD_WAIT_MS}`,
    '-e', `RENDER_TEST_FIXTURE_HOSTS=${['fixtures.test', 'other.test', ...DOWNLOAD_HOSTS].join(',')}`, '-e', 'RENDER_HOST_GAP_MS=0', '-e', 'RENDER_CAMOUFOX=0', IMAGE);
  endpoint = `http://${docker('port', containerId, '8080/tcp').split('\n')[0]}`;
  // the IPv4 address (`hosts` may answer the IPv6 one first)
  const gateway = docker('exec', containerId, 'getent', 'ahostsv4', 'fixtures.test').split(/\s+/)[0];
  fixtures.setPrivateHost(gateway);
  site = `http://fixtures.test:${fixtures.port}`;
  shop = `http://shop.test:${fixtures.port}`;
  for (let attempt = 0; attempt < 120; attempt++) {
    const health = await fetch(`${endpoint}/healthz`).then(response => (response.ok ? response.json() : null)).catch(() => null);
    if (health?.status === 'ok') return;
    await sleep(500);
  }
  throw new Error(`the renderer did not get ready:\n${docker('logs', containerId)}`);
});

// a failed test must not leave its session open (the next test would meet the class limit)
afterEach(async () => {
  for (const [sessionKey, token] of openSessions) await call('/browser/session/close', { sessionKey }, token).catch(() => {});
  openSessions.clear();
});

after(async () => {
  if (containerId) {
    if (process.env.RENDER_KEEP_LOGS) fs.writeFileSync(process.env.RENDER_KEEP_LOGS, execFileSync('docker', ['logs', containerId], { encoding: 'utf8' }));
    try { docker('rm', '-f', containerId); } catch { /* already gone */ }
  }
  fixtures?.server.close();
  fs.rmSync(SITES_FOLDER, { recursive: true, force: true });
});

test('healthz reports the contract version from package.json, Chrome and the role', async () => {
  const health = await (await fetch(`${endpoint}/healthz`)).json();
  assert.equal(health.contractVersion, VERSION);
  assert.equal(health.role, 'all');
  assert.match(health.chromeVersion, /^\d+\.\d+\.\d+\.\d+$/);
});

test('drop-in: the screenshot route renders as before and refuses unknown callers and private redirects', async () => {
  const { status, json } = await call('/webPageRenderer/screenshot', { url: `${site}/design`, fullPage: true, viewportWidth: 1024, viewportHeight: 768 });
  assert.equal(status, 200);
  assert.equal(json.data.reason, 'OK');
  assert.equal(Buffer.from(json.data.content, 'base64').subarray(0, 8).toString('hex'), PNG_SIGNATURE);
  assert.equal(json.data.title, 'Fixture Design');
  assert.equal((await call('/webPageRenderer/screenshot', { url: `${site}/` }, null)).status, 401);
  const redirect = await call('/webPageRenderer/screenshot', { url: `${site}/redirect-private` });
  assert.equal(redirect.json.data.reason, 'BLOCKED');
  assert.equal(hitsFor('/private-hit').length, 0);
});

test('sessions are filed under their caller class: dev never reaches prod and the other way round; limits per class', async () => {
  const devSession = await session('navigate', { url: `${site}/` }, TOKENS.dev);
  assert.equal(devSession.reason, 'OK');
  assert.match(devSession.sessionKey, /^[0-9a-f]{16}\.[0-9a-f]{32}$/);
  assert.equal(devSession.sessionKey.slice(0, 16), (await (await fetch(`${endpoint}/healthz`)).json()).pod.incarnation);
  assert.match(devSession.snapshot.text, /heading 1 "Willkommen"/);
  const fromProd = await session('snapshot', { sessionKey: devSession.sessionKey }, TOKENS.prod);
  assert.equal(fromProd.reason, 'SESSION_GONE');
  assert.equal((await session('snapshot', { sessionKey: devSession.sessionKey }, TOKENS.dev)).reason, 'OK');
  const secondDev = await call('/browser/session/open', {}, TOKENS.dev);
  assert.equal(secondDev.status, 429);
  const prodSession = await session('open', {}, TOKENS.prod);
  assert.equal((await session('log', { sessionKey: prodSession.sessionKey }, TOKENS.dev)).reason, 'SESSION_GONE');
  assert.equal((await session('close', { sessionKey: devSession.sessionKey }, TOKENS.dev)).reason, 'CLOSED');
  const afterClose = await session('snapshot', { sessionKey: devSession.sessionKey }, TOKENS.dev);
  assert.equal(afterClose.reason, 'SESSION_GONE');
  assert.equal(afterClose.cause, 'closed');
  await session('close', { sessionKey: prodSession.sessionKey });
  assert.equal((await call('/browser/session/snapshot', { sessionKey: 'a'.repeat(32) }, 'wrong-token')).status, 401);
});

test('guard: private targets, a redirect into a private address, and redirect hops inside a cross-site iframe are refused', async () => {
  const opened = await session('navigate', { url: 'http://10.0.0.5/' });
  assert.equal(opened.reason, 'BLOCKED');
  const key = opened.sessionKey;
  assert.equal((await session('navigate', { sessionKey: key, url: `${site}/redirect-private` })).reason, 'BLOCKED');
  assert.equal((await session('navigate', { sessionKey: key, url: `${site}/redirect-loop` })).reason, 'TOO_MANY_REDIRECTS');
  const framed = await session('navigate', { sessionKey: key, url: `${site}/subframe` });
  assert.equal(framed.reason, 'OK');
  await sleep(1500);
  assert.ok(hitsFor('/frame').some(hit => hit.host === 'other.test'), 'the cross-site frame loaded');
  assert.ok(hitsFor('/hop').length >= 2, 'the frame asked for both redirecting resources');
  assert.deepEqual(hitsFor('/private-hit').map(hit => hit.path), []);
  const { events } = await session('log', { sessionKey: key });
  const blocked = events.filter(entry => entry.type === 'blocked').map(entry => new URL(entry.url).pathname);
  for (const path of ['/private-hit', '/private-hit-iframe', '/private-hit-frame-image', '/private-hit-frame-fetch']) assert.ok(blocked.includes(path), `${path} blocked: ${blocked}`);
  await session('close', { sessionKey: key });
});

test('submissions: a fetch POST with typed text is aborted, released once with its token, never twice; form posts and cross-site leaks stop; password and card fields are refused', async () => {
  const opened = await session('navigate', { url: `${site}/form` });
  const key = opened.sessionKey;
  const view = await session('snapshot', { sessionKey: key, mode: 'interactive' });
  const message = refOf(view.text, 'textbox "Nachricht"');
  const send = refOf(view.text, 'button "Senden"');
  assert.equal((await session('act', { sessionKey: key, action: 'type', ref: refOf(view.text, 'textbox "Passwort"'), text: 'geheim123' })).reason, 'FIELD_REFUSED');
  assert.equal((await session('act', { sessionKey: key, action: 'type', ref: refOf(view.text, 'textbox "Kartennummer"'), text: '4111111111111111' })).reason, 'FIELD_REFUSED');
  const typed = await session('act', { sessionKey: key, action: 'type', ref: message, text: 'Hallo Welt 123' });
  assert.equal(typed.reason, 'OK');
  assert.match(typed.changed, /value="Hallo Welt 123"/);

  const aborted = await session('act', { sessionKey: key, action: 'click', ref: send });
  assert.equal(aborted.reason, 'CONSENT_REQUIRED');
  const [submission] = aborted.submissions;
  assert.equal(submission.method, 'POST');
  assert.equal(submission.target, `${site}/api/send`);
  assert.deepEqual(submission.fields.find(field => field.name === 'message'), { name: 'message', value: 'Hallo Welt 123', typed: true });
  assert.match(submission.releaseToken, /^[0-9a-f]{32}$/);
  await sleep(500);
  assert.equal(hitsFor('/api/send').length, 0);

  const released = await session('act', { sessionKey: key, action: 'click', ref: send, releaseToken: submission.releaseToken });
  assert.equal(released.reason, 'OK');
  assert.equal(released.releaseUsed, true);
  await sleep(500);
  assert.equal(hitsFor('/api/send').length, 1);
  assert.equal(JSON.parse(hitsFor('/api/send')[0].body).message, 'Hallo Welt 123');

  assert.equal((await session('act', { sessionKey: key, action: 'click', ref: send, releaseToken: submission.releaseToken })).reason, 'RELEASE_INVALID');
  const again = await session('act', { sessionKey: key, action: 'click', ref: send });
  assert.equal(again.reason, 'CONSENT_REQUIRED');
  await sleep(500);
  assert.equal(hitsFor('/api/send').length, 1);

  const leak = await session('act', { sessionKey: key, action: 'click', ref: refOf(view.text, 'button "Teilen"') });
  assert.equal(leak.reason, 'CONSENT_REQUIRED');
  assert.equal(leak.submissions[0].kind, 'dropped');
  assert.equal(leak.submissions[0].releaseToken, null);
  const formPost = await session('act', { sessionKey: key, action: 'click', ref: refOf(view.text, 'button "Formular abschicken"') });
  assert.equal(formPost.reason, 'CONSENT_REQUIRED');
  assert.equal(formPost.submissions[0].target, `${site}/api/form`);
  assert.ok(formPost.submissions[0].fields.some(field => field.name === 'csrf'));
  await sleep(500);
  assert.equal(hitsFor('/collect').length, 0);
  assert.equal(hitsFor('/api/form').length, 0);
  assert.match(formPost.url, /\/form$/, 'the aborted post leaves the form page as it was');
  const formReleased = await session('act', { sessionKey: key, action: 'click', ref: refOf(view.text, 'button "Formular abschicken"'), releaseToken: formPost.submissions[0].releaseToken });
  assert.equal(formReleased.reason, 'OK');
  assert.equal(formReleased.navigated, true);
  assert.equal(hitsFor('/api/form').length, 1);
  await session('navigate', { sessionKey: key, url: `${site}/form` });
  const freshView = await session('snapshot', { sessionKey: key, mode: 'interactive' });
  const selected = await session('act', { sessionKey: key, action: 'select', ref: refOf(freshView.text, 'combobox "Thema"'), values: ['Beitrag'] });
  assert.equal(selected.reason, 'OK');
  assert.equal((await session('act', { sessionKey: key, action: 'select', ref: refOf(freshView.text, 'combobox "Thema"'), values: ['Kündigung'] })).reason, 'INVALID_OPTION');
  await session('close', { sessionKey: key });
});

test('snapshots stay within their size, page with a cursor, and refs of an older page are stale', async () => {
  const opened = await session('navigate', { url: `${site}/big` });
  const key = opened.sessionKey;
  assert.ok(opened.snapshot.text.length <= 4000);
  const first = await session('snapshot', { sessionKey: key, mode: 'interactive' });
  assert.ok(first.text.length <= 6000, `${first.text.length}`);
  assert.ok(first.nextCursor > 0);
  const second = await session('snapshot', { sessionKey: key, mode: 'interactive', cursor: first.nextCursor, maxChars: 1000 });
  assert.ok(second.text.length <= 1000);
  assert.ok(!first.text.includes(second.text.split('\n')[0]));
  const text = await session('snapshot', { sessionKey: key, mode: 'text', maxChars: 2000 });
  assert.ok(text.text.length <= 2000);
  assert.match(text.text, /^# Große Seite/);
  const found = await session('snapshot', { sessionKey: key, mode: 'interactive', find: 'Nummer 1499' });
  const ref = refOf(found.text, 'link "Eintrag Nummer 1499');
  await session('navigate', { sessionKey: key, url: `${site}/` });
  assert.equal((await session('act', { sessionKey: key, action: 'click', ref })).reason, 'STALE_REF');
  await session('close', { sessionKey: key });
});

test('design: extractDesign finds the fixture tokens, inspect names the rule and variable, assets come back sanitized', async () => {
  const opened = await session('navigate', { url: `${site}/design` });
  const key = opened.sessionKey;
  const design = await session('analyse', { sessionKey: key, name: 'design' });
  assert.equal(design.reason, 'OK');
  const { tokens } = design;
  assert.equal(tokens.palette.primary, '#0a7d5c');
  assert.equal(tokens.palette.background, '#ffffff');
  assert.equal(tokens.palette.text, '#1a1a2e');
  assert.equal(tokens.palette.surface, '#f2f4f3');
  assert.equal(tokens.typography.h1.family, 'Fixture Sans');
  assert.equal(tokens.typography.h1.size, '48px');
  assert.equal(tokens.typography.h1.category, 'sans-serif');
  assert.equal(tokens.typography.h1.fallback, 'Inter');
  assert.match(tokens.typography.h1.fontFiles[0].url, /\/fonts\/fixture-sans\.woff2$/);
  assert.deepEqual(tokens.scales.radius.map(entry => entry.value).sort(), ['16px', '8px', '999px']);
  assert.equal(tokens.components.primaryButton.radius, '8px');
  assert.equal(tokens.components.primaryButton.hover['background-color'], '#075e45');
  assert.equal(tokens.components.secondaryButton.border, '2px solid #0a7d5c');
  assert.equal(tokens.components.card.radius, '16px');
  assert.equal(tokens.logo.type, 'svg');
  assert.equal(tokens.logo.svgFile, 'logo.svg');
  assert.equal(tokens.logo.linksToStartPage, true);
  assert.equal(tokens.logo.logoBackground, '#1fa35a');
  assert.equal(tokens.logo.lightDrawing, true);
  assert.equal(tokens.logo.onDarkFile, 'logo-on-dark.svg');
  assert.ok(tokens.customProperties.top.find(entry => entry.name === '--brand-primary').uses >= 3);
  assert.equal(tokens.jsonLdLogo, 'https://fixtures.test/logo.png');
  assert.ok(design.summary.length <= 5000);

  const button = await session('snapshot', { sessionKey: key, mode: 'interactive', find: 'Jetzt starten' });
  const inspected = await session('analyse', { sessionKey: key, name: 'inspect', ref: refOf(button.text, 'link "Jetzt starten"') });
  assert.equal(inspected.reason, 'OK');
  const background = inspected.rules.find(rule => rule.property === 'background-color');
  assert.equal(background.selector, '.btn-primary');
  assert.equal(background.variable, '--brand-primary');
  assert.match(background.stylesheet, /\/design\.css$/);
  assert.ok(inspected.summary.length <= 5000);

  const assets = await session('analyse', { sessionKey: key, name: 'assets', kinds: ['stylesheets', 'logo', 'screenshots', 'fonts'] });
  const byName = Object.fromEntries(assets.files.map(file => [file.name, file]));
  assert.match(Buffer.from(byName['stylesheet-01-design.css'].content, 'base64').toString(), /--brand-primary: #0a7d5c/);
  const svg = Buffer.from(byName['logo.svg'].content, 'base64').toString();
  assert.doesNotMatch(svg, /<script|onclick|currentColor|class=|ff0000/);
  assert.match(svg, /^<svg xmlns="http:\/\/www\.w3\.org\/2000\/svg" width="172" height="48" viewBox="0 0 172 48"><rect width="172" height="48" rx="24" fill="#1fa35a"\/>/);
  assert.equal((svg.match(/fill="#ffffff"/g) ?? []).length, 2, 'both shapes carry the resolved currentColor');
  const onDark = Buffer.from(byName['logo-on-dark.svg'].content, 'base64').toString();
  assert.doesNotMatch(onDark, /<rect|1fa35a/);
  assert.match(onDark, /fill="#ffffff"/);
  const png = readPng(Buffer.from(byName['logo.png'].content, 'base64'));
  assert.equal(png.colourType, 6, 'RGBA');
  assert.deepEqual([png.width, png.height], [344, 96]);
  assert.equal(png.pixel(0, 0)[3], 0, 'the rounded corner is transparent');
  assert.equal(png.pixel(png.width - 1, png.height - 1)[3], 0);
  assert.deepEqual(png.pixel(172, 4), [0x1f, 0xa3, 0x5a, 255], 'the pill');
  assert.deepEqual(png.pixel(64, 48), [255, 255, 255, 255], 'the drawing');
  for (let y = 0; y < png.height; y += 2) {
    for (let x = 0; x < png.width; x += 2) {
      const [red, green, blue, alpha] = png.pixel(x, y);
      assert.ok(!(alpha > 0 && Math.abs(red - 0x4a) < 12 && Math.abs(green - 0x4a) < 12 && Math.abs(blue - 0x20) < 12), `page pixel at ${x},${y}`);
    }
  }
  assert.ok(byName['screenshot-viewport.png']);
  assert.equal(byName['font-fixture-sans.woff2'].family, 'Fixture Sans');
  assert.ok(!assets.files.some(file => /inline/.test(file.name) && Buffer.from(file.content, 'base64').toString().includes('consent fallback')));
  const shot = await session('screenshot', { sessionKey: key, target: 'fullPage' });
  assert.equal(Buffer.from(shot.content, 'base64').subarray(0, 8).toString('hex'), PNG_SIGNATURE);
  await session('close', { sessionKey: key });
});

test('tabs: a page that opens a window gets a guarded tab, listed and closable', async () => {
  const opened = await session('navigate', { url: `${site}/` });
  const key = opened.sessionKey;
  const view = await session('snapshot', { sessionKey: key, mode: 'interactive' });
  const clicked = await session('act', { sessionKey: key, action: 'click', ref: refOf(view.text, 'link "Neues Fenster"') });
  assert.equal(clicked.newTabs.length, 1);
  const tabs = await session('tabs', { sessionKey: key, action: 'list' });
  assert.equal(tabs.tabs.length, 2);
  assert.match(tabs.tabs[1].url, /\/popup-target$/);
  const closed = await session('tabs', { sessionKey: key, action: 'close', tab: tabs.tabs[1].tab });
  assert.equal(closed.tabs.length, 1);
  await session('close', { sessionKey: key });
});

// ---- page downloads: capture, files, fetch

const expected = () => JSON.parse(fs.readFileSync(path.join(SITES_FOLDER, 'EXPECTED.json'), 'utf8'));
const takeAllFiles = async (sessionKey, captureId, fileIds) => {
  const taken = new Map();
  let open = fileIds;
  for (let round = 0; open.length > 0 && round < 50; round++) {
    const packet = await session('files', { sessionKey, captureId, fileIds: open });
    assert.equal(packet.reason, 'OK');
    assert.ok(packet.files.length > 0);
    for (const file of packet.files) taken.set(file.fileId, Buffer.from(file.content, 'base64'));
    assert.ok(packet.files.reduce((sum, file) => sum + file.size, 0) <= 8_000_000 || packet.files.length === 1, 'a packet holds at most 8 MB or one file');
    open = packet.remaining;
  }
  return taken;
};

test('healthz names the download features', async () => {
  const health = await fetch(`${endpoint}/healthz`).then(response => response.json());
  assert.deepEqual(health.features, ['pageCapture', 'pageSnapshot', 'assetList', 'clickDownloads', 'logoCandidates', 'requestCaps', 'fileUploads', 'configurableLimits', 'fileFetch']);
  assert.equal(health.unavailableFeatures, undefined, 'the downloads directory exists: the size watch works');
  assert.equal(health.limits.maxTypedChars, 200);
  assert.equal(health.limits.assetMaxFileBytes, 25_000_000);
});

test('capture: the content pictures of a product page (largest srcset candidate, CSS background, og image), facts, DOM and screenshot parts; held bytes come back intact', async () => {
  const opened = await session('navigate', { url: `${shop}/produkte/trekkingrad-tour-7/` });
  assert.equal(opened.reason, 'OK');
  const captured = await session('analyse', { sessionKey: opened.sessionKey, name: 'capture', parts: ['text', 'html', 'images', 'screenshots'] });
  assert.equal(captured.reason, 'OK', JSON.stringify(captured));
  const facts = expected().shop;
  const pictures = captured.files.filter(file => ['image', 'background', 'socialPreview', 'poster'].includes(file.role));
  assert.deepEqual(pictures.map(file => file.name).sort(), [...facts.contentImages].sort());
  assert.ok(!captured.files.some(file => file.name === facts.logo), 'the logo strip is no content picture');
  assert.deepEqual(pictures.filter(file => file.role === 'image' && file.alt === null).map(file => file.name).sort(), [...facts.imagesWithoutAlt].sort());
  const social = pictures.find(file => file.name === 'tour7-social.jpg');
  assert.equal(social.role, 'socialPreview');
  assert.deepEqual(social.usedAs.sort(), ['og:image', 'twitter:image']);
  assert.equal(captured.page.title, 'Trekkingrad Tour 7 – Radhaus Lindenau');
  assert.equal(captured.page.statusCode, 200);
  assert.deepEqual(captured.page.jsonLdTypes, ['Product']);
  assert.ok(captured.page.links.some(link => link.url === `${shop}/service/` && link.internal));
  assert.ok(captured.page.headings.some(heading => heading.level === 1 && heading.text === 'Trekkingrad Tour 7'));
  for (const name of ['page.html', 'source.html', 'screenshot-viewport.png', 'screenshot-page-01.jpg']) {
    assert.ok(captured.files.some(file => file.name === name && file.held), `${name} held`);
  }
  const held = captured.files.filter(file => file.held);
  const taken = await takeAllFiles(opened.sessionKey, captured.captureId, held.map(file => file.fileId));
  for (const file of held) {
    assert.equal(crypto.createHash('sha256').update(taken.get(file.fileId)).digest('hex'), file.sha256, file.name);
  }
  const big = captured.files.find(file => file.name === 'tour7-1600.jpg');
  if (big.held) assert.deepEqual(taken.get(big.fileId), fs.readFileSync(path.join(SITES_FOLDER, 'shop/assets/img/tour7-1600.jpg')));
  // a new capture replaces the last one
  const again = await session('analyse', { sessionKey: opened.sessionKey, name: 'capture', parts: ['text'] });
  assert.equal((await session('files', { sessionKey: opened.sessionKey, captureId: captured.captureId, fileIds: ['f1'] })).reason, 'CAPTURE_GONE');
  assert.notEqual(again.captureId, captured.captureId);
});

test('capture: images all takes every gallery picture; the logo part exports the inline SVG logo', async () => {
  const gallery = await session('navigate', { url: `${shop}/galerie/` });
  const all = await session('analyse', { sessionKey: gallery.sessionKey, name: 'capture', parts: ['images'], images: 'all' });
  assert.equal(all.reason, 'OK');
  assert.equal(all.files.filter(file => /^bild-\d{3}\.png$/.test(file.name)).length, expected().shop.galleryImages);
  await session('close', { sessionKey: gallery.sessionKey });
  const sponsor = await session('navigate', { url: `http://kettenwerk.test:${fixtures.port}/` });
  const logo = await session('analyse', { sessionKey: sponsor.sessionKey, name: 'capture', parts: ['logo'] });
  assert.equal(logo.reason, 'OK');
  assert.ok(logo.files.some(file => file.role === 'logo' && file.name === 'logo.svg' && file.held), JSON.stringify(logo.skipped));
  assert.ok(logo.files.some(file => file.role === 'logo' && file.name === 'logo.png'));
});

test('assets logo: a generic animated icon beside the logo is no second logo; a larger served rendition is kept; a declared logo stands in', async () => {
  const exportLogo = async pagePath => {
    const opened = await session('navigate', { url: `${site}${pagePath}` });
    const assets = await session('analyse', { sessionKey: opened.sessionKey, name: 'assets', kinds: ['logo'] });
    await session('close', { sessionKey: opened.sessionKey });
    assert.equal(assets.reason, 'OK');
    return Object.fromEntries(assets.files.map(file => [file.name, file]));
  };

  const beside = await exportLogo('/logo-icon-beside');
  assert.deepEqual(Object.keys(beside), ['logo.png'], 'only the drawn logo: no logo-original.gif of the icon');
  const drawn = readPng(Buffer.from(beside['logo.png'].content, 'base64'));
  assert.deepEqual([drawn.width, drawn.height], [320, 80], 'the 160 × 40 logo at 2×, not the 48 × 48 icon');
  assert.deepEqual(drawn.pixel(160, 40).slice(0, 3), [0x0a, 0x7d, 0x5c]);

  const large = await exportLogo('/logo-large-original');
  assert.deepEqual(Object.keys(large).sort(), ['logo-original.png', 'logo.png']);
  assert.deepEqual([large['logo-original.png'].width, large['logo-original.png'].height], [640, 160]);
  assert.match(large['logo-original.png'].sourceUrl, /\/brand\/example-logo-large\.png$/);

  const declared = await exportLogo('/logo-declared-only');
  assert.deepEqual(Object.keys(declared), ['logo.png']);
  assert.equal(declared['logo.png'].declared, 'schema.org');
  assert.match(declared['logo.png'].sourceUrl, /\/brand\/example-declared-logo\.png$/);
  assert.deepEqual(readPng(Buffer.from(declared['logo.png'].content, 'base64')).pixel(90, 90).slice(0, 3), [0xe4, 0x57, 0x2e]);
});

test('fetch: a large file streams whole and from an offset; a public page that redirects into a private address is refused', async () => {
  const local = fs.readFileSync(path.join(SITES_FOLDER, 'shop/media/werkstatt-rundgang.mp4'));
  const stream = async body => fetch(`${endpoint}/browser/fetch`, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Render-Token': TOKENS.prod }, body: JSON.stringify(body) });
  const whole = await stream({ url: `${shop}/media/werkstatt-rundgang.mp4` });
  assert.equal(whole.headers.get('x-fetch-reason'), 'OK');
  assert.equal(whole.headers.get('x-fetch-total-size'), String(local.length));
  assert.equal(whole.headers.get('x-fetch-content-type'), 'video/mp4');
  assert.deepEqual(Buffer.from(await whole.arrayBuffer()), local);
  const rest = await stream({ url: `${shop}/media/werkstatt-rundgang.mp4`, offset: 10_000_000 });
  assert.equal(rest.headers.get('x-fetch-offset'), '10000000');
  assert.deepEqual(Buffer.from(await rest.arrayBuffer()), local.subarray(10_000_000));
  const blocked = await stream({ url: `${shop}/weiter-intern/` });
  assert.equal((await blocked.json()).data.reason, 'BLOCKED');
  assert.equal(hitsFor('/private-hit-download').length, 0);
  const unknown = await fetch(`${endpoint}/browser/fetch`, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ url: `${shop}/` }) });
  assert.equal(unknown.status, 401);
});

test('fetch cap: a file announced over the cap is refused before its body, one without a size is cut at the cap, one at the cap streams whole', async () => {
  const local = fs.readFileSync(path.join(SITES_FOLDER, 'shop/media/werkstatt-rundgang.mp4'));
  const stream = async body => fetch(`${endpoint}/browser/fetch`, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Render-Token': TOKENS.prod }, body: JSON.stringify(body) });
  const health = await (await fetch(`${endpoint}/healthz`)).json();
  assert.equal(health.limits.fetchMaxBytes, 52_428_800, 'the ceiling of the renderer (RENDER_FETCH_MAX_BYTES)');

  const hitsBefore = hitsFor('/files/gross.bin').length;
  // no maxBytes: the renderer's ceiling (50 MiB) holds against the announced 100 MiB
  const announced = await (await stream({ url: `http://other.test:${fixtures.port}/files/gross.bin` })).json();
  assert.equal(announced.data.reason, 'TOO_LARGE', JSON.stringify(announced));
  assert.equal(announced.data.maxBytes, 52_428_800);
  assert.equal(announced.data.totalSize, 100 * 1024 * 1024);
  assert.equal(announced.data.message, 'the file is larger than the cap per download');
  assert.equal(hitsFor('/files/gross.bin').length, hitsBefore + 1, 'asked once');
  const asked = await (await stream({ url: `http://other.test:${fixtures.port}/files/gross.bin`, maxBytes: 1_000_000 })).json();
  assert.deepEqual([asked.data.reason, asked.data.maxBytes], ['TOO_LARGE', 1_000_000], 'the caller asks for less');
  const tooMuch = await (await stream({ url: `http://other.test:${fixtures.port}/files/gross.bin`, maxBytes: 200 * 1024 * 1024 })).json();
  assert.deepEqual([tooMuch.data.reason, tooMuch.data.maxBytes], ['TOO_LARGE', 52_428_800], 'never more than the ceiling');

  const chunked = await stream({ url: `http://other.test:${fixtures.port}/files/ohne-laenge.bin`, maxBytes: 1_000_000 });
  assert.equal(chunked.headers.get('x-fetch-reason'), 'OK');
  assert.equal(chunked.headers.get('x-fetch-max-bytes'), '1000000');
  assert.equal(chunked.headers.get('x-fetch-total-size'), null);
  let received = 0;
  let cut = null;
  try {
    for await (const chunk of chunked.body) received += chunk.length;
  } catch (error) {
    cut = error;
  }
  assert.ok(cut, 'the stream ends cut, never as a complete answer');
  assert.equal(received, 1_000_000, 'the bytes up to the cap');

  const atCap = await stream({ url: `${shop}/media/werkstatt-rundgang.mp4`, maxBytes: local.length });
  assert.equal(atCap.headers.get('x-fetch-reason'), 'OK');
  assert.deepEqual(Buffer.from(await atCap.arrayBuffer()), local);
  const rangedOver = await (await stream({ url: `${shop}/media/werkstatt-rundgang.mp4`, offset: 10_000_000, maxBytes: local.length - 1 })).json();
  assert.equal(rangedOver.data.reason, 'TOO_LARGE', 'from an offset the whole file counts');
  assert.match(docker('logs', containerId), /"reason":"TOO_LARGE"/, 'the log names the cap');
});

test('fetch: a server that cuts the connection after a browser User-Agent gets the file under the renderer\'s own name', async () => {
  const fileUrl = `http://other.test:${fixtures.port}/files/nur-programme.bin`;
  const hitsBefore = hitsFor('/files/nur-programme.bin').length;
  const streamed = await fetch(`${endpoint}/browser/fetch`, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Render-Token': TOKENS.prod },
    body: JSON.stringify({ url: fileUrl, userAgent: 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36' }) });
  assert.equal(streamed.headers.get('x-fetch-reason'), 'OK');
  assert.equal(Buffer.from(await streamed.arrayBuffer()).toString(), 'programm-datei');
  assert.equal(hitsFor('/files/nur-programme.bin').length, hitsBefore + 2, 'once as the browser, once under the renderer\'s name');
  const logs = docker('logs', containerId);
  assert.match(logs, /"userAgentRepeated":true/);
});

test('fetch: a host that does not answer names the cause (phase, code, family, address)', async () => {
  // a fixture host name resolves to the host gateway; nothing listens on port 9 there
  const answer = await (await fetch(`${endpoint}/browser/fetch`, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Render-Token': TOKENS.prod },
    body: JSON.stringify({ url: 'http://other.test:9/files/nichts.bin' }) })).json();
  assert.equal(answer.data.reason, 'FETCH_FAILED', JSON.stringify(answer));
  assert.equal(answer.data.cause.phase, 'connect');
  assert.match(answer.data.cause.code, /^E[A-Z]+$/);
  assert.ok(['IPv4', 'IPv6'].includes(answer.data.cause.family), JSON.stringify(answer.data.cause));
  assert.ok(answer.data.cause.address, JSON.stringify(answer.data.cause));
});


// ---- web tooling: page snapshot, asset list and saves, click downloads, logo candidates (static fixture pages)

/** Every held file of a capture, by its file id. */
const takeFiles = async (sessionKey, captureId, fileIds) => {
  const bytes = {};
  let asked = fileIds;
  while (asked.length) {
    const packet = await session('files', { sessionKey, captureId, fileIds: asked });
    assert.equal(packet.reason, 'OK', JSON.stringify(packet));
    for (const file of packet.files) bytes[file.fileId] = Buffer.from(file.content, 'base64');
    asked = packet.remaining;
  }
  return bytes;
};

test('logo: the empty nav div painted by a stylesheet background wins over the hero icon of the first <header>', async () => {
  const opened = await session('navigate', { url: `${site}/logo-hero-first` });
  const logo = await session('logo', { sessionKey: opened.sessionKey });
  assert.equal(logo.reason, 'OK', JSON.stringify(logo));
  assert.equal(logo.decision, 'clear');
  const [best] = logo.candidates;
  assert.equal(best.source, 'homeLink');
  assert.equal(best.type, 'background');
  assert.match(best.selector, /div:nth-child\(1\)$/);
  assert.match(best.url, /\/brand\/example-logo-nav\.svg$/);
  assert.ok(!logo.candidates.some(candidate => /icon-ai\.gif/.test(candidate.url ?? '')), JSON.stringify(logo.candidates));
  assert.ok(logo.candidates.some(candidate => candidate.source === 'footer'), 'the footer logo stays a lower candidate');
  assert.ok(logo.candidates.length <= 5 && logo.candidates.every(candidate => candidate.confidence >= 0 && candidate.confidence <= 1));
  const preview = logo.files.find(file => file.name === 'logo-candidates.png');
  assert.ok(preview, JSON.stringify(logo.skipped));
  const previewBytes = (await takeFiles(opened.sessionKey, logo.captureId, [preview.fileId]))[preview.fileId];
  assert.equal(previewBytes.subarray(0, 8).toString('hex'), PNG_SIGNATURE);

  const chosen = await session('logo', { sessionKey: opened.sessionKey, candidate: 1 });
  assert.equal(chosen.chosen.key, best.key);
  const names = chosen.files.map(file => file.name).sort();
  assert.deepEqual(names, ['logo.png', 'logo.svg']);
  const files = await takeFiles(opened.sessionKey, chosen.captureId, chosen.files.map(file => file.fileId));
  const svg = files[chosen.files.find(file => file.name === 'logo.svg').fileId].toString('utf8');
  assert.equal(svg, NAV_LOGO_SVG, 'the served SVG of the background');

  // the export of a download and of browserExportAssets takes the same logo
  const assets = await session('analyse', { sessionKey: opened.sessionKey, name: 'assets', kinds: ['logo'] });
  assert.ok(assets.files.some(file => file.name === 'logo.svg' && /example-logo-nav\.svg$/.test(file.sourceUrl)), JSON.stringify(assets.skipped));
});

test('logo: small SVG icons in the header (one in the home link) never beat the painted logo div in the nav home link', async () => {
  const opened = await session('navigate', { url: `${site}/logo-icons-header` });
  const logo = await session('logo', { sessionKey: opened.sessionKey });
  assert.equal(logo.decision, 'clear', JSON.stringify(logo.candidates));
  assert.equal(logo.candidates[0].type, 'background');
  assert.match(logo.candidates[0].url, /example-logo-nav\.svg$/);
  const assets = await session('analyse', { sessionKey: opened.sessionKey, name: 'assets', kinds: ['logo'] });
  const svg = assets.files.find(file => file.name === 'logo.svg');
  assert.ok(svg && /example-logo-nav\.svg$/.test(svg.sourceUrl), JSON.stringify(assets.files.map(file => [file.name, file.sourceUrl])));
});

test('page snapshot: DOM with local references, every buffered body, inline SVG, screenshot and manifest; the rest skipped as cap', async () => {
  const opened = await session('navigate', { url: `${site}/tooling` });
  const snapshot = await session('pageSnapshot', { sessionKey: opened.sessionKey });
  assert.equal(snapshot.reason, 'OK', JSON.stringify(snapshot));
  const paths = snapshot.files.map(file => file.path);
  for (const expected of ['index.html', 'screenshot.png', 'css/site.css', 'img/photo-1600.png', 'img/banner.png', 'fonts/tooling-sans.woff2', 'js/app.js', 'data/menu.json', 'svg/svg-001.svg', 'manifest.json']) {
    assert.ok(paths.includes(expected), `${expected} in ${paths.join(', ')}`);
  }
  const files = await takeFiles(opened.sessionKey, snapshot.captureId, snapshot.files.map(file => file.fileId));
  const byPath = Object.fromEntries(snapshot.files.map(file => [file.path, files[file.fileId]]));
  const html = byPath['index.html'].toString('utf8');
  assert.match(html, /href="css\/site\.css"/);
  assert.match(html, /srcset="img\/photo-1600\.png 1600w"/);
  assert.match(html, /Content-Security-Policy/);
  assert.match(html, /<script src="js\/app\.js" type="text\/plain">/);
  assert.doesNotMatch(html, /consent fallback/, 'the renderer’s own style is not part of the page');
  assert.doesNotMatch(html, / onclick=/, 'event attributes are inert');
  assert.match(byPath['css/site.css'].toString('utf8'), /url\("\.\.\/img\/banner\.png"\)/);
  assert.ok(byPath['img/photo-1600.png'].equals(PHOTO_LARGE));
  assert.equal(byPath['screenshot.png'].subarray(0, 8).toString('hex'), PNG_SIGNATURE);
  const manifest = JSON.parse(byPath['manifest.json'].toString('utf8'));
  const photo = manifest.files.find(entry => entry.path === 'img/photo-1600.png');
  assert.equal(photo.status, 200);
  assert.equal(photo.mime, 'image/png');
  assert.ok(photo.usedBy.some(use => /picture/.test(use.selector)), JSON.stringify(photo.usedBy));

  // a small cap: DOM, screenshot and CSS first; what is left out is listed, never cut silently
  const capped = await session('pageSnapshot', { sessionKey: opened.sessionKey, maxBytes: snapshot.files.find(file => file.path === 'screenshot.png').size + 1_300_000 });
  const cappedPaths = capped.files.map(file => file.path);
  assert.ok(cappedPaths.includes('index.html') && cappedPaths.includes('screenshot.png') && cappedPaths.includes('manifest.json'), cappedPaths.join(', '));
  assert.ok(capped.skipped.some(entry => entry.path === 'js/app.js' && entry.reason === 'cap'), JSON.stringify(capped.skipped));
  assert.ok(cappedPaths.includes('css/site.css') && cappedPaths.includes('img/photo-1600.png'), 'CSS and pictures before scripts');
  const named = new Set([...cappedPaths, ...capped.skipped.map(entry => entry.path)]);
  for (const path of snapshot.files.map(file => file.path)) assert.ok(named.has(path), `${path} is stored or listed as skipped`);
});

test('assets: listed with ids, the same id in the text snapshot; saved as source (largest candidate), svg and png from the buffer', async () => {
  const opened = await session('navigate', { url: `${site}/tooling` });
  const before = fixtures.hits.length;
  const listed = await session('assets', { sessionKey: opened.sessionKey });
  assert.equal(listed.reason, 'OK');
  const byKind = kind => listed.assets.filter(asset => asset.kind === kind);
  const photo = byKind('image').find(asset => /photo-1600/.test(asset.url));
  assert.ok(photo, JSON.stringify(listed.assets));
  assert.equal(photo.region, 'main');
  assert.ok(byKind('background').some(asset => /banner\.png$/.test(asset.url)));
  assert.equal(byKind('svg').length, 1);
  assert.equal(byKind('svg')[0].region, 'header');
  assert.ok(byKind('font').some(asset => /tooling-sans/.test(asset.url)));
  assert.ok(byKind('data').some(asset => /menu\.json$/.test(asset.url)));
  assert.ok(byKind('document').some(asset => /preisliste\.pdf$/.test(asset.url) && asset.buffered === false));
  assert.ok(byKind('stylesheet').some(asset => /site\.css$/.test(asset.url)));
  assert.ok(listed.assets.every(asset => /^a\d+$/.test(asset.id)));

  const text = await session('snapshot', { sessionKey: opened.sessionKey, mode: 'text' });
  assert.match(text.text, new RegExp(`!\\[Foto\\] \\[asset=${photo.id}\\]`), text.text);

  const source = await session('saveAssets', { sessionKey: opened.sessionKey, ids: [photo.id], form: 'source' });
  assert.equal(source.files.length, 1, JSON.stringify(source.skipped));
  assert.match(source.files[0].name, /photo-1600\.png$/);
  assert.deepEqual([source.files[0].width, source.files[0].height], [1600, 800]);
  const sourceBytes = await takeFiles(opened.sessionKey, source.captureId, [source.files[0].fileId]);
  assert.ok(sourceBytes[source.files[0].fileId].equals(PHOTO_LARGE));

  const svg = await session('saveAssets', { sessionKey: opened.sessionKey, ids: [byKind('svg')[0].id], form: 'svg' });
  const svgText = (await takeFiles(opened.sessionKey, svg.captureId, [svg.files[0].fileId]))[svg.files[0].fileId].toString('utf8');
  assert.match(svgText, /fill="#0a7d5c"/, 'the class style written in: self-contained');

  const png = await session('saveAssets', { sessionKey: opened.sessionKey, ids: [byKind('background').find(asset => /banner/.test(asset.url)).id], form: 'png' });
  assert.equal(png.files[0].width, 600);
  assert.ok(Math.abs(png.files[0].height - 100) <= 1, String(png.files[0].height));
  const noSvg = await session('saveAssets', { sessionKey: opened.sessionKey, ids: [photo.id], form: 'svg' });
  assert.equal(noSvg.skipped[0].reason, 'NO_SVG');
  const document = await session('saveAssets', { sessionKey: opened.sessionKey, ids: [byKind('document')[0].id], form: 'source' });
  assert.equal(document.skipped[0].reason, 'NOT_BUFFERED', 'a linked file the page never loaded is not fetched');
  assert.equal(fixtures.hits.slice(before).filter(hit => /preisliste|photo|banner/.test(hit.path)).length, 0, 'no new request for the saves');
});

test('click downloads: off by default and said so; on, the file is stored with its cap and the click names it', async () => {
  const clickDownload = async (openFields, buttonName) => {
    const opened = await session('navigate', { url: `${site}/tooling`, ...openFields });
    const interactive = await session('snapshot', { sessionKey: opened.sessionKey, mode: 'interactive' });
    const clicked = await session('act', { sessionKey: opened.sessionKey, action: 'click', ref: refOf(interactive.text, buttonName) });
    return { sessionKey: opened.sessionKey, clicked };
  };
  const off = await clickDownload({}, 'Preisliste herunterladen');
  assert.equal(off.clicked.reason, 'OK');
  assert.deepEqual(off.clicked.downloads.map(entry => [entry.state, entry.reason]), [['refused', 'CLICK_DOWNLOADS_OFF']]);
  assert.match(off.clicked.downloads[0].message, /off/);
  await session('close', { sessionKey: off.sessionKey });

  const on = await clickDownload({ acceptClickDownloads: true, maxDownloadBytes: 4096 }, 'Preisliste herunterladen');
  const [stored] = on.clicked.downloads;
  assert.equal(stored.state, 'stored', JSON.stringify(on.clicked.downloads));
  assert.equal(stored.suggestedFilename, 'preisliste.pdf');
  assert.equal(stored.size, PRICE_LIST_PDF.length);
  const bytes = await takeFiles(on.sessionKey, stored.captureId, [stored.fileId]);
  assert.ok(bytes[stored.fileId].equals(PRICE_LIST_PDF));
  assert.equal((await session('files', { sessionKey: on.sessionKey, captureId: stored.captureId, fileIds: [stored.fileId] })).reason, 'CAPTURE_GONE', 'released once taken');
  const limits = await session('open', { acceptClickDownloads: true, maxDownloadBytes: 4096 });
  assert.equal(limits.limits.acceptClickDownloads, true);
  assert.equal(limits.limits.maxDownloadBytes, 4096);
  await session('close', { sessionKey: limits.sessionKey });
  await session('close', { sessionKey: on.sessionKey });

  const large = await clickDownload({ acceptClickDownloads: true, maxDownloadBytes: 4096 }, 'Große Datei');
  assert.deepEqual(large.clicked.downloads.map(entry => [entry.state, entry.reason]), [['refused', 'TOO_LARGE']]);
});

test('click downloads: a click with expectDownload waits for the download a waiting page starts later (in an iframe)', async () => {
  const opened = await session('navigate', { url: `${site}/tooling/delayed`, acceptClickDownloads: true, maxDownloadBytes: 4096 });
  const interactive = await session('snapshot', { sessionKey: opened.sessionKey, mode: 'interactive' });
  const clicked = await session('act', { sessionKey: opened.sessionKey, action: 'click', ref: refOf(interactive.text, 'Warteseite herunterladen'), expectDownload: true });
  assert.equal(clicked.reason, 'OK', JSON.stringify(clicked));
  assert.equal(clicked.downloadWait.state, 'download', JSON.stringify(clicked.downloadWait));
  assert.ok(clicked.downloadWait.waitedMs >= 1500, `waited for the script: ${clicked.downloadWait.waitedMs}`);
  const [stored] = clicked.downloads;
  assert.equal(stored?.state, 'stored', JSON.stringify(clicked.downloads));
  assert.equal(stored.suggestedFilename, 'preisliste.pdf');
  const bytes = await takeFiles(opened.sessionKey, stored.captureId, [stored.fileId]);
  assert.ok(bytes[stored.fileId].equals(PRICE_LIST_PDF));
  assert.ok((clicked.frameUrls ?? []).some(url => url.endsWith('/tooling/waiting-frame')), `the waiting page's frame is named: ${JSON.stringify(clicked.frameUrls)}`);
});

test('click downloads: a click with expectDownload that navigates to a PDF the browser shows stores the PDF', async () => {
  const opened = await session('navigate', { url: `${site}/tooling/delayed`, acceptClickDownloads: true, maxDownloadBytes: 4096 });
  const interactive = await session('snapshot', { sessionKey: opened.sessionKey, mode: 'interactive' });
  const clicked = await session('act', { sessionKey: opened.sessionKey, action: 'click', ref: refOf(interactive.text, 'PDF öffnen'), expectDownload: true });
  assert.equal(clicked.reason, 'OK', JSON.stringify(clicked));
  assert.equal(clicked.navigated, true);
  assert.equal(clicked.downloadWait.state, 'fileResponse', JSON.stringify(clicked.downloadWait));
  const [stored] = clicked.downloads;
  assert.equal(stored?.state, 'stored', JSON.stringify(clicked.downloads));
  assert.equal(stored.via, 'navigation');
  assert.equal(stored.suggestedFilename, 'preisliste.pdf');
  assert.ok(stored.url.endsWith('/tooling/preisliste.pdf'));
  const bytes = await takeFiles(opened.sessionKey, stored.captureId, [stored.fileId]);
  assert.ok(bytes[stored.fileId].equals(PRICE_LIST_PDF));

  // without expectDownload the same click only navigates (the PDF stays in the viewer)
  const again = await session('navigate', { sessionKey: opened.sessionKey, url: `${site}/tooling/delayed` });
  const plain = await session('act', { sessionKey: opened.sessionKey, action: 'click', ref: refOf((await session('snapshot', { sessionKey: again.sessionKey, mode: 'interactive' })).text, 'PDF öffnen') });
  assert.equal(plain.downloadWait, undefined);
  assert.deepEqual(plain.downloads, []);
});

test('click downloads: a waiting page that never downloads answers after the wait and names the file it links', async () => {
  const opened = await session('navigate', { url: `${site}/tooling/delayed`, acceptClickDownloads: true, maxDownloadBytes: 4096 });
  const interactive = await session('snapshot', { sessionKey: opened.sessionKey, mode: 'interactive' });
  const startedAt = Date.now();
  const clicked = await session('act', { sessionKey: opened.sessionKey, action: 'click', ref: refOf(interactive.text, 'Warteseite ohne Download'), expectDownload: true });
  assert.equal(clicked.reason, 'OK', JSON.stringify(clicked));
  assert.deepEqual(clicked.downloads, []);
  assert.equal(clicked.downloadWait.state, 'none', JSON.stringify(clicked.downloadWait));
  assert.equal(clicked.downloadWait.waitingPage, true);
  assert.ok(clicked.downloadWait.waitedMs >= CLICK_DOWNLOAD_WAIT_MS - 1500, `waited: ${clicked.downloadWait.waitedMs}`);
  assert.ok(Date.now() - startedAt < CLICK_DOWNLOAD_WAIT_MS + 15_000, 'the wait is bounded');
  assert.equal(clicked.downloadWait.fileUrl, `${site}/tooling/files/bericht.pdf`);
});

test('click downloads: a download that redirects into a private address is refused on every path (button, download link, new window)', async () => {
  const opened = await session('open', { acceptClickDownloads: true, maxDownloadBytes: 4096 });
  const downloads = [];
  // a blocked hop leaves Chrome's error page: each click starts from the page again
  for (const name of ['Umgeleiteter Knopf', 'Umgeleiteter Link', 'Umgeleitetes Fenster']) {
    assert.equal((await session('navigate', { sessionKey: opened.sessionKey, url: `${site}/download-redirects` })).reason, 'OK');
    const interactive = await session('snapshot', { sessionKey: opened.sessionKey, mode: 'interactive' });
    const clicked = await session('act', { sessionKey: opened.sessionKey, action: 'click', ref: refOf(interactive.text, name) });
    downloads.push(...(clicked.downloads ?? []));
  }
  await sleep(1500);
  assert.deepEqual([...new Set(hitsFor('/download-redirect/').map(hit => hit.path))].sort(),
    ['/download-redirect/attribute', '/download-redirect/button', '/download-redirect/window'], 'every first hop went out');
  assert.deepEqual(hitsFor('/private-hit-click').map(hit => hit.path), [], 'no hop reached the private address');
  assert.deepEqual(downloads.filter(entry => entry.state === 'stored'), [], JSON.stringify(downloads));
  const { events } = await session('log', { sessionKey: opened.sessionKey });
  const blocked = events.filter(entry => entry.type === 'blocked' || entry.type === 'downloadRefused').map(entry => entry.url ?? '');
  assert.ok(blocked.some(url => url.includes('/private-hit-click-button')), `button hop blocked: ${JSON.stringify(events.slice(-12))}`);
});

test('click downloads: a large octet-stream of another host (Content-Length over the cap) is refused TOO_LARGE with its address, by link, redirect and new window', async () => {
  const opened = await session('navigate', { url: `${site}/cross-host-download`, acceptClickDownloads: true, maxDownloadBytes: 4096 });
  const fileUrl = `http://other.test:${fixtures.port}/files/gross.bin`;
  for (const name of ['Große Datei anderswo', 'Umgeleitete große Datei', 'Große Datei im neuen Fenster']) {
    assert.equal((await session('navigate', { sessionKey: opened.sessionKey, url: `${site}/cross-host-download` })).reason, 'OK');
    const interactive = await session('snapshot', { sessionKey: opened.sessionKey, mode: 'interactive' });
    const clicked = await session('act', { sessionKey: opened.sessionKey, action: 'click', ref: refOf(interactive.text, name), expectDownload: true });
    assert.equal(clicked.reason, 'OK', `${name}: ${JSON.stringify(clicked)}`);
    assert.deepEqual(clicked.downloads.map(entry => [entry.state, entry.reason, entry.url]), [['refused', 'TOO_LARGE', fileUrl]], `${name}: ${JSON.stringify(clicked.downloads)}`);
    assert.equal(clicked.downloadWait.state, 'download', `${name}: the download listener saw it`);
  }
});

/** The cap of the size tests: 5 MiB, so a stream without a size runs a while before it reaches it */
const SIZE_TEST_CAP_BYTES = 5 * 1024 * 1024;
/**
 * How far a stream without a size may run over the cap on disk before the watch cancels it, at the rate of a fast real
 * link (THROTTLED_FILE_BYTES_PER_SECOND): what arrives in 40 ms (one look every 20 ms, the cancel's round trip)
 */
const SIZE_TEST_MARGIN_BYTES = 2 * 1024 * 1024;

test('click downloads: a Content-Length over the cap is refused at its headers, before its body: no byte on disk, one log line', async () => {
  const opened = await session('navigate', { url: `${site}/cross-host-download`, acceptClickDownloads: true, maxDownloadBytes: SIZE_TEST_CAP_BYTES });
  const interactive = await session('snapshot', { sessionKey: opened.sessionKey, mode: 'interactive' });
  const logLinesBefore = clickDownloadLogLines().length;
  const { result: clicked, peakBytes } = await measureDownloadsPeak('announced', () => session('act', { sessionKey: opened.sessionKey, action: 'click', ref: refOf(interactive.text, 'Große Datei anderswo'), expectDownload: true }));
  assert.equal(clicked.reason, 'OK', JSON.stringify(clicked));
  assert.deepEqual(clicked.downloads.map(entry => [entry.state, entry.reason, entry.via, entry.size]), [['refused', 'TOO_LARGE', 'headers', 100 * 1024 * 1024]], JSON.stringify(clicked.downloads));
  assert.equal(clicked.downloads[0].transfer, undefined, 'the transfer stays in the log');
  console.log(`on-disk peak, Content-Length over the cap: ${peakBytes} bytes`);
  assert.equal(peakBytes, 0, 'not a byte reached the downloads directory');
  const lines = clickDownloadLogLines().slice(logLinesBefore);
  assert.equal(lines.length, 1, JSON.stringify(lines));
  assert.equal(lines[0].host, 'other.test');
  assert.equal(lines[0].outcome, 'TOO_LARGE');
  assert.equal(lines[0].totalBytes, 100 * 1024 * 1024);
  assert.equal(lines[0].receivedBytes, 0);
  assert.ok(Number.isFinite(lines[0].durationMs));
  assert.ok(!JSON.stringify(lines[0]).includes('/files/'), 'no path in the log');
});

/** A click on a chunked file of the cross-host page under the size-test cap: its answer, on-disk peak and log line */
const clickChunkedFile = async (name, linkName) => {
  const opened = await session('navigate', { url: `${site}/cross-host-download`, acceptClickDownloads: true, maxDownloadBytes: SIZE_TEST_CAP_BYTES });
  const interactive = await session('snapshot', { sessionKey: opened.sessionKey, mode: 'interactive' });
  const logLinesBefore = clickDownloadLogLines().length;
  const { result: clicked, peakBytes } = await measureDownloadsPeak(name, () => session('act', { sessionKey: opened.sessionKey, action: 'click', ref: refOf(interactive.text, linkName), expectDownload: true }));
  assert.equal(clicked.reason, 'OK', JSON.stringify(clicked));
  assert.deepEqual(clicked.downloads.map(entry => [entry.state, entry.reason]), [['refused', 'TOO_LARGE']], JSON.stringify(clicked.downloads));
  const lines = clickDownloadLogLines().slice(logLinesBefore);
  assert.equal(lines.length, 1, JSON.stringify(lines));
  assert.equal(lines[0].host, 'other.test');
  assert.equal(lines[0].outcome, 'TOO_LARGE');
  assert.equal(lines[0].totalBytes, null);
  assert.ok(lines[0].receivedBytes > SIZE_TEST_CAP_BYTES, JSON.stringify(lines[0]));
  return { peakBytes, line: lines[0] };
};

test('click downloads: a chunked file over the cap is cancelled while it arrives, within a small margin over the cap on disk', async () => {
  const { peakBytes, line } = await clickChunkedFile('chunked-throttled', 'Gedrosselte Datei ohne Länge');
  console.log(`on-disk peak, chunked at ${THROTTLED_FILE_BYTES_PER_SECOND / 1e6} MB/s over the cap: ${peakBytes} bytes (cap ${SIZE_TEST_CAP_BYTES}, watch saw ${line.receivedBytes} after ${line.durationMs} ms)`);
  assert.ok(peakBytes <= SIZE_TEST_CAP_BYTES + SIZE_TEST_MARGIN_BYTES, `on-disk peak ${peakBytes} within ${SIZE_TEST_MARGIN_BYTES} over the cap ${SIZE_TEST_CAP_BYTES}`);

  // the loopback delivers in the order of GB/s: what passes during the cancel's round trip is larger there, the file is
  // still cancelled far below its 100 MiB
  const loopback = await clickChunkedFile('chunked-loopback', 'Große Datei ohne Länge');
  console.log(`on-disk peak, chunked at loopback speed over the cap: ${loopback.peakBytes} bytes (cap ${SIZE_TEST_CAP_BYTES}, watch saw ${loopback.line.receivedBytes} after ${loopback.line.durationMs} ms)`);
  assert.ok(loopback.peakBytes < CROSS_HOST_LARGE_FILE_BYTES / 2, `cancelled long before the end: ${loopback.peakBytes}`);
});

test('click downloads: a file whose server answers after the wait is still the click\'s download (the wait goes on while the navigation is pending)', async () => {
  const opened = await session('navigate', { url: `${site}/cross-host-download`, acceptClickDownloads: true, maxDownloadBytes: 4096 });
  const interactive = await session('snapshot', { sessionKey: opened.sessionKey, mode: 'interactive' });
  const clicked = await session('act', { sessionKey: opened.sessionKey, action: 'click', ref: refOf(interactive.text, 'Langsame große Datei'), expectDownload: true });
  assert.equal(clicked.reason, 'OK', JSON.stringify(clicked));
  assert.ok(clicked.downloadWait.waitedMs >= CLICK_DOWNLOAD_WAIT_MS, `waited past the configured wait: ${clicked.downloadWait.waitedMs}`);
  assert.deepEqual(clicked.downloads.map(entry => [entry.state, entry.reason]), [['refused', 'TOO_LARGE']], JSON.stringify(clicked.downloads));
});

test('hotlink protection: the fetch of a file sends the page that showed it as Referer (its origin across hosts), the click-navigated PDF too', async () => {
  const fileUrl = `http://other.test:${fixtures.port}/hotlink/bericht.pdf`;
  const stream = async body => fetch(`${endpoint}/browser/fetch`, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Render-Token': TOKENS.prod }, body: JSON.stringify(body) });
  const without = await stream({ url: fileUrl });
  assert.notEqual(without.headers.get('x-fetch-reason'), 'OK', 'no Referer: the site answers 403');
  await without.arrayBuffer();
  const hitsBefore = hitsFor('/hotlink/').length;
  const withReferer = await stream({ url: fileUrl, referer: `${site}/cross-host-download?ansicht=1#google_vignette` });
  assert.equal(withReferer.headers.get('x-fetch-reason'), 'OK');
  assert.deepEqual(Buffer.from(await withReferer.arrayBuffer()), PRICE_LIST_PDF);
  assert.equal(hitsFor('/hotlink/').slice(hitsBefore)[0].referer, `${site}/`, 'another host gets the origin only (as Chrome sends it), never the fragment');

  const opened = await session('navigate', { url: `${site}/cross-host-download`, acceptClickDownloads: true, maxDownloadBytes: 4096 });
  const interactive = await session('snapshot', { sessionKey: opened.sessionKey, mode: 'interactive' });
  const clicked = await session('act', { sessionKey: opened.sessionKey, action: 'click', ref: refOf(interactive.text, 'Bericht mit Hotlink-Schutz'), expectDownload: true });
  const [stored] = clicked.downloads;
  assert.equal(stored?.state, 'stored', JSON.stringify(clicked.downloads));
  const bytes = await takeFiles(opened.sessionKey, stored.captureId, [stored.fileId]);
  assert.ok(bytes[stored.fileId].equals(PRICE_LIST_PDF));
});

// ---- regression guards before the release: a plain navigate, uploads end to end, the web tooling routes once each

test('navigate: a plain navigate answers 200 with OK (no upload involved)', async () => {
  const { status, json } = await call('/browser/session/navigate', { url: `${site}/` });
  assert.equal(status, 200, JSON.stringify(json));
  assert.equal(json.data.reason, 'OK');
  openSessions.set(json.data.sessionKey, TOKENS.prod);
  assert.equal(json.data.title, 'Fixture Start');
});

/** The file in parts of 45,000 bytes (the renderer's part size), as the PHP side sends it. */
const uploadInParts = async (sessionKey, name, bytes) => {
  let uploadId = null;
  let answer = null;
  for (let offset = 0; offset < bytes.length; offset += 45_000) {
    const part = bytes.subarray(offset, offset + 45_000);
    const final = offset + part.length >= bytes.length;
    answer = await session('upload', uploadId
      ? { sessionKey, uploadId, offset, content: part.toString('base64'), final }
      : { sessionKey, name, mimeType: 'application/octet-stream', content: part.toString('base64'), final });
    if (answer.reason !== 'OK') return answer;
    uploadId = answer.uploadId;
  }
  return answer;
};
const fnv1a = bytes => {
  let hash = 2166136261;
  for (const byte of bytes) hash = Math.imul(hash ^ byte, 16777619) >>> 0;
  return hash.toString(16);
};

test('uploads: a click with uploadIds fills the chooser with exactly the file sent in parts; switched off and over the cap are refused', async () => {
  const bytes = Buffer.from(Array.from({ length: 100_000 }, (_, index) => (index * 7 + 3) % 256));
  const opened = await session('navigate', { url: `${site}/upload`, allowFileUploads: true });
  assert.equal(opened.reason, 'OK');
  const uploaded = await uploadInParts(opened.sessionKey, 'messwerte.bin', bytes);
  assert.equal(uploaded.reason, 'OK', JSON.stringify(uploaded));
  assert.equal(uploaded.complete, true);
  assert.equal(uploaded.size, bytes.length);
  const interactive = await session('snapshot', { sessionKey: opened.sessionKey, mode: 'interactive' });
  const clicked = await session('act', { sessionKey: opened.sessionKey, action: 'click', ref: refOf(interactive.text, 'Datei'), uploadIds: [uploaded.uploadId] });
  assert.equal(clicked.reason, 'OK', JSON.stringify(clicked));
  assert.deepEqual(clicked.fileChoosers, [{ state: 'filled', files: [{ name: 'messwerte.bin', size: bytes.length }] }]);
  let shown = '';
  for (let attempt = 0; attempt < 20 && !/gewählt/.test(shown); attempt++) {
    shown = (await session('snapshot', { sessionKey: opened.sessionKey, mode: 'text' })).text;
    if (!/gewählt/.test(shown)) await sleep(250);
  }
  assert.match(shown, new RegExp(`gewählt messwerte\\.bin ${bytes.length} ${fnv1a(bytes)}`), 'the page read exactly the bytes sent');

  // over the cap of one upload (RENDER_UPLOAD_MAX_BYTES): the part that crosses it is refused and the upload dropped
  const tooLarge = await uploadInParts(opened.sessionKey, 'zu-gross.bin', Buffer.alloc(UPLOAD_MAX_BYTES + 15_000, 1));
  assert.equal(tooLarge.reason, 'TOO_LARGE', JSON.stringify(tooLarge));
  const dropped = await session('act', { sessionKey: opened.sessionKey, action: 'click', ref: refOf(interactive.text, 'Datei'), uploadIds: [tooLarge.uploadId] });
  assert.equal(dropped.reason, 'UPLOAD_UNKNOWN', 'a refused upload cannot be chosen');

  // switched off: the upload and a click naming an upload are refused, a chooser the click opens stays empty
  const off = await session('navigate', { url: `${site}/upload` });
  const offUpload = await session('upload', { sessionKey: off.sessionKey, name: 'a.bin', content: Buffer.from('abc').toString('base64') });
  assert.equal(offUpload.reason, 'UPLOADS_OFF');
  const offInteractive = await session('snapshot', { sessionKey: off.sessionKey, mode: 'interactive' });
  const offClick = await session('act', { sessionKey: off.sessionKey, action: 'click', ref: refOf(offInteractive.text, 'Datei'), uploadIds: ['u1'] });
  assert.equal(offClick.reason, 'UPLOADS_OFF');
  const plainClick = await session('act', { sessionKey: off.sessionKey, action: 'click', ref: refOf(offInteractive.text, 'Datei') });
  assert.deepEqual(plainClick.fileChoosers.map(entry => [entry.state, entry.reason]), [['refused', 'UPLOADS_OFF']]);
  assert.match((await session('snapshot', { sessionKey: off.sessionKey, mode: 'text' })).text, /leer/);
});

test('smoke: every web tooling route answers against the image (pageSnapshot, assets, saveAssets, logo, a click download)', async () => {
  const opened = await session('navigate', { url: `${site}/tooling`, acceptClickDownloads: true, maxDownloadBytes: 4096 });
  assert.equal(opened.reason, 'OK');
  const key = opened.sessionKey;
  const snapshot = await session('pageSnapshot', { sessionKey: key });
  assert.equal(snapshot.reason, 'OK', JSON.stringify(snapshot).slice(0, 500));
  assert.ok(snapshot.files.some(file => file.path === 'index.html'));
  const listed = await session('assets', { sessionKey: key });
  assert.equal(listed.reason, 'OK');
  const photo = listed.assets.find(asset => asset.kind === 'image');
  assert.ok(photo, JSON.stringify(listed.assets));
  const saved = await session('saveAssets', { sessionKey: key, ids: [photo.id], form: 'source' });
  assert.equal(saved.reason, 'OK', JSON.stringify(saved));
  assert.equal(saved.files.length, 1);
  const logo = await session('logo', { sessionKey: key });
  assert.equal(logo.reason, 'OK', JSON.stringify(logo).slice(0, 500));
  assert.ok(logo.candidates.length >= 1);
  const interactive = await session('snapshot', { sessionKey: key, mode: 'interactive' });
  const clicked = await session('act', { sessionKey: key, action: 'click', ref: refOf(interactive.text, 'Preisliste herunterladen') });
  assert.deepEqual(clicked.downloads.map(entry => entry.state), ['stored'], JSON.stringify(clicked.downloads));
  const bytes = await takeFiles(key, clicked.downloads[0].captureId, [clicked.downloads[0].fileId]);
  assert.ok(bytes[clicked.downloads[0].fileId].equals(PRICE_LIST_PDF));
});

test('overlay: a click that puts a full-viewport iframe or fixed layer over the page names it; a fragment-only change and a plain click name none', async () => {
  const opened = await session('open', {});
  const key = opened.sessionKey;
  const clickOn = async name => {
    assert.equal((await session('navigate', { sessionKey: key, url: `${site}/overlays` })).reason, 'OK');
    const interactive = await session('snapshot', { sessionKey: key, mode: 'interactive' });
    const clicked = await session('act', { sessionKey: key, action: 'click', ref: refOf(interactive.text, name) });
    assert.equal(clicked.reason, 'OK', JSON.stringify(clicked));
    return clicked;
  };
  const vignette = await clickOn('Anzeige laden');
  assert.deepEqual(vignette.overlay, { kind: 'iframe', tag: 'iframe', id: 'aswift_1' });
  assert.match(vignette.url, /\/overlays#google_vignette$/, 'the fragment of the ad interstitial');
  const layer = await clickOn('Ebene öffnen');
  assert.deepEqual(layer.overlay, { kind: 'layer', tag: 'div', id: 'cover' });
  const fragment = await clickOn('Nur Fragment');
  assert.equal(fragment.overlay, undefined, JSON.stringify(fragment.overlay));
  assert.match(fragment.url, /\/overlays#vignette$/);
  const plain = await clickOn('Nichts');
  assert.equal(plain.overlay, undefined);
  assert.match(plain.changed, /geklickt/);
  // a navigation never reads an overlay and answers 200
  const navigated = await call('/browser/session/navigate', { sessionKey: key, url: `${site}/overlays#vignette` });
  assert.equal(navigated.status, 200, JSON.stringify(navigated.json));
  assert.equal(navigated.json.data.overlay, undefined);
});

