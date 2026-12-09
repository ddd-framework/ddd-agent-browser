// Click downloads of a session. Off by default (`acceptClickDownloads` of `open`): the browser context then denies
// every download, and the click's answer says so (`downloads[{state: "refused", reason: "CLICK_DOWNLOADS_OFF"}]`)
// instead of a silent cancel. On: the file goes to a temporary file of the browser in the renderer's own downloads
// directory, is watched against the byte cap per download while it arrives (cancelled once it is over), checked
// against the address guard on its final URL, then read into the session's capture store (one capture of kind
// `download`) and the temporary file deleted. The click's answer names the stored file; the caller takes its bytes
// with `files`. Never opened, never executed.
//
// The size watch fails closed: the file being written is found by the path Playwright keeps (a private field) or,
// without it, in the downloads directory Chrome writes to (a file that appeared after the download began and that no
// other download claimed). Without either a download is refused (SIZE_UNWATCHABLE) before a byte is kept, and
// /healthz leaves `clickDownloads` out of its features when the directory is missing. Never an unbounded write.
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { formatCause } from '../fetch.mjs';
import { SETTINGS } from '../settings.mjs';

/**
 * The renderer's own downloads directory (Chrome's `downloadsPath`): `RENDER_DOWNLOADS_DIR`, else a fresh private
 * directory below the temp directory; null when it cannot be made or written (click downloads are then refused).
 *
 * @param {Record<string, string|undefined>} env
 * @returns {{directory: string|null, reason: string|null}}
 */
export const prepareDownloadsDirectory = (env = process.env) => {
  try {
    const configured = String(env.RENDER_DOWNLOADS_DIR ?? '').trim();
    let directory;
    if (configured !== '') {
      directory = path.resolve(configured);
      fs.mkdirSync(directory, { recursive: true, mode: 0o700 });
    } else {
      directory = fs.mkdtempSync(path.join(os.tmpdir(), 'renderer-downloads-'));
    }
    if (!fs.statSync(directory).isDirectory()) return { directory: null, reason: `${directory} is not a directory` };
    fs.accessSync(directory, fs.constants.R_OK | fs.constants.W_OK);
    return { directory, reason: null };
  } catch (error) {
    return { directory: null, reason: `no downloads directory: ${String(error?.message ?? error).split('\n')[0]}` };
  }
};

/** The downloads directory of this process (Chrome is launched with it) and, when missing, why. */
export const DOWNLOADS = prepareDownloadsDirectory();

/** How long a click waits for its download to finish before the download is cancelled. */
export const DOWNLOAD_WAIT_MS = SETTINGS.downloadWaitMs;
const POLL_MS = 200;

/**
 * How long a click with `expectDownload` waits for a download to START (`RENDER_CLICK_DOWNLOAD_WAIT_MS`, 15,000): a
 * waiting page ("Downloading…, please wait") whose script starts the real download seconds later. Capped by the act
 * deadline less CLICK_DOWNLOAD_RESERVE_MS (the snapshot and the download's own transfer still need time).
 */
export const CLICK_DOWNLOAD_WAIT_MS = SETTINGS.clickDownloadWaitMs;
/** What a click download wait leaves of the act deadline for the rest of the answer */
export const CLICK_DOWNLOAD_RESERVE_MS = 10_000;
/** How often the wait looks for a download or a file response */
export const CLICK_DOWNLOAD_POLL_MS = 250;

/**
 * The milliseconds a click may still wait for its download to start.
 *
 * @param {{configuredMs: number, actionStartedAt: number, actionDeadlineMs: number, now: number, reserveMs?: number}} input
 * @returns {number}
 */
export const clickDownloadWaitMs = ({ configuredMs, actionStartedAt, actionDeadlineMs, now, reserveMs = CLICK_DOWNLOAD_RESERVE_MS }) =>
  Math.max(0, Math.min(configuredMs, actionStartedAt + actionDeadlineMs - reserveMs - now));

/** The extensions of addresses that name a file (documents, archives, office files, media) */
export const FILE_URL_PATTERN = /\.(pdf|zip|rar|7z|gz|tgz|tar|docx?|xlsx?|pptx?|odt|ods|odp|rtf|csv|epub|mp3|mp4|m4a|m4v|mov|webm|wav|ogg|avi|mkv|exe|dmg|msi|apk|iso)$/i;

