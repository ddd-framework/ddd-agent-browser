// Click downloads of a session. Off by default (`acceptClickDownloads` of `open`): the browser context then denies
// every download, and the click's answer says so (`downloads[{state: "refused", reason: "CLICK_DOWNLOADS_OFF"}]`)
// instead of a silent cancel. On: the file goes to a temporary file of the browser, is watched against the byte cap
// per download while it arrives, checked against the address guard on its final URL, then read into the session's
// capture store (one capture of kind `download`) and the temporary file deleted. The click's answer names the stored
// file; the caller takes its bytes with `files`. Never opened, never executed.
import fs from 'node:fs';
import { SETTINGS } from '../settings.mjs';

/** How long a click waits for its download to finish before the download is cancelled. */
export const DOWNLOAD_WAIT_MS = SETTINGS.downloadWaitMs;
const POLL_MS = 200;

/**
 * Whether a finished download may be stored.
 *
 * @param {{size: number, maxDownloadBytes: number, sessionUsedBytes: number, sessionMaxBytes: number, storeFreeBytes: number}} input
 * @returns {{store: boolean, reason: string|null}} reason: TOO_LARGE, SESSION_DOWNLOAD_LIMIT, CAPTURE_STORE_FULL
 */
export const decideDownload = ({ size, maxDownloadBytes, sessionUsedBytes, sessionMaxBytes, storeFreeBytes }) => {
  if (size > maxDownloadBytes) return { store: false, reason: 'TOO_LARGE' };
  if (sessionUsedBytes + size > sessionMaxBytes) return { store: false, reason: 'SESSION_DOWNLOAD_LIMIT' };
  if (size > storeFreeBytes) return { store: false, reason: 'CAPTURE_STORE_FULL' };
  return { store: true, reason: null };
};

/** The sentence a refusal carries (the caller passes it on to the model). */
export const DOWNLOAD_REFUSAL_MESSAGES = {
  CLICK_DOWNLOADS_OFF: 'click downloads are off for this session (the host has not switched them on): the file was not downloaded',
  BLOCKED: 'the download address is not public: refused',
  UNRESOLVABLE: 'the download address does not resolve',
  TOO_LARGE: 'the file is larger than the cap per download',
  SESSION_DOWNLOAD_LIMIT: 'this session has downloaded as much as it may',
  CAPTURE_STORE_FULL: 'the session holds too many bytes: take earlier files first',
  TIMEOUT: `the download did not finish within ${DOWNLOAD_WAIT_MS / 1000} s and was cancelled`,
  FAILED: 'the download failed in the browser',
};

/**
 * A file name safe for every file system: letters, digits, `.`, `_`, `-` (the caller sanitises again).
 *
 * @param {string|null} name
 * @returns {string}
 */
export const safeDownloadName = name => String(name ?? '').replace(/ß/g, 'ss').normalize('NFKD').replace(/[\u0300-\u036f]/g, '')
  .replace(/[^\w.-]+/g, '-').replace(/^[-.]+/, '').slice(0, 120) || 'download';

/**
 * The temporary file of a download as Playwright names it (download path + id); null when the library hides it.
 *
 * @param {import('playwright-core').Download} download
 * @returns {string|null}
 */
const temporaryPathOf = download => download?._artifact?._initializer?.absolutePath ?? null;

const sizeOnDisk = path => {
  let largest = 0;
  for (const candidate of [path, `${path}.crdownload`]) {
    try {
      largest = Math.max(largest, fs.statSync(candidate).size);
    } catch {
      // not there (yet)
    }
  }
  return largest;
};

/**
 * Takes one download of a tab.
 *
 * @param {{download: import('playwright-core').Download, accept: boolean, maxDownloadBytes: number,
 *   sessionMaxBytes: number, sessionUsedBytes: () => number, classifyUrl: (url: string) => Promise<string>,
 *   store: import('./capture-store.mjs').CaptureStore, waitMs?: number}} input
 * @returns {Promise<object>} `{state: "stored", captureId, fileId, name, size, sha256, url, suggestedFilename}` or
 *   `{state: "refused", reason, message, url, suggestedFilename, size?}`
 */
export const takeDownload = async ({ download, accept, maxDownloadBytes, sessionMaxBytes, sessionUsedBytes, classifyUrl, store, waitMs = DOWNLOAD_WAIT_MS }) => {
  const url = download.url();
  const suggestedFilename = String(download.suggestedFilename() ?? '').slice(0, 200) || null;
  const refuse = (reason, extra = {}) => {
    download.cancel().catch(() => {});
    download.delete().catch(() => {});
    return { state: 'refused', reason, message: DOWNLOAD_REFUSAL_MESSAGES[reason] ?? reason, url, suggestedFilename, ...extra };
  };
  if (!accept) return refuse('CLICK_DOWNLOADS_OFF');
  const verdict = await classifyUrl(url);
  if (verdict === 'BLOCKED' || verdict === 'LOCAL') return refuse('BLOCKED');
  if (verdict === 'UNRESOLVABLE') return refuse('UNRESOLVABLE');
  const temporaryPath = temporaryPathOf(download);
  const cap = Math.min(maxDownloadBytes, Math.max(0, sessionMaxBytes - sessionUsedBytes()));
  // watch the file while it arrives: over the cap it is cancelled at once
  let overCap = false;
  let timer = null;
  const watcher = temporaryPath ? setInterval(() => {
    if (sizeOnDisk(temporaryPath) > cap) {
      overCap = true;
      download.cancel().catch(() => {});
    }
  }, POLL_MS) : null;
  try {
    const finished = await Promise.race([
      download.path().then(path => ({ path })).catch(error => ({ error: String(error?.message ?? error) })),
      new Promise(resolve => { timer = setTimeout(() => resolve({ timeout: true }), waitMs); }),
    ]);
    if (overCap) return refuse(maxDownloadBytes <= cap ? 'TOO_LARGE' : 'SESSION_DOWNLOAD_LIMIT');
    if (finished.timeout) return refuse('TIMEOUT');
    if (!finished.path) return refuse('FAILED', { detail: finished.error ?? (await download.failure().catch(() => null)) });
    const size = fs.statSync(finished.path).size;
    const decision = decideDownload({ size, maxDownloadBytes, sessionUsedBytes: sessionUsedBytes(), sessionMaxBytes, storeFreeBytes: store.freeBytes });
    if (!decision.store) return refuse(decision.reason, { size });
    const bytes = fs.readFileSync(finished.path);
    const captureId = store.begin('download');
    const held = store.hold('f1', bytes, captureId);
    download.delete().catch(() => {});
    if (!held.held) {
      store.dropCapture(captureId);
      return refuse('CAPTURE_STORE_FULL', { size });
    }
    return { state: 'stored', captureId, fileId: 'f1', name: safeDownloadName(suggestedFilename), size: held.size, sha256: held.sha256, url, suggestedFilename };
  } finally {
    if (watcher) clearInterval(watcher);
    clearTimeout(timer);
  }
};
