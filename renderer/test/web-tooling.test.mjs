// Unit tests of the web tooling parts that need no browser: the caps from the environment and per request, the
// capture store's kinds, the page snapshot's choice and rewrite, the asset list and its ids, the click download
// decision, the request validation of the new actions, and the logo ranking. `npm test` (also run in the image build).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { capRequested, readSettings } from '../lib/settings.mjs';
import { CaptureStore } from '../lib/session/capture-store.mjs';
import {
  assignLocalPaths, buildSnapshotManifest, categorizeResponse, relativePath, rewriteCssReferences, selectWithinCap,
} from '../lib/analysis/snapshot-select.mjs';
import { AssetRegistry, assetKeyOf, buildAssetList, pageAssetList } from '../lib/analysis/asset-list.mjs';
import { decideDownload, safeDownloadName } from '../lib/session/downloads.mjs';
import { validateSessionRequest } from '../lib/session/requests.mjs';
import { decideLogo, rankLogoCandidates } from '../lib/analysis/logo-select.mjs';
import { pictureRefs, textView } from '../lib/session/snapshot.mjs';

const KEY = '0123456789abcdef.0123456789abcdef0123456789abcdef';

test('caps: the environment sets them, a request may only lower them; typed text has its own setting', () => {
  const defaults = readSettings({});
  assert.equal(defaults.assetMaxFileBytes, 25_000_000);
  assert.equal(defaults.maxTypedChars, 200);
  assert.equal(defaults.downloadMaxBytes, 52_428_800);
  assert.equal(defaults.downloadSessionBytes, 150_000_000);
  const raised = readSettings({ RENDER_ASSET_MAX_FILE_BYTES: '52428800', RENDER_MAX_TYPED_CHARS: '500', RENDER_DOWNLOAD_MAX_BYTES: '1000', RENDER_DOWNLOAD_SESSION_BYTES: 'x' });
  assert.equal(raised.assetMaxFileBytes, 52_428_800);
  assert.equal(raised.maxTypedChars, 500);
  assert.equal(raised.downloadMaxBytes, 1000);
  assert.equal(raised.downloadSessionBytes, 150_000_000, 'not a number: the default');
  assert.equal(capRequested(null, 25_000_000), 25_000_000);
  assert.equal(capRequested(10_000_000, 25_000_000), 10_000_000);
  assert.equal(capRequested(90_000_000, 25_000_000), 25_000_000, 'never above the deployment');
});

test('capture store: page and save captures replace their own kind, downloads stay until delivered, one cap for all', () => {
  const store = new CaptureStore(1000);
  const page = store.begin('page');
  assert.equal(store.hold('f1', Buffer.alloc(300)).held, true, 'without a capture id: the page capture');
  const download = store.begin('download');
  assert.equal(store.hold('f1', Buffer.alloc(400), download).held, true);
  const save = store.begin('save');
  assert.equal(store.hold('f1', Buffer.alloc(400), save).held, false, 'the cap counts every capture');
  assert.equal(store.freeBytes, 300);
  const nextPage = store.begin('page');
  assert.equal(store.packet(page, ['f1']).reason, 'CAPTURE_GONE');
  assert.equal(store.packet(download, ['f1']).files.length, 1, 'a new page capture leaves the download');
  assert.equal(store.packet(download, ['f1']).reason, 'CAPTURE_GONE', 'a download is released once delivered');
  assert.equal(store.heldBytes, 0);
  assert.notEqual(nextPage, page);
  const firstSave = store.begin('save');
  store.begin('save');
  assert.equal(store.packet(firstSave, ['f1']).reason, 'CAPTURE_GONE');
});

