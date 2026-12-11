// Unit tests of the click download size watch: it is bound to its own download (the GUID Chrome names its file and its
// progress by) and fails closed; over the cap the download is cancelled while it arrives; without the path Playwright
// keeps, or without a downloads directory, it is refused before a byte is kept. `npm test`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { CaptureStore } from '../lib/session/capture-store.mjs';
import { DownloadProgressBook, announcedSizeOf, clickDownloadLogFields, clickDownloadWaitMs, describeUnansweredClickNavigation, downloadCapOf, fileNameOfResponse, guidOfDownload, hasPendingMainFrameNavigation, isAttachmentResponse, isDownloadResponse, isFileResponse, judgeDownloadResponse, looksLikeFileUrl, navigatedFileFetchTimeoutMs, prepareDownloadsDirectory, refuseDownloadBeforeBody, takeDownload, takeNavigatedFile } from '../lib/session/downloads.mjs';
import { validateSessionRequest } from '../lib/session/requests.mjs';
import { refererFor, refererHeader } from '../lib/referer.mjs';

const sleep = milliseconds => new Promise(resolve => setTimeout(resolve, milliseconds));

/**
 * A download as Playwright hands it: `path()` resolves once the file is complete and rejects when it is cancelled.
 *
 * @param {{temporaryPath?: string|null}} options temporaryPath: the private field (null: the library hides it)
 */
const fakeDownload = ({ temporaryPath = null } = {}) => {
  let finish;
  let fail;
  const finished = new Promise((resolve, reject) => { finish = resolve; fail = reject; });
  finished.catch(() => {});
  const download = {
    cancelled: false,
    url: () => 'https://files.example/archiv.bin',
    suggestedFilename: () => 'archiv.bin',
    cancel: async () => {
      download.cancelled = true;
      fail(new Error('canceled'));
    },
    delete: async () => {},
    path: () => finished,
    failure: async () => (download.cancelled ? 'canceled' : null),
    finish: filePath => finish(filePath),
  };
  if (temporaryPath) download._artifact = { _initializer: { absolutePath: temporaryPath } };
  return download;
};

const baseInput = store => ({
  accept: true, maxDownloadBytes: 4096, sessionMaxBytes: 1_000_000, sessionUsedBytes: () => 0,
  classifyUrl: async () => 'PUBLIC', store, waitMs: 5000, pollMs: 20,
});

const temporaryDirectory = () => fs.mkdtempSync(path.join(os.tmpdir(), 'downloads-test-'));