/**
 * Whether an http(s) address names a file by its path (`/wp-content/uploads/price.pdf`).
 *
 * @param {string} url
 * @returns {boolean}
 */
export const looksLikeFileUrl = url => {
  try {
    const parsed = new URL(url);
    return (parsed.protocol === 'http:' || parsed.protocol === 'https:') && FILE_URL_PATTERN.test(decodeURIComponent(parsed.pathname));
  } catch {
    return false;
  }
};

/**
 * The types a frame loads as part of a page, never as the file of a download: pictures (a tracking pixel), plain text,
 * scripts, styles, JSON and XML. An ad-laden waiting page loads such frames while the real download is still to come.
 */
export const FRAME_PAGE_PART_TYPE_PATTERN = /^(image\/|text\/(plain|css|javascript|xml)$|application\/(json|javascript|x-javascript|ecmascript|xml)$|[a-z0-9.+-]+\/[a-z0-9.+-]*\+(json|xml)$)/;

/**
 * Whether the response of a navigation (main frame or a frame) is a file and no page: `Content-Disposition:
 * attachment`, or a successful answer whose type is no HTML (a PDF Chrome shows in its viewer instead of downloading).
 * In a frame other than the main frame a type of FRAME_PAGE_PART_TYPE_PATTERN (a picture, text, a script, JSON, XML)
 * counts only as an attachment.
 *
 * @param {{status: number, contentType?: string|null, disposition?: string|null, mainFrame?: boolean}} response
 * @returns {boolean}
 */
export const isFileResponse = ({ status, contentType, disposition, mainFrame = true }) => {
  if (!(status >= 200 && status < 300)) return false;
  if (isAttachmentResponse({ disposition })) return true;
  const type = String(contentType ?? '').split(';')[0].trim().toLowerCase();
  if (type === '' || type === 'text/html' || type === 'application/xhtml+xml') return false;
  return mainFrame !== false || !FRAME_PAGE_PART_TYPE_PATTERN.test(type);
};

/**
 * Whether a main-frame navigation the click started (its tab or a popup) still waits for its answer: a slow server, or
 * one that builds the file before it sends a byte. The wait for the download then goes on up to the act deadline.
 *
 * @param {{url: string, mainFrame: boolean, state: string}[]} navigationRequests state: pending, answered, failed
 * @returns {boolean}
 */
export const hasPendingMainFrameNavigation = navigationRequests => navigationRequests.some(entry => entry.mainFrame && entry.state === 'pending');

/**
 * What a click with `expectDownload` that started no download can say about its navigation: the address that has not
 * answered (`pendingUrl`), else the address whose request failed (`failedUrl`, with Chrome's `failure` text such as
 * `net::ERR_ABORTED`), else nothing. A failed request that a later request of the same address replaced (the guarded
 * repeat of a popup's first request) does not count.
 *
 * @param {{url: string, mainFrame: boolean, state: string, failure?: string|null}[]} navigationRequests
 * @returns {{pendingUrl?: string, failedUrl?: string, failure?: string|null}}
 */
export const describeUnansweredClickNavigation = navigationRequests => {
  const pending = navigationRequests.find(entry => entry.mainFrame && entry.state === 'pending');
  if (pending) return { pendingUrl: pending.url };
  const failed = [...navigationRequests].reverse().find(entry => entry.mainFrame && entry.state === 'failed'
    && !navigationRequests.some(other => other !== entry && other.url === entry.url && other.state !== 'failed'));
  return failed ? { failedUrl: failed.url, failure: failed.failure ?? null } : {};
};

/** What the fetch of a navigation's file leaves of the act deadline for the snapshot and the answer */
export const NAVIGATED_FILE_RESERVE_MS = 5000;