test('snapshot: roles from type and mime, local paths, priority within the cap, nothing cut silently', () => {
  assert.equal(categorizeResponse({ type: 'Stylesheet', mimeType: 'text/css' }), 'stylesheet');
  assert.equal(categorizeResponse({ type: 'Other', mimeType: 'font/woff2', url: 'https://x.de/f.woff2' }), 'font');
  assert.equal(categorizeResponse({ type: 'Fetch', mimeType: 'application/json' }), 'data');
  assert.equal(categorizeResponse({ type: 'Script', mimeType: 'text/javascript' }), 'script');
  assert.equal(categorizeResponse({ type: 'Image', mimeType: 'image/svg+xml' }), 'image');
  const entries = assignLocalPaths([
    { role: 'script', url: 'https://x.de/app.js', size: 300 },
    { role: 'image', url: 'https://x.de/a/logo.svg', size: 200 },
    { role: 'image', url: 'https://cdn.x.de/b/logo.svg', size: 200 },
    { role: 'stylesheet', url: 'https://x.de/site.css?v=2', size: 100 },
    { role: 'font', url: 'https://x.de/font', mimeType: 'font/woff2', size: 400 },
    { role: 'data', url: 'https://x.de/api/menu', mimeType: 'application/json', size: 50, skipped: 'notBuffered' },
    { role: 'screenshot', path: 'screenshot.png', url: 'https://x.de/', size: 500 },
  ]);
  assert.deepEqual(entries.map(entry => entry.path), ['js/app.js', 'img/logo.svg', 'img/logo-2.svg', 'css/site.css', 'fonts/font.woff2', 'data/menu.json', 'screenshot.png']);
  const { stored, skipped, usedBytes } = selectWithinCap(entries, 1000);
  assert.deepEqual(stored.map(entry => entry.path), ['screenshot.png', 'css/site.css', 'img/logo.svg', 'img/logo-2.svg'], 'screenshot, CSS, pictures first');
  assert.equal(usedBytes, 1000);
  assert.deepEqual(skipped.map(entry => [entry.path, entry.skipped]), [['fonts/font.woff2', 'cap'], ['js/app.js', 'cap'], ['data/menu.json', 'notBuffered']]);
  const manifest = buildSnapshotManifest({ page: { url: 'https://x.de/', title: 'X' }, viewport: null, capturedAt: 'now', capBytes: 1000, stored, skipped });
  assert.equal(manifest.files.length + manifest.skipped.length, entries.length, 'every file is named: stored or skipped');
  assert.equal(manifest.skipped[0].skipped, 'cap');
});

test('snapshot: a stored stylesheet points at the stored files by relative path, at everything else absolutely', () => {
  assert.equal(relativePath('css/site.css', 'img/logo.svg'), '../img/logo.svg');
  assert.equal(relativePath('index.html', 'img/logo.svg'), 'img/logo.svg');
  assert.equal(relativePath('css/a.css', 'css/b.css'), 'b.css');
  const stored = new Map([['https://x.de/img/logo.svg', 'img/logo.svg'], ['https://x.de/fonts/a.woff2', 'fonts/a.woff2'], ['https://x.de/css/base.css', 'css/base.css']]);
  const css = '@import "base.css"; .logo{background:url(../img/logo.svg#x)} @font-face{src:url("/fonts/a.woff2")} .hero{background:url(hero.jpg)} .i{background:url(data:image/png;base64,AA)}';
  assert.equal(rewriteCssReferences(css, 'https://x.de/css/site.css', 'css/site.css', stored),
    '@import "base.css"; .logo{background:url(../img/logo.svg#x)} @font-face{src:url("../fonts/a.woff2")} .hero{background:url(https://x.de/css/hero.jpg)} .i{background:url(data:image/png;base64,AA)}');
});

test('asset list: one id per picture across list and snapshot, response-only files, paging by kind; ids reset on navigation', () => {
  const registry = new AssetRegistry().forNavigation(1);
  const snapshotId = registry.idFor(assetKeyOf({ kind: 'image', url: 'https://x.de/hero.jpg' }), { kind: 'image' });
  registry.noteRef('url:https://x.de/hero.jpg', 'e7');
  const responses = new Map([
    ['https://x.de/hero.jpg', { mimeType: 'image/jpeg', type: 'Image', status: 200, size: 2048 }],
    ['https://x.de/site.css', { mimeType: 'text/css', type: 'Stylesheet', status: 200, size: 100 }],
    ['https://x.de/font.woff2', { mimeType: 'font/woff2', type: 'Font', status: 200, size: 900 }],
    ['https://x.de/api/menu', { mimeType: 'application/json', type: 'Fetch', status: 200, size: 50 }],
    ['https://x.de/preise.pdf', { mimeType: 'application/pdf', type: 'Other', status: 200, size: 5000 }],
  ]);
  const list = buildAssetList([
    { kind: 'image', url: 'https://x.de/hero.jpg', srcsets: ['https://x.de/hero-800.jpg 800w, https://x.de/hero-1600.jpg 1600w'], selector: 'html > body > img:nth-child(1)', region: 'main', width: 800, height: 400 },
    { kind: 'background', url: 'https://x.de/hero.jpg', selector: 'html > body > div:nth-child(2)', region: 'main' },
    { kind: 'svg', url: null, selector: 'html > body > svg:nth-child(3)', region: 'header', width: 120, height: 30, bytes: 700 },
    { kind: 'stylesheet', url: 'https://x.de/site.css', selector: 'html > head > link:nth-child(1)' },
  ], responses, registry);
  const hero = list.find(asset => asset.url === 'https://x.de/hero.jpg');
  assert.equal(hero.id, snapshotId, 'the id the snapshot gave');
  assert.equal(hero.ref, 'e7');
  assert.equal(hero.uses, 2, 'the background of the same file is the same asset');
  assert.equal(hero.largestUrl, 'https://x.de/hero-1600.jpg');
  assert.equal(hero.size, 2048);
  assert.deepEqual(list.map(asset => asset.kind), ['image', 'svg', 'stylesheet', 'font', 'document', 'data']);
  assert.ok(list.every(asset => /^a\d+$/.test(asset.id)));
  const first = pageAssetList(list, { limit: 2 });
  assert.equal(first.assets.length, 2);
  assert.equal(first.nextCursor, 2);
  assert.equal(first.counts.font, 1);
  assert.deepEqual(pageAssetList(list, { kinds: ['document', 'data'], limit: 50 }).assets.map(asset => asset.kind), ['document', 'data']);
  assert.equal(registry.forNavigation(2).entry(hero.id), null, 'a new page: ids start again');
});