test('size watch without the private field: refused SIZE_UNWATCHABLE, never a guess by time in the downloads directory', async () => {
  const directory = temporaryDirectory();
  try {
    // a fresh file of another download sits in the directory: the old fallback would have claimed it
    fs.writeFileSync(path.join(directory, 'foreign-guid.crdownload'), Buffer.alloc(100));
    const download = fakeDownload();
    let classified = false;
    const result = await takeDownload({ download, ...baseInput(new CaptureStore()), classifyUrl: async () => { classified = true; return 'PUBLIC'; }, downloadsDirectory: directory });
    assert.equal(result.state, 'refused');
    assert.equal(result.reason, 'SIZE_UNWATCHABLE');
    assert.equal(download.cancelled, true);
    assert.equal(classified, false, 'refused before anything else');
  } finally {
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

test('size watch is bound to its own download: a foreign file and a foreign progress of the same address never cancel it', async () => {
  const directory = temporaryDirectory();
  try {
    const book = new DownloadProgressBook();
    const ownPath = path.join(directory, 'own-guid');
    const download = fakeDownload({ temporaryPath: ownPath });
    assert.equal(guidOfDownload(download), 'own-guid');
    // another session's (or tab's) download of the same address, begun later, grows over the cap
    book.begin({ guid: 'own-guid', url: download.url() });
    book.begin({ guid: 'foreign-guid', url: download.url() });
    const store = new CaptureStore();
    const taking = takeDownload({ download, ...baseInput(store), downloadsDirectory: directory, progress: book.watch(guidOfDownload(download)) });
    fs.writeFileSync(path.join(directory, 'foreign-guid.crdownload'), Buffer.alloc(9000));
    book.update({ guid: 'foreign-guid', totalBytes: 104_857_600, receivedBytes: 9000, state: 'inProgress' });
    fs.writeFileSync(ownPath, Buffer.alloc(3000, 1));
    book.update({ guid: 'own-guid', totalBytes: 3000, receivedBytes: 3000, state: 'completed' });
    await sleep(60);
    assert.equal(download.cancelled, false, 'the foreign download never cancels this one');
    download.finish(ownPath);
    const result = await taking;
    assert.equal(result.state, 'stored', JSON.stringify(result));
    assert.equal(result.size, 3000);
    assert.deepEqual(result.transfer, { totalBytes: 3000, receivedBytes: 3000 });
    assert.equal(book.entries.has('foreign-guid'), true, 'the foreign entry is left to its own watch');
  } finally {
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

test('size watch with the private field: the named file is watched', async () => {
  const directory = temporaryDirectory();
  try {
    const temporaryPath = path.join(directory, 'named-guid');
    const download = fakeDownload({ temporaryPath });
    const taking = takeDownload({ download, ...baseInput(new CaptureStore()), downloadsDirectory: directory });
    fs.writeFileSync(temporaryPath, Buffer.alloc(9000));
    const result = await taking;
    assert.equal(result.reason, 'TOO_LARGE');
    assert.equal(download.cancelled, true);
  } finally {
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

test('fail closed: without a downloads directory a download is refused before anything is kept, even with the private field', async () => {
  const download = fakeDownload({ temporaryPath: path.join(os.tmpdir(), 'nowhere-guid') });
  let classified = false;
  const result = await takeDownload({ download, ...baseInput(new CaptureStore()), classifyUrl: async () => { classified = true; return 'PUBLIC'; }, downloadsDirectory: null });
  assert.equal(result.state, 'refused');
  assert.equal(result.reason, 'SIZE_UNWATCHABLE');
  assert.match(result.message, /cannot watch the size/);
  assert.equal(download.cancelled, true);
  assert.equal(classified, false);
});

test('downloads directory: a configured one is made private, an unusable one is null with its reason', () => {
  const parent = temporaryDirectory();
  try {
    const configured = prepareDownloadsDirectory({ RENDER_DOWNLOADS_DIR: path.join(parent, 'downloads') });
    assert.equal(configured.directory, path.join(parent, 'downloads'));
    assert.equal(fs.statSync(configured.directory).mode & 0o777, 0o700);
    fs.writeFileSync(path.join(parent, 'a-file'), 'x');
    const unusable = prepareDownloadsDirectory({ RENDER_DOWNLOADS_DIR: path.join(parent, 'a-file') });
    assert.equal(unusable.directory, null);
    assert.match(unusable.reason, /downloads directory|not a directory/);
    const fresh = prepareDownloadsDirectory({});
    assert.match(path.basename(fresh.directory), /^renderer-downloads-/);
    fs.rmSync(fresh.directory, { recursive: true, force: true });
  } finally {
    fs.rmSync(parent, { recursive: true, force: true });
  }
});

// ---- a click with expectDownload: the wait, file responses, the file a navigation answered

test('click download wait: the configured time, capped by the act deadline less the reserve', () => {
  assert.equal(clickDownloadWaitMs({ configuredMs: 15_000, actionStartedAt: 0, actionDeadlineMs: 45_000, now: 2000 }), 15_000);
  assert.equal(clickDownloadWaitMs({ configuredMs: 15_000, actionStartedAt: 0, actionDeadlineMs: 45_000, now: 25_000 }), 10_000);
  assert.equal(clickDownloadWaitMs({ configuredMs: 15_000, actionStartedAt: 0, actionDeadlineMs: 45_000, now: 40_000 }), 0);
});

test('file responses: an attachment or a successful answer that is no HTML; a page or an error is none', () => {
  assert.equal(isFileResponse({ status: 200, contentType: 'application/pdf' }), true);
  assert.equal(isFileResponse({ status: 200, contentType: 'text/html; charset=utf-8', disposition: 'attachment; filename="a.html"' }), true);
  assert.equal(isFileResponse({ status: 200, contentType: 'text/html; charset=utf-8' }), false);
  assert.equal(isFileResponse({ status: 200, contentType: 'application/xhtml+xml' }), false);
  assert.equal(isFileResponse({ status: 404, contentType: 'application/pdf' }), false);
  assert.equal(isFileResponse({ status: 200, contentType: null }), false);
  assert.equal(isAttachmentResponse({ disposition: 'inline; filename="a.pdf"' }), false);
  assert.equal(looksLikeFileUrl('https://example.com/wp-content/uploads/2026/price%20list.PDF'), true);
  assert.equal(looksLikeFileUrl('https://example.com/download/?id=4'), false);
  assert.equal(looksLikeFileUrl('javascript:void(0).pdf'), false);
  assert.equal(fileNameOfResponse('https://example.com/a/b/price.pdf', null), 'price.pdf');
  assert.equal(fileNameOfResponse('https://example.com/get', 'attachment; filename="report.pdf"'), 'report.pdf');
  assert.equal(fileNameOfResponse('https://example.com/get', "attachment; filename*=UTF-8''Preis%C3%BCbersicht.pdf"), 'Preisübersicht.pdf');
});

test('the file a navigation answered: by the guarded fetch with the cap, fail closed', async () => {
  const pdf = Buffer.from('%PDF-1.4 fixture');
  const base = { url: 'https://files.example/price.pdf', accept: true, maxDownloadBytes: 1000, sessionMaxBytes: 5000, sessionUsedBytes: () => 0 };
  const fetched = [];
  const fetchFile = async (url, maxBytes) => { fetched.push(maxBytes); return { reason: 'OK', body: pdf }; };

  const stored = await takeNavigatedFile({ ...base, store: new CaptureStore(10_000), fetchFile });
  assert.equal(stored.state, 'stored');
  assert.equal(stored.suggestedFilename, 'price.pdf');
  assert.equal(stored.via, 'navigation');
  assert.equal(stored.size, pdf.length);
  assert.deepEqual(fetched, [1000], 'the fetch carries the cap');

  const tooLarge = await takeNavigatedFile({ ...base, store: new CaptureStore(10_000), fetchFile: async () => ({ reason: 'TOO_LARGE' }) });
  assert.equal(tooLarge.reason, 'TOO_LARGE');
  const sessionFull = await takeNavigatedFile({ ...base, sessionUsedBytes: () => 4500, store: new CaptureStore(10_000), fetchFile: async () => ({ reason: 'TOO_LARGE' }) });
  assert.equal(sessionFull.reason, 'SESSION_DOWNLOAD_LIMIT');
  const blocked = await takeNavigatedFile({ ...base, store: new CaptureStore(10_000), fetchFile: async () => ({ reason: 'BLOCKED' }) });
  assert.equal(blocked.reason, 'BLOCKED');
  const tlsCause = { phase: 'tls', code: 'CERT_HAS_EXPIRED', family: 'IPv4', address: '93.184.215.14' };
  const tlsInvalid = await takeNavigatedFile({ ...base, store: new CaptureStore(10_000), fetchFile: async () => ({ reason: 'TLS_INVALID', cause: tlsCause }) });
  assert.equal(tlsInvalid.reason, 'TLS_INVALID', 'a broken certificate is its own refusal, never FAILED');
  assert.match(tlsInvalid.message, /TLS certificate is not valid/);
  assert.deepEqual(tlsInvalid.cause, tlsCause);
  const httpError = await takeNavigatedFile({ ...base, store: new CaptureStore(10_000), fetchFile: async () => ({ reason: 'HTTP_ERROR' }) });
  assert.equal(httpError.reason, 'FAILED');
  const cause = { phase: 'connect', code: 'ENETUNREACH', family: 'IPv6', address: '2001:db8::1' };
  const failed = await takeNavigatedFile({ ...base, store: new CaptureStore(10_000), fetchFile: async () => ({ reason: 'FETCH_FAILED', cause }) });
  assert.equal(failed.reason, 'FAILED');
  assert.equal(failed.detail, 'FETCH_FAILED');
  assert.deepEqual(failed.cause, cause);
  assert.equal(failed.message, 'the renderer could not fetch the file the click opened (connect ENETUNREACH IPv6 [2001:db8::1])', 'the cause reaches the caller');
  const off = await takeNavigatedFile({ ...base, accept: false, store: new CaptureStore(10_000), fetchFile });
  assert.equal(off.reason, 'CLICK_DOWNLOADS_OFF');
  assert.deepEqual(fetched, [1000], 'off: nothing fetched');
});

const SESSION_KEY = `0123456789abcdef.${'a'.repeat(32)}`;

test('act requests: expectDownload only with a click', () => {
  assert.equal(validateSessionRequest('act', { sessionKey: SESSION_KEY, action: 'click', ref: 'e3', expectDownload: true }).expectDownload, true);
  assert.equal(validateSessionRequest('act', { sessionKey: SESSION_KEY, action: 'click', ref: 'e3' }).expectDownload, false);
  assert.throws(() => validateSessionRequest('act', { sessionKey: SESSION_KEY, action: 'press', key: 'Enter', expectDownload: true }), /expectDownload only goes with a click/);
});

test('file responses in a frame: a picture, text, a script, JSON or XML is a part of the page, not the download', () => {
  assert.equal(isFileResponse({ status: 200, contentType: 'image/gif', mainFrame: false }), false, 'a tracking pixel in a frame');
  assert.equal(isFileResponse({ status: 200, contentType: 'text/plain; charset=utf-8', mainFrame: false }), false);
  assert.equal(isFileResponse({ status: 200, contentType: 'application/json', mainFrame: false }), false);
  assert.equal(isFileResponse({ status: 200, contentType: 'image/svg+xml', mainFrame: false }), false);
  assert.equal(isFileResponse({ status: 200, contentType: 'application/ld+json', mainFrame: false }), false);
  assert.equal(isFileResponse({ status: 200, contentType: 'application/pdf', mainFrame: false }), true, 'a PDF in a frame is the file');
  assert.equal(isFileResponse({ status: 200, contentType: 'application/zip', mainFrame: false }), true);
  assert.equal(isFileResponse({ status: 200, contentType: 'image/png', disposition: 'attachment; filename="a.png"', mainFrame: false }), true, 'an attachment always');
  assert.equal(isFileResponse({ status: 200, contentType: 'image/png', mainFrame: true }), true, 'the main frame: any non-HTML answer');
});

test('the fetch of a navigation\'s file ends before the act deadline', () => {
  assert.equal(navigatedFileFetchTimeoutMs({ actionStartedAt: 0, actionDeadlineMs: 45_000, now: 5000, downloadWaitMs: 30_000 }), 30_000);
  assert.equal(navigatedFileFetchTimeoutMs({ actionStartedAt: 0, actionDeadlineMs: 45_000, now: 25_000, downloadWaitMs: 30_000 }), 15_000);
  assert.equal(navigatedFileFetchTimeoutMs({ actionStartedAt: 0, actionDeadlineMs: 45_000, now: 44_000, downloadWaitMs: 30_000 }), 1000);
});

test('the Referer of a fetched file is what Chrome sends: the page without fragment on its own origin, the origin elsewhere, none on a downgrade', () => {
  const page = 'https://www.example.com/downloads/list?year=2026#google_vignette';
  assert.equal(refererFor(page, 'https://www.example.com/files/report.pdf'), 'https://www.example.com/downloads/list?year=2026');
  assert.equal(refererFor(page, 'https://cdn.example.net/report.pdf'), 'https://www.example.com/');
  assert.equal(refererFor(page, 'http://www.example.com/files/report.pdf'), null, 'https page, http file: no Referer');
  assert.equal(refererFor('http://www.example.com/a', 'https://cdn.example.net/b.pdf'), 'http://www.example.com/');
  assert.equal(refererFor('https://user:secret@www.example.com/a#x', 'https://www.example.com/b.pdf'), 'https://www.example.com/a', 'never credentials of the page address');
  assert.equal(refererFor('about:blank', 'https://www.example.com/b.pdf'), null);
  assert.equal(refererFor(null, 'https://www.example.com/b.pdf'), null);
  assert.equal(refererFor('chrome-extension://abc/index.html', 'https://www.example.com/b.pdf'), null);
  assert.deepEqual(refererHeader('about:blank', 'https://www.example.com/b.pdf'), {});
  assert.deepEqual(refererHeader(page, 'https://cdn.example.net/b.pdf'), { Referer: 'https://www.example.com/' });
});

test('a click whose download never began names the address that did not answer, else the one whose request failed', () => {
  assert.equal(hasPendingMainFrameNavigation([{ url: 'https://ads.example.net/frame', mainFrame: false, state: 'pending' }]), false, 'a frame of the page does not hold the wait');
  assert.equal(hasPendingMainFrameNavigation([{ url: 'https://files.example.net/big.bin', mainFrame: true, state: 'pending' }]), true);
  assert.deepEqual(describeUnansweredClickNavigation([]), {});
  assert.deepEqual(describeUnansweredClickNavigation([
    { url: 'https://files.example.net/big.bin', mainFrame: true, state: 'pending' },
    { url: 'https://ads.example.net/frame', mainFrame: false, state: 'pending' },
  ]), { pendingUrl: 'https://files.example.net/big.bin' });
  assert.deepEqual(describeUnansweredClickNavigation([
    { url: 'https://files.example.net/big.bin', mainFrame: true, state: 'failed', failure: 'net::ERR_ABORTED' },
  ]), { failedUrl: 'https://files.example.net/big.bin', failure: 'net::ERR_ABORTED' });
  assert.deepEqual(describeUnansweredClickNavigation([
    { url: 'https://files.example.net/page', mainFrame: true, state: 'failed', failure: 'net::ERR_BLOCKED_BY_CLIENT' },
    { url: 'https://files.example.net/page', mainFrame: true, state: 'answered' },
  ]), {}, 'the guarded repeat of a popup\'s first request replaced it');
});

test('headers: a download announced over the cap is refused before its body; no size, a shown type or a redirect goes on', () => {
  const headers = (fields) => Object.entries(fields).map(([name, value]) => ({ name, value }));
  const over = judgeDownloadResponse({ status: 200, headers: headers({ 'Content-Type': 'application/octet-stream', 'Content-Length': '104857600' }), cap: 4096 });
  assert.deepEqual(over, { refuse: true, totalBytes: 104_857_600, disposition: null });
  assert.equal(judgeDownloadResponse({ status: 200, headers: headers({ 'Content-Type': 'application/octet-stream', 'Content-Length': '4096' }), cap: 4096 }).refuse, false, 'at the cap');
  assert.equal(judgeDownloadResponse({ status: 200, headers: headers({ 'Content-Type': 'application/octet-stream' }), cap: 4096 }).refuse, false, 'no size: the watch takes it');
  assert.equal(judgeDownloadResponse({ status: 200, headers: headers({ 'Content-Type': 'text/html', 'Content-Length': '9000000' }), cap: 4096 }).refuse, false, 'a page');
  assert.equal(judgeDownloadResponse({ status: 200, headers: headers({ 'Content-Type': 'application/pdf', 'Content-Length': '9000000' }), cap: 4096 }).refuse, false, 'a PDF the viewer shows');
  assert.equal(judgeDownloadResponse({ status: 200, headers: headers({ 'Content-Type': 'application/pdf', 'Content-Disposition': 'attachment; filename="a.pdf"', 'Content-Length': '9000000' }), cap: 4096 }).refuse, true, 'an attached PDF');
  assert.equal(judgeDownloadResponse({ status: 302, headers: headers({ 'Content-Type': 'application/zip', 'Content-Length': '9000000' }), cap: 4096 }).refuse, false, 'a redirect');
  assert.equal(announcedSizeOf({ 'content-range': 'bytes 0-99/5000' }), 5000);
  assert.equal(announcedSizeOf({}), null);
  assert.equal(isDownloadResponse({ status: 200, contentType: 'application/zip' }), true);
  assert.equal(isDownloadResponse({ status: 200, contentType: 'image/png' }), false);
  assert.deepEqual(downloadCapOf({ maxDownloadBytes: 4096, sessionMaxBytes: 10_000, sessionUsedBytes: 0 }), { cap: 4096, reason: 'TOO_LARGE' });
  assert.deepEqual(downloadCapOf({ maxDownloadBytes: 4096, sessionMaxBytes: 10_000, sessionUsedBytes: 8000 }), { cap: 2000, reason: 'SESSION_DOWNLOAD_LIMIT' });
  const refusal = refuseDownloadBeforeBody({ url: 'https://files.example/gross.bin?token=x', reason: 'TOO_LARGE', totalBytes: 104_857_600 });
  assert.equal(refusal.state, 'refused');
  assert.equal(refusal.suggestedFilename, 'gross.bin');
  assert.deepEqual(refusal.transfer, { totalBytes: 104_857_600, receivedBytes: 0 });
});

test('size watch: a size Chrome announces over the cap cancels the download at once, before a byte is on disk', async () => {
  const directory = temporaryDirectory();
  try {
    const book = new DownloadProgressBook();
    const download = fakeDownload({ temporaryPath: path.join(directory, 'announced-guid') });
    const taking = takeDownload({ download, ...baseInput(new CaptureStore()), downloadsDirectory: directory, pollMs: 10_000, progress: book.watch(guidOfDownload(download)) });
    book.begin({ guid: 'announced-guid', url: download.url() });
    book.update({ guid: 'announced-guid', totalBytes: 104_857_600, receivedBytes: 0, state: 'inProgress' });
    const result = await taking;
    assert.equal(result.reason, 'TOO_LARGE');
    assert.equal(result.size, 104_857_600);
    assert.equal(download.cancelled, true);
    assert.deepEqual(result.transfer, { totalBytes: 104_857_600, receivedBytes: 0 });
    assert.equal(book.entries.size, 0, 'released');
  } finally {
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

test('size watch: a progress event over the cap cancels without waiting for the next look at the disk', async () => {
  const book = new DownloadProgressBook();
  const download = fakeDownload({ temporaryPath: path.join(os.tmpdir(), 'never-written-guid') });
  book.begin({ guid: 'never-written-guid', url: download.url() });
  const taking = takeDownload({ download, ...baseInput(new CaptureStore()), downloadsDirectory: os.tmpdir(), pollMs: 10_000, progress: book.watch(guidOfDownload(download)) });
  await sleep(20);
  assert.equal(download.cancelled, false, 'no size yet');
  book.update({ guid: 'never-written-guid', totalBytes: 0, receivedBytes: 5000, state: 'inProgress' });
  const result = await taking;
  assert.equal(result.reason, 'TOO_LARGE');
  assert.deepEqual(result.transfer, { totalBytes: null, receivedBytes: 5000 });
});

test('log line: host only, sizes, outcome and duration of every click download', () => {
  const url = 'https://files.example:8443/private/gross.bin?token=geheim#teil';
  const tooLarge = clickDownloadLogFields({ url, result: { state: 'refused', reason: 'TOO_LARGE', via: 'headers', transfer: { totalBytes: 104_857_600, receivedBytes: 0 } }, durationMs: 12.4 });
  assert.deepEqual(tooLarge, { host: 'files.example', totalBytes: 104_857_600, receivedBytes: 0, outcome: 'TOO_LARGE', via: 'headers', durationMs: 12 });
  assert.ok(!JSON.stringify(tooLarge).includes('geheim') && !JSON.stringify(tooLarge).includes('private'), 'no path, no query');
  assert.deepEqual(clickDownloadLogFields({ url, result: { state: 'stored', size: 3000, transfer: { totalBytes: 3000, receivedBytes: 3000 } }, durationMs: 80 }),
    { host: 'files.example', totalBytes: 3000, receivedBytes: 3000, outcome: 'STORED', durationMs: 80 });
  assert.equal(clickDownloadLogFields({ url, result: { state: 'refused', reason: 'TIMEOUT' }, durationMs: 1 }).outcome, 'CANCELLED');
  assert.equal(clickDownloadLogFields({ url, result: { state: 'refused', reason: 'TIMEOUT' }, durationMs: 1 }).reason, 'TIMEOUT');
  assert.equal(clickDownloadLogFields({ url, result: { state: 'refused', reason: 'SESSION_DOWNLOAD_LIMIT' }, durationMs: 1 }).outcome, 'CANCELLED');
  assert.equal(clickDownloadLogFields({ url, result: { state: 'refused', reason: 'FAILED' }, durationMs: 1 }).outcome, 'FAILED');
  assert.equal(clickDownloadLogFields({ url, result: { state: 'refused', reason: 'SIZE_UNWATCHABLE' }, durationMs: 1 }).outcome, 'SIZE_UNWATCHABLE');
  const noTransfer = clickDownloadLogFields({ url: 'not a url', result: { state: 'refused', reason: 'FAILED' }, durationMs: 1 });
  assert.equal(noTransfer.host, null);
  assert.equal(noTransfer.totalBytes, null);
  assert.equal(noTransfer.receivedBytes, null);
});