/**
 * How long the guarded fetch of a navigation's file may take: DOWNLOAD_WAIT_MS, capped by what is left of the act
 * deadline less the reserve for the answer (a fetch that outlives the deadline loses the whole answer to a TIMEOUT).
 * At least 1 s; a fetch that cannot finish in it ends as TIMEOUT, fail closed.
 *
 * @param {{actionStartedAt: number, actionDeadlineMs: number, now: number, downloadWaitMs?: number, reserveMs?: number}} input
 * @returns {number}
 */
export const navigatedFileFetchTimeoutMs = ({ actionStartedAt, actionDeadlineMs, now, downloadWaitMs = DOWNLOAD_WAIT_MS, reserveMs = NAVIGATED_FILE_RESERVE_MS }) =>
  Math.max(1000, Math.min(downloadWaitMs, actionStartedAt + actionDeadlineMs - reserveMs - now));

/** Whether a response asks to be saved (`Content-Disposition: attachment`) */
export const isAttachmentResponse = ({ disposition }) => /^\s*attachment\b/i.test(String(disposition ?? ''));

/**
 * The file name of a file response: the `filename` of its Content-Disposition, else the last segment of its path.
 *
 * @param {string} url
 * @param {string|null} disposition
 * @returns {string|null}
 */
export const fileNameOfResponse = (url, disposition) => {
  const header = String(disposition ?? '');
  const encoded = header.match(/filename\*\s*=\s*(?:UTF-8|utf-8)''([^;]+)/);
  if (encoded) {
    try {
      return decodeURIComponent(encoded[1].trim()).slice(0, 200);
    } catch {
      // a broken encoding: the plain name below
    }
  }
  const plain = header.match(/filename\s*=\s*"([^"]*)"|filename\s*=\s*([^;]+)/);
  if (plain) return (plain[1] ?? plain[2]).trim().slice(0, 200) || null;
  try {
    const segment = new URL(url).pathname.split('/').filter(Boolean).pop();
    return segment ? decodeURIComponent(segment).slice(0, 200) : null;
  } catch {
    return null;
  }
};

/** The sentence of a click's file the renderer's guarded fetch could not take (the cause follows in brackets) */
export const NAVIGATED_FILE_FETCH_FAILED_MESSAGE = 'the renderer could not fetch the file the click opened';

/** The refusal reason of a guarded fetch's answer, as a click download names it */
const FETCH_REFUSALS = { BLOCKED: 'BLOCKED', UNRESOLVABLE: 'UNRESOLVABLE', TIMEOUT: 'TIMEOUT' };

/**
 * Takes the file a click's navigation answered (a file response the browser shows instead of downloading it) by the
 * guarded fetch: every hop checked by the address guard, no cookies, capped by the download caps, fail closed. Stored
 * like a click download. Not from the tab's network buffer: for a PDF in Chrome's viewer the buffer holds the viewer's
 * own document, not the file.
 *
 * @param {{url: string, disposition?: string|null, accept: boolean, maxDownloadBytes: number, sessionMaxBytes: number,
 *   sessionUsedBytes: () => number, store: import('./capture-store.mjs').CaptureStore,
 *   fetchFile: (url: string, maxBytes: number) => Promise<{reason: string, body?: Buffer}>}} input
 * @returns {Promise<object>} the shape of takeDownload's answer
 */