test('click download: per-download cap, session total, room in the store', () => {
  const base = { maxDownloadBytes: 1000, sessionUsedBytes: 0, sessionMaxBytes: 5000, storeFreeBytes: 3000 };
  assert.deepEqual(decideDownload({ ...base, size: 800 }), { store: true, reason: null });
  assert.equal(decideDownload({ ...base, size: 1001 }).reason, 'TOO_LARGE');
  assert.equal(decideDownload({ ...base, size: 900, sessionUsedBytes: 4500 }).reason, 'SESSION_DOWNLOAD_LIMIT');
  assert.equal(decideDownload({ ...base, size: 900, storeFreeBytes: 100 }).reason, 'CAPTURE_STORE_FULL');
  assert.equal(safeDownloadName('../Preisliste März 2026.pdf'), 'Preisliste-Marz-2026.pdf');
  assert.equal(safeDownloadName(null), 'download');
});

test('requests: open takes acceptClickDownloads and a download cap; the new actions are validated', () => {
  const open = validateSessionRequest('open', { acceptClickDownloads: true, maxDownloadBytes: 1_000_000 });
  assert.equal(open.acceptClickDownloads, true);
  assert.equal(open.maxDownloadBytes, 1_000_000);
  assert.equal(validateSessionRequest('open', {}).acceptClickDownloads, false, 'off by default');
  assert.throws(() => validateSessionRequest('open', { acceptClickDownloads: 'yes' }), /acceptClickDownloads/);
  assert.equal(validateSessionRequest('pageSnapshot', { sessionKey: KEY, maxBytes: 5_000_000 }).maxBytes, 5_000_000);
  assert.throws(() => validateSessionRequest('pageSnapshot', { sessionKey: KEY, maxBytes: 0 }), /maxBytes/);
  assert.deepEqual(validateSessionRequest('assets', { sessionKey: KEY, kinds: ['image', 'svg'] }).kinds, ['image', 'svg']);
  assert.throws(() => validateSessionRequest('assets', { sessionKey: KEY, kinds: ['scripts'] }), /kinds/);
  assert.throws(() => validateSessionRequest('assets', { sessionKey: KEY, limit: 500 }), /limit/);
  const save = validateSessionRequest('saveAssets', { sessionKey: KEY, ids: ['a3', 'a3'], form: 'svg', maxFileBytes: 1000 });
  assert.deepEqual([save.ids, save.form, save.maxFileBytes], [['a3'], 'svg', 1000]);
  assert.throws(() => validateSessionRequest('saveAssets', { sessionKey: KEY, form: 'png' }), /ids or ref/);
  assert.throws(() => validateSessionRequest('saveAssets', { sessionKey: KEY, ids: ['e3'] }), /ids/);
  assert.throws(() => validateSessionRequest('saveAssets', { sessionKey: KEY, ref: 'e3', form: 'jpg' }), /form/);
  assert.equal(validateSessionRequest('logo', { sessionKey: KEY, ref: 'e4', candidate: 2 }).candidate, 2);
  assert.throws(() => validateSessionRequest('logo', { sessionKey: KEY, candidate: 6 }), /candidate/);
  assert.equal(validateSessionRequest('analyse', { sessionKey: KEY, name: 'assets', kinds: ['logo'], maxFileBytes: 52_428_800 }).maxFileBytes, 52_428_800);
});