export const takeNavigatedFile = async ({ url, disposition = null, accept, maxDownloadBytes, sessionMaxBytes, sessionUsedBytes, store, fetchFile }) => {
  const suggestedFilename = fileNameOfResponse(url, disposition);
  const refuse = (reason, extra = {}) => ({ state: 'refused', reason, message: DOWNLOAD_REFUSAL_MESSAGES[reason] ?? reason, url, suggestedFilename, ...extra });
  if (!accept) return refuse('CLICK_DOWNLOADS_OFF');
  const sessionLeft = Math.max(0, sessionMaxBytes - sessionUsedBytes());
  const cap = Math.min(maxDownloadBytes, sessionLeft, store.freeBytes);
  const capReason = cap === maxDownloadBytes ? 'TOO_LARGE' : (cap === sessionLeft ? 'SESSION_DOWNLOAD_LIMIT' : 'CAPTURE_STORE_FULL');
  const fetched = await fetchFile(url, cap);
  if (fetched.reason === 'TOO_LARGE') return refuse(capReason);
  if (fetched.reason !== 'OK' || !fetched.body) {
    const reason = FETCH_REFUSALS[fetched.reason] ?? 'FAILED';
    // the cause of a failed fetch (phase, code, family, address) in the sentence the caller shows
    const causeLine = formatCause(fetched.cause);
    return refuse(reason, {
      detail: fetched.reason,
      ...(fetched.cause ? { cause: fetched.cause } : {}),
      ...(causeLine && reason === 'FAILED' ? { message: `${NAVIGATED_FILE_FETCH_FAILED_MESSAGE} (${causeLine})` } : {}),
    });
  }
  const bytes = fetched.body;
  const decision = decideDownload({ size: bytes.length, maxDownloadBytes, sessionUsedBytes: sessionUsedBytes(), sessionMaxBytes, storeFreeBytes: store.freeBytes });
  if (!decision.store) return refuse(decision.reason, { size: bytes.length });
  const captureId = store.begin('download');
  const held = store.hold('f1', bytes, captureId);
  if (!held.held) {
    store.dropCapture(captureId);
    return refuse('CAPTURE_STORE_FULL', { size: bytes.length });
  }
  return { state: 'stored', captureId, fileId: 'f1', name: safeDownloadName(suggestedFilename), size: held.size, sha256: held.sha256, url, suggestedFilename, via: 'navigation' };
};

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
  SIZE_UNWATCHABLE: 'the renderer cannot watch the size of a download while it arrives: click downloads are refused',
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
export const temporaryPathOf = download => {
  const candidate = download?._artifact?._initializer?.absolutePath;
  return typeof candidate === 'string' && candidate !== '' ? candidate : null;
};

/** The size of a download's file, written under its name or with Chrome's `.crdownload` suffix. */
export const sizeOnDisk = filePath => {
  let largest = 0;
  for (const candidate of [filePath, `${filePath}.crdownload`]) {
    try {
      largest = Math.max(largest, fs.statSync(candidate).size);
    } catch {
      // not there (yet)
    }
  }
  return largest;
};

/** The files of the downloads directory a running download has claimed (one each). */
const claimedPaths = new Set();

/**
 * The file of one download in the downloads directory when Playwright does not name it: the files that appeared after
 * the download began and that no other download claimed. One such file is claimed; while several are unclaimed, the
 * largest counts (a concurrent download can only cause a refusal, never let a file through unwatched).
 *
 * @param {{directory: string, startedAtMs: number, preexisting: Set<string>}} watch
 * @returns {{claimed: string|null, unclaimedLargestBytes: number}}
 */
export const findDownloadFileInDirectory = ({ directory, startedAtMs, preexisting }) => {
  let names;
  try {
    names = fs.readdirSync(directory);
  } catch {
    return { claimed: null, unclaimedLargestBytes: 0 };
  }
  const candidates = [];
  for (const name of new Set(names.map(entry => entry.replace(/\.crdownload$/, '')))) {
    const filePath = path.join(directory, name);
    if (preexisting.has(name) || claimedPaths.has(filePath)) continue;
    let modifiedMs = 0;
    for (const variant of [filePath, `${filePath}.crdownload`]) {
      try {
        const stat = fs.statSync(variant);
        modifiedMs = Math.max(modifiedMs, stat.birthtimeMs || stat.mtimeMs, stat.mtimeMs);
      } catch {
        // one of the two names only
      }
    }
    if (modifiedMs >= startedAtMs - 1000) candidates.push(filePath);
  }
  if (candidates.length === 1) {
    claimedPaths.add(candidates[0]);
    return { claimed: candidates[0], unclaimedLargestBytes: 0 };
  }
  return { claimed: null, unclaimedLargestBytes: Math.max(0, ...candidates.map(sizeOnDisk)) };
};

/**
 * The size watch of one download: the path Playwright names, else a file of the downloads directory. null when
 * neither is available (the download is then refused).
 *
 * @param {{download: import('playwright-core').Download, directory: string|null}} input
 * @returns {{currentBytes: () => number, release: () => void, mechanism: string}|null}
 */