test('text snapshots name the asset id of a picture', () => {
  const tree = [{ role: 'main', children: [{ role: 'img', name: 'Logo', ref: 'e3' }, { role: 'img', ref: 'e4' }, { role: 'paragraph', text: 'Hallo' }] }];
  assert.deepEqual(pictureRefs(tree), ['e3', 'e4']);
  const view = textView(tree[0], { url: 'https://x.de/', assetIds: new Map([['e3', 'a2'], ['e4', 'a5']]) });
  assert.match(view.text, /!\[Logo\] \[asset=a2\]/);
  assert.match(view.text, /!\[\] \[asset=a5\]/);
  assert.doesNotMatch(textView(tree[0], { url: 'https://x.de/' }).text, /asset=/);
});

// The facts of a page like the one that failed: the first <header> is a hero with an animated `icon-ai.gif`, the logo
// is an empty div in the nav's home link, painted by a stylesheet background (test/fixtures/logo-pictures.mjs serves
// the same page to the integration test).
const HERO_FIRST_FACTS = {
  pageUrl: 'https://x.test/de-de', viewportWidth: 1280,
  elements: [
    { type: 'background', url: 'https://x.test/img/logo/brand-logo-color.svg', path: 'nav > a > div', tag: 'div', width: 210, height: 35, left: 32, top: 20, inHomeLink: true, inNav: true, inFooter: false, anchorTop: 20, ownWords: 'nav-blank-logo-container logo brand-logo-color.svg', nearWords: 'logo anchor', alt: 'Logo' },
    { type: 'img', url: 'https://x.test/img/icon-ai.gif', path: 'header > img', tag: 'img', width: 96, height: 96, left: 600, top: 150, inHomeLink: false, inNav: false, inFooter: false, anchorTop: null, ownWords: 'hero-badge marketing icon-ai.gif', nearWords: 'hero', alt: 'AI' },
    { type: 'img', url: 'https://x.test/img/logo/inv-logo.svg', path: 'footer > img', tag: 'img', width: 160, height: 30, left: 32, top: 3400, inHomeLink: false, inNav: false, inFooter: true, anchorTop: null, ownWords: 'nav-blank-rc-logo inv-logo.svg', nearWords: '', alt: 'Logo' },
  ],
  icons: [{ rel: 'icon', url: 'https://x.test/favicon.png', sizes: '32x32' }, { rel: 'apple-touch-icon', url: 'https://x.test/touch.png', sizes: '180x180' }],
  jsonLdLogo: null, ogLogo: null,
};

test('logo ranking: the home link in the nav wins over a hero icon; footer logo, touch icon and favicon follow; clear decision', () => {
  const ranking = rankLogoCandidates(HERO_FIRST_FACTS);
  assert.deepEqual(ranking.candidates.map(candidate => candidate.source), ['homeLink', 'footer', 'appleTouchIcon', 'favicon']);
  assert.equal(ranking.candidates[0].path, 'nav > a > div');
  assert.equal(ranking.candidates[0].type, 'background');
  assert.ok(!ranking.candidates.some(candidate => /icon-ai\.gif/.test(candidate.url ?? '')), 'the hero icon is no logo place');
  assert.equal(ranking.decision, 'clear');
  assert.ok(ranking.candidates[0].confidence > 0.9);
  assert.deepEqual(ranking.candidates.map(candidate => candidate.candidate), [1, 2, 3, 4]);
});

test('logo ranking: whole words only, penalties are never waived, declared logos are candidates of their own', () => {
  const element = overrides => ({ type: 'img', url: 'https://x.test/a.png', path: 'p', width: 120, height: 40, left: 10, top: 10, inHomeLink: false, inNav: true, inFooter: false, anchorTop: null, ownWords: '', nearWords: '', ...overrides });
  // "marketing" is no logo word: an image in the nav without a home link and without the word is no candidate
  assert.equal(rankLogoCandidates({ elements: [element({ ownWords: 'marketing-banner' })] }).candidates.length, 0);
  assert.equal(rankLogoCandidates({ elements: [element({ ownWords: 'site_logo' })] }).candidates[0].source, 'topLogo');
  // a logo word does not waive the icon and GIF penalties: the declared logo wins
  const ranking = rankLogoCandidates({
    elements: [element({ inHomeLink: true, url: 'https://x.test/icon-logo.gif', ownWords: 'logo icon-logo.gif' })],
    jsonLdLogo: 'https://x.test/brand.svg', ogLogo: 'https://x.test/og-logo.png',
  });
  assert.deepEqual(ranking.candidates.map(candidate => [candidate.source, candidate.declaredAs]), [['declared', 'schema.org'], ['declared', 'og:logo'], ['homeLink', null]]);
  assert.ok(ranking.candidates[2].reasons.includes('generic icon') && ranking.candidates[2].reasons.includes('GIF'));
  assert.equal(ranking.decision, 'unsure', 'two declared logos with the same score: none is clearly ahead');
  // a declared logo that the element shows strengthens the element instead of standing beside it
  const shown = rankLogoCandidates({ elements: [element({ inHomeLink: true, url: 'https://x.test/brand.svg' })], jsonLdLogo: 'https://x.test/brand.svg' });
  assert.equal(shown.candidates.length, 1);
  assert.equal(shown.candidates[0].declaredAs, 'schema.org');
});