export const createDownloadSizeWatch = ({ download, directory }) => {
  const temporaryPath = temporaryPathOf(download);
  if (temporaryPath) return { currentBytes: () => sizeOnDisk(temporaryPath), release: () => {}, mechanism: 'temporaryPath' };
  if (!directory) return null;
  let preexistingNames;
  try {
    preexistingNames = fs.readdirSync(directory).map(entry => entry.replace(/\.crdownload$/, ''));
  } catch {
    return null;
  }
  // a file Chrome already began before the event fired is no "preexisting" one: only names older than a second stay out
  const startedAtMs = Date.now();
  const preexisting = new Set(preexistingNames.filter(name => {
    try {
      const stat = fs.statSync(path.join(directory, name));
      return stat.mtimeMs < startedAtMs - 1000;
    } catch {
      return false;
    }
  }));
  let claimed = null;
  return {
    mechanism: 'directory',
    currentBytes: () => {
      if (!claimed) {
        const found = findDownloadFileInDirectory({ directory, startedAtMs, preexisting });
        if (!found.claimed) return found.unclaimedLargestBytes;
        claimed = found.claimed;
      }
      return sizeOnDisk(claimed);
    },
    release: () => {
      if (claimed) claimedPaths.delete(claimed);
    },
  };
};

/**
 * Takes one download of a tab.
 *
 * @param {{download: import('playwright-core').Download, accept: boolean, maxDownloadBytes: number,
 *   sessionMaxBytes: number, sessionUsedBytes: () => number, classifyUrl: (url: string) => Promise<string>,
 *   store: import('./capture-store.mjs').CaptureStore, waitMs?: number, downloadsDirectory?: string|null, pollMs?: number}} input
 *   downloadsDirectory: where Chrome writes downloads (the size watch's fallback; tests pass their own)
 * @returns {Promise<object>} `{state: "stored", captureId, fileId, name, size, sha256, url, suggestedFilename}` or
 *   `{state: "refused", reason, message, url, suggestedFilename, size?}`
 */
export const takeDownload = async ({ download, accept, maxDownloadBytes, sessionMaxBytes, sessionUsedBytes, classifyUrl, store, waitMs = DOWNLOAD_WAIT_MS, downloadsDirectory = DOWNLOADS.directory, pollMs = POLL_MS }) => {
  const url = download.url();
  const suggestedFilename = String(download.suggestedFilename() ?? '').slice(0, 200) || null;
  const refuse = (reason, extra = {}) => {
    download.cancel().catch(() => {});
    download.delete().catch(() => {});
    return { state: 'refused', reason, message: DOWNLOAD_REFUSAL_MESSAGES[reason] ?? reason, url, suggestedFilename, ...extra };
  };
  if (!accept) return refuse('CLICK_DOWNLOADS_OFF');
  // fail closed: a download whose size cannot be watched while it arrives is never let through
  const sizeWatch = createDownloadSizeWatch({ download, directory: downloadsDirectory });
  if (!sizeWatch) return refuse('SIZE_UNWATCHABLE');
  let overCap = false;
  let timer = null;
  let watcher = null;
  try {
    const verdict = await classifyUrl(url);
    if (verdict === 'BLOCKED' || verdict === 'LOCAL') return refuse('BLOCKED');
    if (verdict === 'UNRESOLVABLE') return refuse('UNRESOLVABLE');
    const cap = Math.min(maxDownloadBytes, Math.max(0, sessionMaxBytes - sessionUsedBytes()));
    // watch the file while it arrives: over the cap it is cancelled at once
    let finishWatch = () => {};
    const overCapSeen = new Promise(resolve => { finishWatch = resolve; });
    const check = () => {
      if (!overCap && sizeWatch.currentBytes() > cap) {
        overCap = true;
        download.cancel().catch(() => {});
        finishWatch({ overCap: true });
      }
    };
    watcher = setInterval(check, pollMs);
    check();
    const finished = await Promise.race([
      download.path().then(filePath => ({ path: filePath })).catch(error => ({ error: String(error?.message ?? error) })),
      overCapSeen,
      new Promise(resolve => { timer = setTimeout(() => resolve({ timeout: true }), waitMs); }),
    ]);
    if (finished.path) check();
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
    sizeWatch.release();
  }
};