test('logo decision: none, unsure when close or weak, clear when far ahead', () => {
  assert.equal(decideLogo([]).decision, 'none');
  assert.equal(decideLogo([{ score: 110 }, { score: 100 }]).decision, 'unsure');
  assert.equal(decideLogo([{ score: 30 }]).decision, 'unsure', 'a favicon alone is no logo to store blindly');
  assert.equal(decideLogo([{ score: 110 }, { score: 60 }]).decision, 'clear');
});

test('logo ranking: header SVG icons (icon-binoculars.svg, icon-search.svg) never rank above the home-link background; icons alone stay unsure', () => {
  const icon = (name, overrides = {}) => ({ type: 'img', url: `https://x.test/img/${name}`, path: `header > a > img.${name}`, width: 24, height: 24, left: 900, top: 20, inHomeLink: false, inNav: true, inFooter: false, anchorTop: 20, ownWords: `icon ${name}`, nearWords: '', ...overrides });
  const logoDiv = { type: 'background', url: 'https://x.test/brand/logo.svg', path: 'nav > a > div', width: 180, height: 32, left: 32, top: 20, inHomeLink: true, inNav: true, inFooter: false, anchorTop: 20, ownWords: 'site-logo logo.svg', nearWords: '' };
  const withLogo = rankLogoCandidates({ elements: [icon('icon-binoculars.svg', { inHomeLink: true }), icon('icon-search.svg', { ownWords: 'icon-search.svg brand' }), logoDiv] });
  assert.equal(withLogo.candidates[0].path, 'nav > a > div');
  assert.equal(withLogo.decision, 'clear');
  assert.ok(withLogo.candidates.slice(1).every(candidate => candidate.reasons.includes('generic icon')));
  const iconsOnly = rankLogoCandidates({ elements: [icon('icon-binoculars.svg', { inHomeLink: true }), icon('icon-search.svg', { ownWords: 'icon-search.svg logo' })] });
  assert.equal(iconsOnly.decision, 'unsure', 'no blind store of an icon');
  assert.ok(iconsOnly.candidates.every(candidate => candidate.confidence <= 0.3), JSON.stringify(iconsOnly.candidates.map(candidate => candidate.confidence)));
});

test('overlay: a covering layer the click made appear is named, one that covered the page before is not', async () => {
  const { findNewOverlay, OVERLAY_COVERED_SHARE } = await import('../lib/session/overlay.mjs');
  const vignette = { kind: 'iframe', tag: 'iframe', id: 'aswift_2' };
  assert.deepEqual(findNewOverlay(null, vignette), vignette, 'an ad interstitial in a full-viewport iframe');
  assert.equal(findNewOverlay(vignette, vignette), null, 'the same layer before and after');
  assert.equal(findNewOverlay(null, null), null, 'nothing covers the page');
  assert.deepEqual(findNewOverlay({ kind: 'layer', tag: 'div', id: 'app' }, { kind: 'layer', tag: 'div', id: 'modal' }), { kind: 'layer', tag: 'div', id: 'modal' });
  assert.equal(findNewOverlay(null, { kind: 'frame', tag: 'x'.repeat(50), id: 'y'.repeat(100) }).id.length, 60, 'page strings are clipped');
  assert.ok(OVERLAY_COVERED_SHARE > 0.5 && OVERLAY_COVERED_SHARE < 1);
});

test('overlay: a navigation reads no overlay (only a click does) and answers', async () => {
  const { BrowserSession } = await import('../lib/session/session.mjs');
  const session = new BrowserSession({ key: '0123456789abcdef.0123456789abcdef0123456789abcdef', callerClass: 'PROD', browser: null, options: {}, log: () => {} });
  session.downloadsOutsideAction = [];
  session.navigateTabOnce = async () => ({ reason: 'OK', url: 'https://example.com/' });
  const answer = await session.navigateTab({ id: 't1', page: null }, 'https://example.com/');
  assert.equal(answer.reason, 'OK', 'navigateTab has no request: reading request.action there failed every navigate');
});
