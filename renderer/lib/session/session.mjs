// One browser session: a fresh browser context (no profile, no logins, cookies only until the session ends), up to
// RENDER_SESSION_MAX_TABS tabs (6), driven by refs from accessibility snapshots. Every request of every tab, frame, worker and redirect hop passes
// the address guard and the submission rule (CDP Fetch per tab; site isolation is off, see chrome-arguments.mjs).
// A Playwright route on the context is the second layer: it holds back every request of a page the CDP guard has not
// adopted yet (a popup), and checks the first URL of every request once more. The third: the address each answer came
// from is checked again (a host rebound to a private address after the request check: its document is thrown away,
// the host blocked for the session). The guard refuses every port other than 80 / 443.
import crypto from 'node:crypto';
import { AddressGuard } from '../guard.mjs';
import { LOCALE, TIMEZONE } from '../chrome-arguments.mjs';
import { ConsentHandler } from '../consent.mjs';
import { detectBotChallenge } from '../challenge.mjs';
import { buildMobileUserAgent, reasonForNavigationError } from '../renderer.mjs';
import { judgeRequest, submissionSignature, targetOf } from './submission.mjs';
import { changedLines, collectRefs, findByRef, flattenLines, interactiveView, outlineView, pictureRefs, textView } from './snapshot.mjs';
import { extractDesign } from '../analysis/design.mjs';
import { inspectElement } from '../analysis/inspect.mjs';
import { exportAssets } from '../analysis/assets.mjs';
import { capturePage, loadLazyContent } from '../analysis/capture.mjs';
import { CaptureStore, CAPTURE_STORE_BYTES } from './capture-store.mjs';
import { CLICK_DOWNLOAD_POLL_MS, CLICK_DOWNLOAD_WAIT_MS, DownloadProgressBook, clickDownloadLogFields, clickDownloadWaitMs, describeUnansweredClickNavigation, downloadCapOf, guidOfDownload, hasPendingMainFrameNavigation, isAttachmentResponse, isFileResponse, judgeDownloadResponse, looksLikeFileUrl, navigatedFileFetchTimeoutMs, refuseDownloadBeforeBody, takeDownload, takeNavigatedFile } from './downloads.mjs';
import { refererHeader } from '../referer.mjs';
import { findNewOverlay, readCoveringLayer } from './overlay.mjs';
import { snapshotPage } from '../analysis/page-snapshot.mjs';
import { AssetRegistry, assetKeyOf, buildAssetList, collectAssetsInPage, pageAssetList } from '../analysis/asset-list.mjs';
import { elementPictureFactsInPage, saveAssets } from '../analysis/asset-save.mjs';
import { normalizeFileUrl } from '../analysis/capture-select.mjs';
import {
  CONTEXT_LIMITS, MAX_LISTED_PICTURES, MAX_STACK_LAYERS, STACK_OVERLAP, assetIdOfOccurrence, buildPictureEntries,
  collectShadowPicturesInPage, locatorSelectorOf, readLazyAddressesInPage, readPictureContextInPage, selectMarkArea,
  selectPictureCandidates,
} from '../analysis/picture-context.mjs';
import { buildCropPicture, buildPictureSheet, captureMarkedPagePicture, captureMarkedScreenshot, withDrawingPage } from '../analysis/marked-picture.mjs';
import { buildLogoContactSheet, describeLogoCandidate, exportLogoCandidate, findLogoCandidates } from '../analysis/logo.mjs';
import { formatCause, guardedFetch } from '../fetch.mjs';
import { SETTINGS, capRequested } from '../settings.mjs';
import { createContextEgress, revokeContextEgress, runAsEgressTenant, SESSION_CREDENTIAL_EXTRA_SECONDS } from '../egress-proxy.mjs';

/** The session limits; the environment sets them (lib/settings.mjs, RENDER_SESSION_*). */
export const SESSION_LIMITS = {
  maxTabs: SETTINGS.sessionMaxTabs,
  idleMs: 5 * 60_000,
  idleWithConsentMs: 15 * 60_000,
  maxAgeMs: 30 * 60_000,
  maxNavigations: SETTINGS.sessionMaxNavigations,
  maxTransferBytes: SETTINGS.sessionMaxTransferBytes,
  releaseTtlMs: SETTINGS.sessionReleaseTtlMs,
  navigationGapMs: SETTINGS.sessionNavigationGapMs,
  maxRedirectHops: SETTINGS.sessionMaxRedirectHops,
  maxEvents: SETTINGS.sessionMaxEvents,
  maxQueuedActions: SETTINGS.sessionMaxQueuedActions,
};

const MAX_IMAGE_BYTES = SETTINGS.screenshotMaxBytes;
const CONSENT_BUDGET_MS = SETTINGS.consentBudgetMs;
const ACTION_TIMEOUT_MS = SETTINGS.elementActionTimeoutMs;
/** A second action timeout within this window closes the session (actionTimedOut()). */
export const ACTION_TIMEOUT_WINDOW_MS = 60_000;
const PAYMENT_HOSTS = /(^|\.)(stripe\.com|stripe\.network|adyen\.com|adyenpayments\.com|paypal\.com|paypalobjects\.com|braintreegateway\.com|klarna\.com|checkout\.com|mollie\.com|unzer\.com|computop\.com|worldpay\.com|payone\.com|sumup\.com)$/i;

/** How long an attachment response waits for the browser's own download event before it is fetched instead */
const ATTACHMENT_GRACE_MS = 2000;
const sleep = milliseconds => new Promise(resolve => setTimeout(resolve, milliseconds));
const clip = (value, limit = 300) => {
  const text = String(value ?? '');
  return text.length > limit ? text.slice(0, limit) + '…' : text;
};
const randomKey = () => crypto.randomBytes(16).toString('hex');
/** The host of an address for the log (no path, no query) */
const hostOfUrl = url => {
  try {
    return new URL(String(url)).hostname || null;
  } catch {
    return null;
  }
};

/**
 * Chrome (Patchright): evaluation in the page's main world, where the consent scripts live. A session injects the
 * consent scripts by evaluation after the navigation instead of an init script: Patchright delivers init scripts
 * through its own request interception, and that together with the session's two interception layers fails every
 * subresource (net::ERR_FAILED).
 */
const evaluateInMainWorld = (target, code, argument) => target.evaluate(code, argument, undefined, false);

/**
 * The field check before typing: password and payment fields are refused, as is anything that is no text field.
 * Runs in the element's frame.
 */
const fieldRefusal = element => {
  const tag = element.localName;
  const type = (element.getAttribute('type') ?? '').toLowerCase();
  const autocomplete = (element.getAttribute('autocomplete') ?? '').toLowerCase();
  const labelText = element.labels && element.labels.length ? element.labels[0].innerText : '';
  const words = [element.getAttribute('name'), element.id, element.getAttribute('aria-label'), element.getAttribute('placeholder'), labelText]
    .filter(Boolean).join(' ').toLowerCase();
  if (type === 'password') return { reason: 'FIELD_REFUSED', why: 'password field' };
  if (/(^|\s)cc-|current-password|new-password|one-time-code/.test(autocomplete)) return { reason: 'FIELD_REFUSED', why: `autocomplete ${autocomplete}` };
  if (/passw|kennwort|\bpin\b|\btan\b|cvc|cvv|card.?num|kartennummer|kreditkarte|credit.?card|\biban\b|security.?code|sicherheitscode|prüfnummer/.test(words)) return { reason: 'FIELD_REFUSED', why: 'password or payment field' };
  const role = element.getAttribute('role');
  const isTextInput = (tag === 'input' && !['file', 'hidden', 'checkbox', 'radio', 'submit', 'button', 'image', 'range', 'color', 'reset'].includes(type))
    || tag === 'textarea' || element.isContentEditable || role === 'textbox' || role === 'searchbox' || role === 'combobox';
  if (!isTextInput) return { reason: 'NOT_A_FIELD', why: `${tag}${type ? `[type=${type}]` : ''} takes no text` };
  return { reason: null, host: location.hostname, name: element.getAttribute('name') || element.id || element.getAttribute('aria-label') || labelText || null };
};

const outcome = (reason, fields = {}) => ({ reason, ...fields });

export class BrowserSession {
  /**
   * @param {{key: string, callerClass: string, browser: import('playwright-core').Browser, options: object, log: Function, limits?: object}} setup
   */
  constructor({ key, callerClass, browser, options, log, limits = SESSION_LIMITS }) {
    this.key = key;
    this.callerClass = callerClass;
    this.browser = browser;
    this.options = options;
    this.log = log;
    this.limits = limits;
    this.guard = new AddressGuard();
    this.tabs = new Map();
    // tab slots held by pages still being set up (takeTabSlot()), and the ones openTab() reserved for its own page
    this.tabReservations = 0;
    this.tabHandovers = 0;
    this.adopting = new Map();
    this.pendingPopupUrls = new WeakMap();
    // the Referer Chrome sent with a popup's first request (aborted until the tab is guarded): its guarded repeat sends it too
    this.pendingPopupReferers = new WeakMap();
    // the first GET navigation of a new window whose page Playwright did not know yet (refused; the adopted tab loads it
    // under the guard): {url, at}
    this.unattributedPopupNavigations = [];
    this.tabCounter = 0;
    this.activeTab = null;
    this.events = [];
    this.eventSeq = 0;
    this.typedTexts = new Set();
    this.submissions = [];
    this.submissionSeq = 0;
    this.actionStartedAt = 0;
    this.releases = new Map();
    this.navigationCount = 0;
    this.transferBytes = 0;
    this.createdAt = Date.now();
    this.lastActivity = Date.now();
    this.consentPendingUntil = 0;
    this.lastNavigationAt = 0;
    this.closed = null;
    this.queue = Promise.resolve();
    this.queued = 0;
    this.context = null;
    this.egress = null;
    // when actions ran out of time (actionTimedOut()): a second one within ACTION_TIMEOUT_WINDOW_MS closes the session
    this.actionTimeouts = [];
    this.captureStore = new CaptureStore();
    this.downloadBytes = 0;
    this.downloadsDuringAction = null;
    this.downloadsOutsideAction = [];
    // files the caller handed for a page's file chooser (only with allowFileUploads): id → {name, mimeType, parts, size, complete}
    this.uploads = new Map();
    this.uploadSeq = 0;
    this.uploadBytes = 0;
    this.uploadsForClick = null;
    this.fileChoosersDuringAction = null;
  }

  /** @returns {number} The cap of one click download in this session */
  get maxDownloadBytes() {
    return capRequested(this.options.maxDownloadBytes, SETTINGS.downloadMaxBytes);
  }

  // ---- lifecycle

  async start() {
    const { device, viewportWidth, viewportHeight } = this.options;
    const contextOptions = {
      viewport: { width: viewportWidth, height: viewportHeight },
      deviceScaleFactor: 1,
      locale: LOCALE,
      timezoneId: TIMEZONE,
      ignoreHTTPSErrors: true,
      // downloads only when the caller switched click downloads on; otherwise the browser denies them
      acceptDownloads: Boolean(this.options.acceptClickDownloads),
      // fixed: a service worker's requests would pass neither guard layer
      serviceWorkers: 'block',
      permissions: SETTINGS.sessionPermissions,
    };
    if (device === 'mobile') Object.assign(contextOptions, { isMobile: true, hasTouch: true });
    // with the egress proxy: the context's own proxy credential (revoked when the session closes)
    this.egress = createContextEgress(this.callerClass, this.limits.maxAgeMs / 1000 + SESSION_CREDENTIAL_EXTRA_SECONDS);
    if (this.egress) contextOptions.proxy = this.egress.proxy;
    this.context = await this.browser.newContext(contextOptions);
    await this.context.route('**/*', route => this.routeLayer(route));
    this.context.on('page', page => { void this.adoptPage(page); });
    await this.openTab();
    this.event('open', { device, viewport: `${viewportWidth}x${viewportHeight}`, cookieBanners: this.options.cookieBanners });
  }

  get isClosed() {
    return this.closed !== null;
  }

  get consentPending() {
    return Date.now() < this.consentPendingUntil;
  }

  /**
   * @param {string} cause idle, maxAge, closed, transferLimit, shutdown, crash, actionTimeout, sandboxLost
   */
  async close(cause) {
    if (this.closed) return;
    this.closed = { cause, at: Date.now() };
    this.event('close', { cause });
    this.captureStore.drop();
    this.log('info', 'session closed', { callerClass: this.callerClass, cause, ageSeconds: Math.round((Date.now() - this.createdAt) / 1000), navigations: this.navigationCount, transferMb: Math.round(this.transferBytes / 1e5) / 10 });
    await this.context?.close().catch(() => {});
    revokeContextEgress(this.egress, this.log);
  }

  /**
   * Runs one action at a time per session, with a deadline.
   *
   * @param {() => Promise<object>} work
   * @param {number} timeoutMs
   */
  run(work, timeoutMs) {
    if (this.queued >= (this.limits.maxQueuedActions ?? SETTINGS.sessionMaxQueuedActions)) return Promise.resolve(outcome('BUSY', { message: 'the session is still working on earlier actions' }));
    this.queued++;
    const task = this.queue.then(async () => {
      if (this.closed) return outcome('SESSION_GONE', { cause: this.closed.cause });
      this.lastActivity = Date.now();
      const actionTabId = this.activeTab;
      let timer;
      let timedOut = false;
      // the renderer's own fetches of this action go through the egress proxy with this caller's credential; once the
      // deadline passed, the work's own end (it fails when its tab is closed) no longer answers: the TIMEOUT does
      const working = Promise.resolve(runAsEgressTenant(this.callerClass, work)).catch(error => {
        if (timedOut) return new Promise(() => {});
        throw error;
      });
      try {
        return await Promise.race([
          working,
          new Promise(resolve => {
            timer = setTimeout(() => {
              timedOut = true;
              void this.actionTimedOut(actionTabId).then(stopped => resolve(outcome('TIMEOUT', { message: `no result within ${timeoutMs / 1000} s`, ...stopped })));
            }, timeoutMs);
          }),
        ]);
      } finally {
        clearTimeout(timer);
        this.lastActivity = Date.now();
      }
    });
    this.queue = task.catch(() => {}).finally(() => { this.queued--; });
    return task;
  }

  /**
   * An action ran out of time: its work must not go on in the background. The tab it ran in is closed (Chrome ends the
   * page and its scripts) and a blank tab opened in its place; a second timeout within ACTION_TIMEOUT_WINDOW_MS closes the
   * session (cause `actionTimeout`).
   *
   * @param {string|null} tabId the tab active when the action started
   * @returns {Promise<{tabClosed?: string, tabOpened?: string|null, sessionClosed?: boolean}>} for the answer
   */
  async actionTimedOut(tabId) {
    const now = Date.now();
    this.actionTimeouts = this.actionTimeouts.filter(at => now - at < ACTION_TIMEOUT_WINDOW_MS);
    this.actionTimeouts.push(now);
    if (this.actionTimeouts.length > 1) {
      this.event('actionTimeout', { tab: tabId, closes: 'session' });
      await this.close('actionTimeout');
      return { sessionClosed: true };
    }
    const tab = tabId ? this.tabs.get(tabId) : null;
    this.event('actionTimeout', { tab: tabId, closes: tab ? 'tab' : null });
    if (!tab) return {};
    this.tabs.delete(tab.id);
    if (this.activeTab === tab.id) this.activeTab = this.tabs.keys().next().value ?? null;
    await Promise.race([tab.page.close({ runBeforeUnload: false }).catch(() => {}), sleep(5000)]);
    const opened = this.tabs.size === 0 ? await this.openTab().catch(() => null) : null;
    return { tabClosed: tab.id, tabOpened: opened?.id ?? null };
  }

  event(type, fields = {}) {
    this.events.push({ seq: ++this.eventSeq, time: new Date().toISOString(), type, ...fields });
    if (this.events.length > this.limits.maxEvents) this.events.splice(0, this.events.length - this.limits.maxEvents);
  }

  // ---- tabs and their guards

  /**
   * Takes a tab slot synchronously, before any await: the slots held are the tabs plus the reservations of pages still
   * being set up, so simultaneous popups (a page's `window.open` in a loop) and opens never pass the limit together. A
   * slot handed over by openTab() (reserved before its `newPage`) is taken first.
   *
   * @returns {boolean} false when every slot is held
   */
  takeTabSlot() {
    if (this.tabHandovers > 0) {
      this.tabHandovers--;
      return true;
    }
    if (this.tabs.size + this.tabReservations >= this.limits.maxTabs) return false;
    this.tabReservations++;
    return true;
  }

  /** Gives back a slot taken by takeTabSlot() (the page became a tab, or its setup failed). */
  releaseTabSlot() {
    this.tabReservations = Math.max(0, this.tabReservations - 1);
  }

  async openTab() {
    // reserved before the first await, handed to the adoption of the page newPage() creates (or of a popup that came
    // first: then this page needs a slot of its own and may be refused)
    if (this.tabs.size + this.tabReservations >= this.limits.maxTabs) return null;
    this.tabReservations++;
    this.tabHandovers++;
    let page;
    try {
      page = await this.context.newPage();
    } catch (error) {
      if (this.tabHandovers > 0) {
        this.tabHandovers--;
        this.releaseTabSlot();
      }
      throw error;
    }
    const tab = await (this.adopting.get(page) ?? this.adoptPage(page));
    if (tab) this.activeTab = tab.id;
    return tab;
  }

  adoptPage(page) {
    if (this.adopting.has(page)) return this.adopting.get(page);
    const promise = (async () => {
      if (this.closed) return null;
      if (!this.takeTabSlot()) {
        this.event('tabRefused', { why: `at most ${this.limits.maxTabs} tabs` });
        await page.close().catch(() => {});
        return null;
      }
      let tab;
      try {
        tab = await this.setupTab(page);
      } finally {
        // a tab now counts in this.tabs; a failed setup frees its slot
        this.releaseTabSlot();
      }
      const pendingUrl = this.pendingPopupUrls.get(page) ?? this.takeUnattributedPopupUrl(page);
      if (pendingUrl) {
        this.event('tabOpened', { tab: tab.id, url: clip(pendingUrl), byPage: true });
        this.popupsDuringAction?.push(tab.id);
        const popupReferer = this.pendingPopupReferers.get(page) ?? null;
        await page.goto(pendingUrl, { waitUntil: 'domcontentloaded', timeout: 20_000, ...(popupReferer ? { referer: popupReferer } : {}) }).catch(() => {});
      } else if (page.url() !== 'about:blank') {
        this.event('tabOpened', { tab: tab.id, url: clip(page.url()), byPage: true });
        this.popupsDuringAction?.push(tab.id);
      }
      return tab;
    })().catch(error => {
      this.log('warn', 'tab setup failed', { error: String(error.message ?? error) });
      page.close().catch(() => {});
      return null;
    });
    this.adopting.set(page, promise);
    return promise;
  }

  async setupTab(page) {
    const id = `t${++this.tabCounter}`;
    const cdp = await this.context.newCDPSession(page);
    if (this.options.device === 'mobile') await cdp.send('Network.setUserAgentOverride', buildMobileUserAgent(this.browser.version()));
    const tab = {
      id, page, cdp, mainFrameId: null, guarded: false, navigationId: 0, snapshot: null, dialogs: [], responses: new Map(),
      responseByRequestId: new Map(), assets: new AssetRegistry(), downloadProgress: new DownloadProgressBook(),
      nav: { blocked: false, unresolvable: false, hops: 0, tooManyRedirects: false },
    };
    // a network buffer, so exported assets come from what the page loaded instead of new requests
    await cdp.send('Network.enable', { maxTotalBufferSize: 30_000_000, maxResourceBufferSize: 10_000_000 });
    cdp.on('Network.dataReceived', event => {
      this.countTransfer(event.encodedDataLength ?? 0);
      // the decoded size of a body, for the asset list and the snapshot's manifest
      const entry = tab.responseByRequestId.get(event.requestId);
      if (entry) entry.size = (entry.size ?? 0) + (event.dataLength ?? 0);
    });
    cdp.on('Network.responseReceived', event => { this.checkAnswerAddress(tab, tab.cdp, event); });
    cdp.on('Network.responseReceived', event => {
      const entry = { requestId: event.requestId, mimeType: event.response.mimeType, type: event.type, status: event.response.status, size: null };
      tab.responses.set(event.response.url, entry);
      tab.responseByRequestId.set(event.requestId, entry);
      if (tab.responses.size > 1500) {
        const [oldestUrl, oldest] = tab.responses.entries().next().value;
        tab.responses.delete(oldestUrl);
        tab.responseByRequestId.delete(oldest.requestId);
      }
    });
    tab.mainFrameId = (await cdp.send('Page.getFrameTree')).frameTree.frame.id;
    // with click downloads on: Chrome's progress of the tab's downloads (the announced size, the bytes so far) and every
    // document response paused at its headers, so a download announced over the cap is refused before its body
    const acceptClickDownloads = Boolean(this.options.acceptClickDownloads);
    if (acceptClickDownloads) {
      cdp.on('Page.downloadWillBegin', event => tab.downloadProgress.begin(event));
      cdp.on('Page.downloadProgress', event => tab.downloadProgress.update(event));
      await cdp.send('Page.enable');
    }
    await cdp.send('Fetch.enable', { patterns: [
      { urlPattern: '*', requestStage: 'Request' },
      ...(acceptClickDownloads ? [{ urlPattern: '*', resourceType: 'Document', requestStage: 'Response' }] : []),
    ] });
    cdp.on('Fetch.requestPaused', event => { void this.settlePausedRequest(tab, event); });
    page.on('framenavigated', frame => {
      if (frame !== page.mainFrame()) return;
      tab.navigationId++;
      this.navigationCount++;
    });
    page.on('dialog', dialog => {
      tab.dialogs.push({ type: dialog.type(), message: clip(dialog.message(), 200) });
      this.event('dialog', { tab: id, type: dialog.type(), message: clip(dialog.message(), 200) });
      (SETTINGS.sessionDialogs === 'accept' ? dialog.accept() : dialog.dismiss()).catch(() => {});
    });
    page.on('download', download => { this.onDownload(tab, download); });
    // a listener means no native file dialog opens; files are chosen only from the uploads of the running click
    page.on('filechooser', fileChooser => {
      if (this.fileChoosersDuringAction) this.fileChoosersDuringAction.push(this.onFileChooser(id, fileChooser));
      else this.event('fileUploadRefused', { tab: id, why: 'outside an action' });
    });
    page.on('close', () => {
      this.tabs.delete(id);
      if (this.activeTab === id) this.activeTab = this.tabs.keys().next().value ?? null;
    });
    tab.guarded = true;
    this.tabs.set(id, tab);
    this.activeTab ??= id;
    return tab;
  }

  /**
   * A download a page started: taken (click downloads on) or refused, and reported in the answer of the action that
   * caused it (a download outside an action in the next one).
   */
  onDownload(tab, download) {
    const startedAt = Date.now();
    const taking = takeDownload({
      download, accept: Boolean(this.options.acceptClickDownloads), maxDownloadBytes: this.maxDownloadBytes,
      sessionMaxBytes: SETTINGS.downloadSessionBytes, sessionUsedBytes: () => this.downloadBytes,
      classifyUrl: url => this.guard.classifyUrl(url), store: this.captureStore, progress: tab.downloadProgress.watch(guidOfDownload(download)),
    });
    (this.downloadsDuringAction ?? this.downloadsOutsideAction).push(this.recordDownload(tab, taking, download.url(), startedAt));
  }

  /**
   * A download's result counted against the session's bytes, logged (session log and one `click download` line in the
   * renderer log: host only, sizes, outcome, duration), and shaped for the answer (without its transfer).
   */
  recordDownload(tab, taking, url, startedAt = Date.now()) {
    return taking
      .catch(error => ({ state: 'refused', reason: 'FAILED', message: String(error?.message ?? error).split('\n')[0], url, suggestedFilename: null }))
      .then(({ transfer, ...result }) => {
        if (result.state === 'stored') this.downloadBytes += result.size;
        this.event(result.state === 'stored' ? 'downloadStored' : 'downloadRefused', { tab: tab.id, url: clip(result.url), reason: result.reason ?? null, size: result.size ?? null, ...(result.via ? { via: result.via } : {}), ...(result.cause ? { cause: formatCause(result.cause) } : {}) });
        this.log('info', 'click download', { callerClass: this.callerClass, ...clickDownloadLogFields({ url: result.url ?? url, result: { ...result, transfer }, durationMs: Date.now() - startedAt }) });
        return { tab: tab.id, ...result, url: clip(result.url, 2048) };
      });
  }

  /**
   * A document response paused at its headers (click downloads on): one the browser would download whose announced
   * size is over the cap is failed before its body and reported as the download refused (TOO_LARGE, or the session's
   * limit); every other response goes on.
   */
  async onResponsePaused(tab, event) {
    const { requestId, request, responseStatusCode, responseHeaders } = event;
    const proceed = () => tab.cdp.send('Fetch.continueRequest', { requestId }).catch(() => {});
    if (event.responseErrorReason || !Number.isFinite(responseStatusCode)) return proceed();
    const { cap, reason } = downloadCapOf({ maxDownloadBytes: this.maxDownloadBytes, sessionMaxBytes: SETTINGS.downloadSessionBytes, sessionUsedBytes: this.downloadBytes });
    const judgement = judgeDownloadResponse({ status: responseStatusCode, headers: responseHeaders ?? [], cap });
    if (!judgement.refuse) return proceed();
    await tab.cdp.send('Fetch.failRequest', { requestId, errorReason: 'Aborted' }).catch(() => {});
    const refusal = refuseDownloadBeforeBody({ url: request.url, reason, totalBytes: judgement.totalBytes, disposition: judgement.disposition });
    (this.downloadsDuringAction ?? this.downloadsOutsideAction).push(this.recordDownload(tab, Promise.resolve(refusal), request.url));
    return undefined;
  }

  /**
   * A click with `expectDownload` that started no download yet: waits (CLICK_DOWNLOAD_WAIT_MS, capped by the act
   * deadline) until a download starts — from the tab, a frame or a popup — or a navigation of the click (main frame or
   * a frame) answers a file instead of a page (attachment, or no HTML: a PDF the browser shows in its viewer); that file
   * becomes the download (the guarded fetch; the download caps, fail closed). Stops early when the
   * tab is closed. Nothing arrived: whether the page shows a waiting page (the click navigated or loaded a frame) and
   * the address of a file the click's navigations or the new frames name (a file response, a file link, a meta refresh).
   * While a main-frame navigation of the click has not answered (a slow server, a file built before its first byte),
   * the wait goes on up to the act deadline less the reserve: a download that begins then is still this click's. When
   * none came, the answer names that address (`pendingUrl`) or the address whose request failed (`failedUrl`,
   * `failure`); a download that begins after the answer is reported with the next action.
   *
   * @returns {Promise<{state: string, waitedMs: number, waitingPage?: boolean, fileUrl?: string|null, pendingUrl?: string, failedUrl?: string, failure?: string|null}>}
   *   state: `download` (a download started), `fileResponse` (a navigation answered a file), `none`
   */
  async waitForClickDownload(tab, { downloadsAtStart, navigationResponses, navigationRequests, frameUrlsBefore, navigationBefore, urlBefore }) {
    const startedAt = Date.now();
    const waitMs = clickDownloadWaitMs({ configuredMs: CLICK_DOWNLOAD_WAIT_MS, actionStartedAt: this.actionStartedAt, actionDeadlineMs: SETTINGS.actionDeadlinesMs.act, now: startedAt });
    const longestWaitMs = clickDownloadWaitMs({ configuredMs: Number.POSITIVE_INFINITY, actionStartedAt: this.actionStartedAt, actionDeadlineMs: SETTINGS.actionDeadlinesMs.act, now: startedAt });
    const takenUrls = new Set();
    for (;;) {
      if ((this.downloadsDuringAction?.length ?? 0) > downloadsAtStart) return { state: 'download', waitedMs: Date.now() - startedAt };
      // an attachment the browser downloads itself (its download event above); taken here only when none came
      const fileResponse = navigationResponses.find(entry => isFileResponse(entry) && !takenUrls.has(entry.url)
        && (!isAttachmentResponse(entry) || Date.now() - entry.at > ATTACHMENT_GRACE_MS));
      if (fileResponse) {
        takenUrls.add(fileResponse.url);
        const owner = fileResponse.page ? (this.tabByPage(fileResponse.page) ?? tab) : tab;
        const userAgent = await owner.page.evaluate(() => navigator.userAgent).catch(() => '');
        const taking = takeNavigatedFile({
          url: fileResponse.url, disposition: fileResponse.disposition, accept: Boolean(this.options.acceptClickDownloads),
          maxDownloadBytes: this.maxDownloadBytes, sessionMaxBytes: SETTINGS.downloadSessionBytes, sessionUsedBytes: () => this.downloadBytes,
          store: this.captureStore,
          // the Referer Chrome sent with the navigation, else the page the click was on (as Chrome would send it)
          fetchFile: (url, maxBytes) => guardedFetch(url, { headers: { 'User-Agent': userAgent, ...(fileResponse.referer ? { Referer: fileResponse.referer } : refererHeader(urlBefore, url)) }, maxBytes,
            timeoutMs: navigatedFileFetchTimeoutMs({ actionStartedAt: this.actionStartedAt, actionDeadlineMs: SETTINGS.actionDeadlinesMs.act, now: Date.now() }) }),
        });
        this.downloadsDuringAction?.push(this.recordDownload(owner, taking, fileResponse.url));
        return { state: 'fileResponse', waitedMs: Date.now() - startedAt };
      }
      if (tab.page.isClosed()) break;
      const waitedMs = Date.now() - startedAt;
      if (waitedMs >= waitMs && (waitedMs >= longestWaitMs || !hasPendingMainFrameNavigation(navigationRequests))) break;
      await sleep(CLICK_DOWNLOAD_POLL_MS);
    }
    const newFrameUrls = this.frameUrlsOf(tab).filter(url => !frameUrlsBefore.has(url));
    const waitingPage = tab.navigationId !== navigationBefore || newFrameUrls.length > 0;
    const fileUrl = tab.page.isClosed() ? null : await this.findFileUrlOfWaitingPage(tab, navigationResponses, frameUrlsBefore);
    const unanswered = describeUnansweredClickNavigation(navigationRequests);
    this.event('clickDownloadWait', { tab: tab.id, waitedMs: Date.now() - startedAt, waitingPage, fileUrl: fileUrl ? clip(fileUrl) : null,
      ...(unanswered.pendingUrl ? { pendingUrl: clip(unanswered.pendingUrl) } : {}), ...(unanswered.failedUrl ? { failedUrl: clip(unanswered.failedUrl), failure: unanswered.failure } : {}) });
    return { state: 'none', waitedMs: Date.now() - startedAt, waitingPage, fileUrl, ...unanswered };
  }

  /** The http(s) addresses of the tab's frames other than the main frame */
  frameUrlsOf(tab) {
    if (tab.page.isClosed()) return [];
    return tab.page.frames().filter(frame => frame !== tab.page.mainFrame()).map(frame => frame.url()).filter(url => /^https?:/i.test(url));
  }

  /**
   * The address of the file a waiting page names: a navigation of the click whose address is a file's, else in the
   * frames the click loaded (and the main frame when the click navigated it) a meta refresh or a link to a file.
   *
   * @returns {Promise<string|null>}
   */
  async findFileUrlOfWaitingPage(tab, navigationResponses, frameUrlsBefore) {
    const navigated = navigationResponses.map(entry => entry.url).find(looksLikeFileUrl);
    if (navigated) return navigated;
    const frames = tab.page.frames().filter(frame => frame === tab.page.mainFrame() ? navigationResponses.some(entry => entry.page === tab.page && entry.mainFrame) : !frameUrlsBefore.has(frame.url()));
    for (const frame of frames) {
      const named = await frame.evaluate(() => {
        const found = [];
        const refresh = document.querySelector('meta[http-equiv="refresh" i]')?.getAttribute('content') ?? '';
        const refreshUrl = refresh.match(/url\s*=\s*['"]?([^'"]+)/i)?.[1];
        if (refreshUrl) found.push(new URL(refreshUrl.trim(), document.baseURI).href);
        for (const anchor of document.querySelectorAll('a[href]')) {
          found.push(anchor.href);
          if (found.length > 200) break;
        }
        return found;
      }).catch(() => []);
      const fileUrl = named.find(looksLikeFileUrl);
      if (fileUrl) return fileUrl;
    }
    return null;
  }

  /**
   * @param {string|null} tabId
   * @returns {object|null}
   */
  tab(tabId) {
    return this.tabs.get(tabId ?? this.activeTab) ?? null;
  }

  tabByPage(page) {
    for (const tab of this.tabs.values()) if (tab.page === page) return tab;
    return null;
  }

  countTransfer(bytes) {
    this.transferBytes += bytes;
    if (this.transferBytes > this.limits.maxTransferBytes && !this.closed) {
      this.log('warn', 'session transfer limit', { callerClass: this.callerClass });
      void this.close('transferLimit');
    }
  }

  /**
   * The URL a new window was refused while its page was unknown, for the first tab adopted afterwards that shows no
   * page yet (within 10 s).
   *
   * @param {import('playwright-core').Page} page
   * @returns {string|null}
   */
  takeUnattributedPopupUrl(page) {
    const now = Date.now();
    this.unattributedPopupNavigations = this.unattributedPopupNavigations.filter(entry => now - entry.at < 10_000);
    if (!this.unattributedPopupNavigations.length) return null;
    const url = page.url();
    if (url !== 'about:blank' && !url.startsWith('chrome-error:')) return null;
    return this.unattributedPopupNavigations.shift().url;
  }

  /**
   * The context-level layer: pages without the CDP guard send nothing; every first URL is checked once more. A
   * navigation whose page is not known yet (a new window's first request) is refused too: a route sees only the
   * first URL of a redirect chain, so its hops would pass unchecked. The adopted tab loads the URL again under its
   * CDP guard, which sees every hop.
   */
  async routeLayer(route) {
    const request = route.request();
    let page = null;
    let frameKnown = true;
    try {
      page = request.frame().page();
    } catch {
      frameKnown = false;
    }
    if (!frameKnown) {
      let isNavigation = true;
      try {
        isNavigation = request.isNavigationRequest();
      } catch {
        // unknown: treated as a navigation (refused)
      }
      if (isNavigation) {
        if (request.method() === 'GET') {
          this.unattributedPopupNavigations.push({ url: request.url(), at: Date.now() });
          if (this.unattributedPopupNavigations.length > 10) this.unattributedPopupNavigations.shift();
        }
        this.event('blocked', { url: clip(request.url()), verdict: 'UNGUARDED_WINDOW', layer: 'context' });
        return route.abort('blockedbyclient').catch(() => {});
      }
      // a worker's request has no frame: the address check below still applies
    }
    if (page) {
      const tab = this.tabByPage(page);
      if (!tab || !tab.guarded) {
        try {
          if (request.isNavigationRequest() && request.frame() === page.mainFrame() && request.method() === 'GET') {
            this.pendingPopupUrls.set(page, request.url());
            const popupReferer = request.headers().referer;
            if (popupReferer) this.pendingPopupReferers.set(page, popupReferer);
          }
        } catch {
          // the frame is gone
        }
        return route.abort('blockedbyclient').catch(() => {});
      }
    }
    const verdict = await this.guard.classifyUrl(request.url());
    if (verdict === 'BLOCKED' || verdict === 'UNRESOLVABLE') {
      this.event('blocked', { url: clip(request.url()), verdict, layer: 'context' });
      return route.abort('blockedbyclient').catch(() => {});
    }
    return route.continue().catch(() => {});
  }

  /**
   * The address an answer came from, checked again (Chrome resolved the host itself after the request check). From a
   * private address or another port than 80 / 443: the host is blocked for the session, a document (the tab's page or
   * a frame) is replaced by about:blank so nothing of it reaches a snapshot, and the tab's navigation answers BLOCKED.
   */
  checkAnswerAddress(tab, cdp, event) {
    const { url, remoteIPAddress, remotePort } = event.response ?? {};
    if (this.guard.checkConnectedEndpoint({ url, address: remoteIPAddress, port: remotePort }) !== 'BLOCKED') return;
    const isDocument = event.type === 'Document';
    const isMainDocument = isDocument && event.frameId === tab.mainFrameId;
    if (isMainDocument) tab.nav.blocked = true;
    this.event('blocked', { tab: tab.id, url: clip(url), verdict: 'BLOCKED', layer: 'answer', resourceType: event.type ?? null, frame: isMainDocument ? 'main' : (isDocument ? 'sub' : 'resource') });
    this.log('warn', 'answer from a non-public address', { callerClass: this.callerClass, host: hostOfUrl(url), resourceType: event.type ?? null });
    if (isDocument && event.frameId) cdp.send('Page.navigate', { url: 'about:blank', frameId: event.frameId }).catch(() => {});
  }

  /**
   * Handles one paused request and never leaves it paused, never rejects (an unhandled rejection would end the process
   * with every session): when the handler throws, a request paused at its request stage is failed (the address guard
   * fails closed) and a document response paused at its headers goes on (the download's size watch still caps it).
   */
  async settlePausedRequest(tab, event, cdp = tab.cdp) {
    try {
      await this.onRequestPaused(tab, event, cdp);
    } catch (error) {
      const atResponse = event?.responseStatusCode !== undefined || event?.responseErrorReason !== undefined;
      this.log('warn', 'paused request not handled', { callerClass: this.callerClass, stage: atResponse ? 'response' : 'request', error: String(error?.message ?? error).split('\n')[0] });
      const settle = atResponse
        ? cdp.send('Fetch.continueRequest', { requestId: event?.requestId })
        : cdp.send('Fetch.failRequest', { requestId: event?.requestId, errorReason: 'BlockedByClient' });
      await Promise.resolve(settle).catch(() => {});
    }
  }

  /** The tab's CDP layer: address guard on every request and hop, redirect limit, submission rule. */
  async onRequestPaused(tab, event, cdp = tab.cdp) {
    // a document response paused at its headers (the request stage below ran for it before; only the tab's own session)
    if (event.responseStatusCode !== undefined || event.responseErrorReason !== undefined) return this.onResponsePaused(tab, event);
    const { request, resourceType, frameId, requestId } = event;
    const proceed = () => cdp.send('Fetch.continueRequest', { requestId }).catch(() => {});
    const refuse = () => cdp.send('Fetch.failRequest', { requestId, errorReason: 'BlockedByClient' }).catch(() => {});
    const isMainDocument = resourceType === 'Document' && frameId === tab.mainFrameId;
    const verdict = await this.guard.classifyUrl(request.url);
    if (verdict === 'BLOCKED' || verdict === 'UNRESOLVABLE') {
      if (isMainDocument) {
        if (verdict === 'BLOCKED') tab.nav.blocked = true;
        else tab.nav.unresolvable = true;
      }
      this.event('blocked', { tab: tab.id, url: clip(request.url), verdict, resourceType, frame: isMainDocument ? 'main' : (resourceType === 'Document' ? 'sub' : 'resource') });
      return refuse();
    }
    if (isMainDocument) {
      tab.nav.hops++;
      if (tab.nav.hops > this.limits.maxRedirectHops + 1) {
        tab.nav.tooManyRedirects = true;
        return refuse();
      }
    }
    let body = request.postData ?? null;
    let bodyUnreadable = false;
    if (body === null && Array.isArray(request.postDataEntries) && request.postDataEntries.length) {
      body = request.postDataEntries.map(entry => (entry.bytes ? Buffer.from(entry.bytes, 'base64').toString('utf8') : '')).join('');
    }
    if (body === null && request.hasPostData) {
      try {
        body = (await cdp.send('Network.getRequestPostData', { requestId: event.networkId })).postData ?? null;
      } catch {
        bodyUnreadable = true;
      }
    }
    const contentType = Object.entries(request.headers ?? {}).find(([name]) => name.toLowerCase() === 'content-type')?.[1] ?? null;
    const judgement = judgeRequest({
      method: request.method, url: request.url, isNavigation: resourceType === 'Document', body, bodyUnreadable, contentType,
      topUrl: tab.page.url(), typedTexts: this.typedTexts,
    });
    if (judgement.kind === 'allow') return proceed();
    const signature = submissionSignature({ method: request.method, url: request.url, fields: judgement.fields, typed: judgement.typed });
    if (judgement.kind === 'submission') {
      const release = this.consumeRelease(signature);
      if (release) {
        this.event('released', { tab: tab.id, method: request.method, target: targetOf(request.url) });
        this.releasedDuringAction?.push({ method: request.method, target: targetOf(request.url) });
        return proceed();
      }
    }
    // a page that retries the same request within one action is reported once
    const recent = this.submissions.find(entry => entry.signature === signature && entry.at >= this.actionStartedAt && Date.now() - entry.at < 3000);
    if (!recent) {
      const submission = {
        seq: ++this.submissionSeq, at: Date.now(), signature, kind: judgement.kind, tab: tab.id, method: request.method,
        target: targetOf(request.url), url: clip(request.url), resourceType, frame: frameId === tab.mainFrameId ? 'main' : 'sub',
        fields: judgement.fields, typed: judgement.typed,
        releaseToken: judgement.kind === 'submission' ? this.issueRelease(signature) : null,
        expiresAt: judgement.kind === 'submission' ? new Date(Date.now() + this.limits.releaseTtlMs).toISOString() : null,
      };
      this.submissions.push(submission);
      if (this.submissions.length > 50) this.submissions.shift();
      this.consentPendingUntil = Date.now() + this.limits.idleWithConsentMs;
      this.event(judgement.kind === 'submission' ? 'submissionAborted' : 'requestDropped', {
        tab: tab.id, method: request.method, target: submission.target, resourceType, fields: judgement.fields.map(field => field.name), typed: judgement.typed,
      });
    }
    // Aborted, not BlockedByClient: a blocked navigation would commit Chrome's error page and lose the form; an aborted
    // one leaves the page as it was, so the same action can be repeated with the release
    return cdp.send('Fetch.failRequest', { requestId, errorReason: 'Aborted' }).catch(() => {});
  }

  issueRelease(signature) {
    const token = randomKey();
    this.releases.set(token, { signature, expiresAt: Date.now() + this.limits.releaseTtlMs, armed: false });
    return token;
  }

  armRelease(token) {
    const release = this.releases.get(token);
    if (!release || release.expiresAt < Date.now()) {
      this.releases.delete(token);
      return false;
    }
    release.armed = true;
    return true;
  }

  consumeRelease(signature) {
    for (const [token, release] of this.releases) {
      if (release.armed && release.signature === signature && release.expiresAt >= Date.now()) {
        this.releases.delete(token);
        return release;
      }
    }
    return null;
  }

  disarmReleases() {
    for (const [token, release] of this.releases) {
      if (release.expiresAt < Date.now()) this.releases.delete(token);
      else release.armed = false;
    }
  }

  // ---- snapshots and refs

  async takeSnapshot(tab) {
    const tree = await tab.page.ariaSnapshotJSON({ mode: 'ai', boxes: true, timeout: 15_000 });
    const roots = Array.isArray(tree) ? tree : [tree];
    tab.snapshot = { tree: roots, refs: collectRefs(roots), navigationId: tab.navigationId, lines: flattenLines(roots, tab.page.url()) };
    return tab.snapshot;
  }

  /**
   * @returns {Promise<{locator?: import('playwright-core').Locator, reason?: string}>}
   */
  async resolveRef(tab, ref) {
    const snapshot = tab.snapshot;
    if (!snapshot || snapshot.navigationId !== tab.navigationId || !snapshot.refs.has(ref)) return { reason: 'STALE_REF' };
    const locator = tab.page.locator(`aria-ref=${ref}`);
    const count = await locator.count().catch(() => 0);
    if (count === 0) return { reason: 'STALE_REF' };
    return { locator };
  }

  async pageFacts(tab) {
    const viewportHeight = tab.page.viewportSize()?.height ?? this.options.viewportHeight;
    const hiddenTextChars = await tab.page.evaluate(() => {
      if (!document.body) return 0;
      const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
      let all = 0;
      for (let node = walker.nextNode(); node; node = walker.nextNode()) {
        const parent = node.parentElement?.localName;
        if (parent === 'script' || parent === 'style' || parent === 'noscript' || parent === 'template') continue;
        all += node.textContent.replace(/\s+/g, ' ').trim().length;
      }
      const shown = (document.body.innerText ?? '').replace(/\s+/g, ' ').trim().length;
      return Math.max(0, all - shown);
    }).catch(() => 0);
    return { url: tab.page.url(), title: await tab.page.title().catch(() => ''), viewportHeight, hiddenTextChars };
  }

  async view(tab, { mode, ref = null, find = '', cursor = 0, maxChars = 6000 }) {
    const snapshot = await this.takeSnapshot(tab);
    const facts = await this.pageFacts(tab);
    let root = snapshot.tree;
    if (ref) {
      const node = findByRef(snapshot.tree, ref);
      if (!node) return outcome('STALE_REF');
      root = [node];
    }
    const assetIds = mode === 'text' ? await this.pictureAssetIds(tab, pictureRefs(root)) : null;
    const options = { ...facts, find, cursor, maxChars, assetIds };
    const result = mode === 'interactive' ? interactiveView(root, options) : mode === 'text' ? textView(ref ? root[0] : (findMain(root) ?? root), options) : outlineView(root, options);
    return outcome('OK', { tab: tab.id, url: facts.url, title: facts.title, ...result });
  }

  // ---- actions (each returns a page outcome)

  async navigateAction({ url, tab: tabId, newTab }) {
    let tab;
    if (newTab || this.tabs.size === 0) {
      tab = await this.openTab();
      if (!tab) return outcome('TAB_LIMIT', { message: `at most ${this.limits.maxTabs} tabs` });
    } else {
      tab = this.tab(tabId);
      if (!tab) return outcome('NO_SUCH_TAB');
      this.activeTab = tab.id;
    }
    return this.navigateTab(tab, url);
  }

  /** navigateTabOnce, with the downloads the navigation started in its answer (`downloads[]`, only when there are any) */
  async navigateTab(tab, url) {
    this.downloadsDuringAction = [...this.downloadsOutsideAction];
    this.downloadsOutsideAction = [];
    try {
      const result = await this.navigateTabOnce(tab, url);
      const downloads = await Promise.all(this.downloadsDuringAction);
      return downloads.length ? { ...result, downloads } : result;
    } finally {
      this.downloadsDuringAction = null;
    }
  }

  async navigateTabOnce(tab, url) {
    if (this.navigationCount >= this.limits.maxNavigations) return outcome('LIMIT_REACHED', { message: `at most ${this.limits.maxNavigations} navigations per session` });
    const waitMs = this.lastNavigationAt + this.limits.navigationGapMs - Date.now();
    if (waitMs > 0) await sleep(waitMs);
    this.lastNavigationAt = Date.now();
    tab.nav = { blocked: false, unresolvable: false, hops: 0, tooManyRedirects: false };
    const submissionsBefore = this.submissionSeq;
    this.actionStartedAt = Date.now();
    const page = tab.page;
    let response;
    try {
      response = await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 20_000 });
    } catch (error) {
      const reason = this.navigationStateReason(tab) ?? (this.submissionSeq > submissionsBefore ? 'CONSENT_REQUIRED' : reasonForNavigationError(String(error.message ?? error)));
      this.event('navigate', { tab: tab.id, url: clip(url), reason });
      return outcome(reason, { tab: tab.id, url, ...(reason === 'CONSENT_REQUIRED' ? { submissions: this.submissionsSince(submissionsBefore) } : {}) });
    }
    const stateReason = this.navigationStateReason(tab);
    if (stateReason) {
      this.event('navigate', { tab: tab.id, url: clip(url), reason: stateReason });
      return outcome(stateReason, { tab: tab.id, url });
    }
    await page.waitForLoadState('load', { timeout: 8000 }).catch(() => {});
    await page.waitForLoadState('networkidle', { timeout: 2500 }).catch(() => {});
    const statusCode = response?.status() ?? null;
    const title = await page.title().catch(() => '');
    const html = await page.content().catch(() => '');
    const redirects = [];
    for (let request = response?.request().redirectedFrom(); request; request = request.redirectedFrom()) redirects.unshift(request.url());
    const challengeVendor = detectBotChallenge({ statusCode, headers: response?.headers() ?? {}, title, html });
    if (challengeVendor) {
      this.event('navigate', { tab: tab.id, url: clip(url), finalUrl: clip(page.url()), statusCode, reason: 'BOT_CHALLENGE', challengeVendor });
      return outcome('BOT_CHALLENGE', { tab: tab.id, url, finalUrl: page.url(), statusCode, title, challengeVendor });
    }
    const consent = await new ConsentHandler(page, this.options.cookieBanners, evaluateInMainWorld, true).settle(CONSENT_BUDGET_MS);
    if (consent.action !== 'OFF' && consent.action !== 'NONE') this.event('consent', { tab: tab.id, ...consent });
    this.event('navigate', { tab: tab.id, url: clip(url), finalUrl: clip(page.url()), statusCode, redirects: redirects.map(entry => clip(entry, 200)), reason: 'OK' });
    const snapshot = await this.view(tab, { mode: 'outline', maxChars: 4000 });
    return outcome('OK', { tab: tab.id, url, finalUrl: page.url(), statusCode, title, redirects, consent, snapshot: { mode: snapshot.mode, text: snapshot.text, nextCursor: snapshot.nextCursor } });
  }

  navigationStateReason(tab) {
    if (tab.nav.blocked) return 'BLOCKED';
    if (tab.nav.unresolvable) return 'UNRESOLVABLE';
    if (tab.nav.tooManyRedirects) return 'TOO_MANY_REDIRECTS';
    return null;
  }

  submissionsSince(seq) {
    return this.submissions.filter(entry => entry.seq > seq).map(({ signature, at, ...visible }) => visible);
  }

  async snapshotAction({ tab: tabId, mode, ref, find, cursor, maxChars }) {
    const tab = this.tab(tabId);
    if (!tab) return outcome('NO_SUCH_TAB');
    return this.view(tab, { mode, ref, find, cursor, maxChars });
  }

  async act(request) {
    const tab = this.tab(request.tab);
    if (!tab) return outcome('NO_SUCH_TAB');
    const page = tab.page;
    let locator = null;
    if (request.ref) {
      const resolved = await this.resolveRef(tab, request.ref);
      if (resolved.reason) return outcome(resolved.reason, { tab: tab.id, ref: request.ref });
      locator = resolved.locator;
    }
    if (request.releaseToken && !this.armRelease(request.releaseToken)) return outcome('RELEASE_INVALID', { message: 'the release token is unknown, used or expired' });
    const before = tab.snapshot?.lines ?? (await this.takeSnapshot(tab)).lines;
    const urlBefore = page.url();
    const navigationBefore = tab.navigationId;
    const submissionsBefore = this.submissionSeq;
    this.actionStartedAt = Date.now();
    const dialogsBefore = tab.dialogs.length;
    this.popupsDuringAction = [];
    this.releasedDuringAction = [];
    // the click's uploads (refused before anything happens) and the file choosers it opens
    this.fileChoosersDuringAction = [];
    this.uploadsForClick = null;
    if (request.uploadIds) {
      const refusal = this.uploadRefusal(request.uploadIds);
      if (refusal) {
        this.fileChoosersDuringAction = null;
        return outcome(refusal.reason, { tab: tab.id, ref: request.ref, message: refusal.message });
      }
      this.uploadsForClick = request.uploadIds.map(uploadId => this.uploads.get(uploadId));
    }
    this.downloadsDuringAction = [...this.downloadsOutsideAction];
    this.downloadsOutsideAction = [];
    // the frames before the action (frame addresses the action loaded go into the answer) and, for a click that should
    // download, the navigations of the action (main frame and frames, every tab): a file response becomes the download
    const frameUrlsBefore = new Set(this.frameUrlsOf(tab));
    const expectDownload = request.action === 'click' && request.expectDownload === true;
    const downloadsAtStart = this.downloadsDuringAction.length;
    const navigationResponses = [];
    const onNavigationResponse = response => {
      try {
        if (!response.request().isNavigationRequest()) return;
        const frame = response.frame();
        const headers = response.headers();
        navigationResponses.push({
          url: response.url(), status: response.status(), contentType: headers['content-type'] ?? null,
          disposition: headers['content-disposition'] ?? null, page: frame.page(), mainFrame: frame === frame.page().mainFrame(),
          referer: response.request().headers().referer ?? null, at: Date.now(),
        });
      } catch {
        // a response without a frame (a worker's): no navigation
      }
    };
    // the navigation requests of the action (every tab, main frame or not) and how they ended: a click whose download
    // never began names the address that did not answer or whose request failed
    const navigationRequests = [];
    const navigationRequestEntries = new Map();
    const onNavigationRequest = navigationRequest => {
      try {
        if (!navigationRequest.isNavigationRequest()) return;
        let mainFrame = true;
        try {
          const frame = navigationRequest.frame();
          mainFrame = frame === frame.page().mainFrame();
        } catch {
          // a popup's request before its page is known: a main frame
        }
        const entry = { url: navigationRequest.url(), mainFrame, state: 'pending', failure: null };
        navigationRequests.push(entry);
        navigationRequestEntries.set(navigationRequest, entry);
      } catch {
        // a request without a frame: no navigation
      }
    };
    const onNavigationAnswered = response => {
      const entry = navigationRequestEntries.get(response.request());
      if (entry) entry.state = 'answered';
    };
    const onNavigationFailed = failedRequest => {
      const entry = navigationRequestEntries.get(failedRequest);
      if (entry && entry.state === 'pending') Object.assign(entry, { state: 'failed', failure: failedRequest.failure()?.errorText ?? null });
    };
    if (expectDownload) {
      this.context.on('response', onNavigationResponse);
      this.context.on('request', onNavigationRequest);
      this.context.on('response', onNavigationAnswered);
      this.context.on('requestfailed', onNavigationFailed);
    }
    try {
      return await this.actWithDownloadWatch(request, { tab, page, locator, before, urlBefore, navigationBefore, submissionsBefore, dialogsBefore, frameUrlsBefore, expectDownload, downloadsAtStart, navigationResponses, navigationRequests });
    } finally {
      if (expectDownload) {
        this.context.off('response', onNavigationResponse);
        this.context.off('request', onNavigationRequest);
        this.context.off('response', onNavigationAnswered);
        this.context.off('requestfailed', onNavigationFailed);
      }
    }
  }

  async actWithDownloadWatch(request, { tab, page, locator, before, urlBefore, navigationBefore, submissionsBefore, dialogsBefore, frameUrlsBefore, expectDownload, downloadsAtStart, navigationResponses, navigationRequests }) {
    // a click that only opens an overlay (an ad interstitial) is named in the answer: the layer before, to compare
    const layerBefore = request.action === 'click' ? await readCoveringLayer(page) : null;
    try {
      switch (request.action) {
        case 'click':
          this.event('click', { tab: tab.id, ref: request.ref });
          // a click that should download does not wait for its navigation to commit (a download never commits, a slow
          // file server would turn the click into ACTION_TIMEOUT): the download wait below watches it instead
          await locator.click({ timeout: ACTION_TIMEOUT_MS, ...(expectDownload ? { noWaitAfter: true } : {}) });
          break;
        case 'type': {
          const check = await locator.evaluate(fieldRefusal);
          if (check.reason || PAYMENT_HOSTS.test(check.host ?? '')) {
            const why = check.why ?? `payment provider frame ${check.host}`;
            this.event('typeRefused', { tab: tab.id, ref: request.ref, why });
            return outcome(check.reason ?? 'FIELD_REFUSED', { tab: tab.id, ref: request.ref, message: why });
          }
          this.typedTexts.add(request.text);
          this.event('typed', { tab: tab.id, ref: request.ref, field: clip(check.name, 80), text: request.text });
          await locator.fill(request.text, { timeout: ACTION_TIMEOUT_MS });
          if (request.submit) await locator.press('Enter', { timeout: ACTION_TIMEOUT_MS });
          break;
        }
        case 'select': {
          const offered = await locator.evaluate(element => (element.options ? Array.from(element.options).map(option => ({ value: option.value, label: option.label || option.text })) : null));
          if (!offered) return outcome('NOT_A_FIELD', { tab: tab.id, ref: request.ref, message: 'not a select element' });
          const unknown = request.values.filter(value => !offered.some(option => option.value === value || option.label.trim() === value.trim()));
          if (unknown.length) return outcome('INVALID_OPTION', { tab: tab.id, ref: request.ref, message: `not offered: ${unknown.join(', ')}`, options: offered.slice(0, 50).map(option => option.label) });
          const values = request.values.map(value => offered.find(option => option.value === value || option.label.trim() === value.trim()).value);
          this.event('select', { tab: tab.id, ref: request.ref, values });
          await locator.selectOption(values, { timeout: ACTION_TIMEOUT_MS });
          break;
        }
        case 'press': {
          const key = request.key === 'Space' ? ' ' : request.key;
          this.event('press', { tab: tab.id, ref: request.ref, key: request.key });
          if (locator) await locator.press(key, { timeout: ACTION_TIMEOUT_MS });
          else await page.keyboard.press(key);
          break;
        }
        case 'scroll':
          this.event('scroll', { tab: tab.id, ref: request.ref, direction: request.direction });
          if (locator) await locator.scrollIntoViewIfNeeded({ timeout: ACTION_TIMEOUT_MS });
          else await page.evaluate(direction => {
            if (direction === 'top') window.scrollTo(0, 0);
            else if (direction === 'bottom') window.scrollTo(0, document.documentElement.scrollHeight);
            else window.scrollBy(0, (direction === 'up' ? -0.85 : 0.85) * window.innerHeight);
          }, request.direction);
          break;
        default:
          return outcome('UNKNOWN_ACTION');
      }
    } catch (error) {
      const message = String(error.message ?? error).split('\n')[0];
      if (this.submissionSeq === submissionsBefore) {
        this.disarmReleases();
        this.downloadsOutsideAction.push(...this.downloadsDuringAction);
        this.downloadsDuringAction = null;
        this.fileChoosersDuringAction = null;
        this.uploadsForClick = null;
        return outcome(/Timeout/i.test(message) ? 'ACTION_TIMEOUT' : 'ACTION_FAILED', { tab: tab.id, ref: request.ref, message: clip(message, 200) });
      }
    }
    await this.settleAfterAction(tab, urlBefore, navigationBefore);
    this.disarmReleases();
    // a click that should download: wait for the download to start (a waiting page), or take the file its navigation answered
    const downloadWait = expectDownload ? await this.waitForClickDownload(tab, { downloadsAtStart, navigationResponses, navigationRequests, frameUrlsBefore, navigationBefore, urlBefore }) : null;
    // a download the action started: stored or refused, never silently (each waits for its file, DOWNLOAD_WAIT_MS)
    const downloads = await Promise.all(this.downloadsDuringAction ?? []);
    this.downloadsDuringAction = null;
    // a file chooser the action opened: filled with the click's uploads, or refused with the reason
    const fileChoosers = await Promise.all(this.fileChoosersDuringAction ?? []);
    this.fileChoosersDuringAction = null;
    const uploadsWereGiven = this.uploadsForClick !== null;
    this.uploadsForClick = null;
    const navigated = tab.navigationId !== navigationBefore;
    const submissions = this.submissionsSince(submissionsBefore);
    const facts = await this.pageFacts(tab);
    let changed = '';
    if (request.action === 'scroll') {
      const snapshot = await this.takeSnapshot(tab);
      changed = interactiveView(snapshot.tree, { url: facts.url, viewportHeight: facts.viewportHeight, onlyInView: true, maxChars: 1500 }).text;
    } else {
      const snapshot = await this.takeSnapshot(tab).catch(() => null);
      changed = snapshot ? changedLines(navigated ? [] : before, snapshot.lines, 1500) : '';
    }
    const overlay = request.action === 'click' && !tab.page.isClosed() ? findNewOverlay(layerBefore, await readCoveringLayer(tab.page)) : null;
    // the frames the action loaded (an iframe's waiting page): their addresses, so the caller can name them
    const frameUrls = [...new Set(this.frameUrlsOf(tab).filter(url => !frameUrlsBefore.has(url)))].slice(0, 5).map(url => clip(url, 2048));
    const result = {
      tab: tab.id, url: facts.url, title: facts.title, navigated, changed,
      ...(overlay ? { overlay } : {}),
      ...(frameUrls.length ? { frameUrls } : {}),
      ...(downloadWait ? { downloadWait: {
        ...downloadWait,
        ...(downloadWait.fileUrl ? { fileUrl: clip(downloadWait.fileUrl, 2048) } : {}),
        ...(downloadWait.pendingUrl ? { pendingUrl: clip(downloadWait.pendingUrl, 2048) } : {}),
        ...(downloadWait.failedUrl ? { failedUrl: clip(downloadWait.failedUrl, 2048), failure: clip(String(downloadWait.failure ?? ''), 120) || null } : {}),
      } } : {}),
      newTabs: this.popupsDuringAction, dialogs: tab.dialogs.slice(dialogsBefore), released: this.releasedDuringAction, downloads,
      ...(fileChoosers.length || uploadsWereGiven ? { fileChoosers: fileChoosers.length ? fileChoosers : [{ state: 'none', message: 'the click opened no file chooser; nothing was chosen' }] } : {}),
      ...(request.releaseToken ? { releaseUsed: this.releasedDuringAction.length > 0 } : {}),
    };
    this.popupsDuringAction = null;
    this.releasedDuringAction = null;
    if (submissions.length) return outcome('CONSENT_REQUIRED', { ...result, submissions });
    return outcome('OK', result);
  }

  async settleAfterAction(tab, urlBefore, navigationBefore) {
    await sleep(350);
    const page = tab.page;
    if (tab.navigationId !== navigationBefore || page.url() !== urlBefore) {
      await page.waitForLoadState('domcontentloaded', { timeout: 15_000 }).catch(() => {});
      await page.waitForLoadState('load', { timeout: 5000 }).catch(() => {});
      await new ConsentHandler(page, this.options.cookieBanners, evaluateInMainWorld, true).settle(2500).catch(() => {});
    } else {
      await page.waitForLoadState('networkidle', { timeout: 1200 }).catch(() => {});
    }
  }

  async screenshotAction({ tab: tabId, target, ref, fromY, height, format, quality, marks }) {
    const tab = this.tab(tabId);
    if (!tab) return outcome('NO_SUCH_TAB');
    const page = tab.page;
    if (marks?.length) {
      // marks: the viewport or a part of the page at 640 px width, a frame and label on each picture id or ref
      const { marks: boxes, unmarked } = await this.markBoxes(tab, marks);
      const shot = await withDrawingPage(this.browser, drawPage => captureMarkedScreenshot({ page, cdp: tab.cdp, drawPage, marks: boxes, fromY: target === 'fullPage' ? fromY : null, height: target === 'fullPage' ? height : null }));
      if (Buffer.byteLength(shot.content, 'base64') > MAX_IMAGE_BYTES) return outcome('TOO_LARGE', { tab: tab.id });
      const notInView = boxes.map(mark => mark.label).filter(label => !shot.marked.includes(label));
      return outcome('OK', { tab: tab.id, url: page.url(), content: shot.content, format: 'jpeg', width: shot.width, height: shot.height, fromY: shot.fromY, truncated: false, pageHeight: null, marked: shot.marked, unmarked: [...unmarked, ...notInView] });
    }
    const options = { type: format, animations: 'disabled', caret: 'hide', timeout: 30_000 };
    if (format === 'jpeg') options.quality = quality;
    const viewport = page.viewportSize();
    let image;
    let width = viewport.width;
    let capturedHeight = viewport.height;
    let truncated = false;
    let pageHeight = null;
    if (target === 'element') {
      const resolved = await this.resolveRef(tab, ref);
      if (resolved.reason) return outcome(resolved.reason, { tab: tab.id, ref });
      const box = await resolved.locator.boundingBox().catch(() => null);
      image = await resolved.locator.screenshot(options);
      width = Math.round(box?.width ?? 0);
      capturedHeight = Math.round(box?.height ?? 0);
    } else if (target === 'fullPage') {
      const scrollY = await page.evaluate(() => window.scrollY).catch(() => 0);
      await loadLazyContent(page, Math.min(20_000, fromY + height));
      pageHeight = await page.evaluate(() => Math.max(document.documentElement.scrollHeight, document.body?.scrollHeight ?? 0)).catch(() => viewport.height);
      if (fromY >= pageHeight) return outcome('OUT_OF_RANGE', { tab: tab.id, pageHeight });
      capturedHeight = Math.min(height, pageHeight - fromY);
      truncated = fromY + capturedHeight < pageHeight;
      image = await page.screenshot({ ...options, fullPage: true, clip: { x: 0, y: fromY, width: viewport.width, height: capturedHeight } });
      await page.evaluate(y => window.scrollTo(0, y), scrollY).catch(() => {});
    } else {
      image = await page.screenshot(options);
    }
    if (!image || image.length === 0) return outcome('NO_CONTENT', { tab: tab.id });
    if (image.length > MAX_IMAGE_BYTES) return outcome('TOO_LARGE', { tab: tab.id });
    return outcome('OK', { tab: tab.id, url: page.url(), content: image.toString('base64'), format, width, height: capturedHeight, fromY: target === 'fullPage' ? fromY : 0, truncated, pageHeight });
  }

  async tabsAction({ action, tab: tabId, url }) {
    if (action === 'open') {
      const tab = await this.openTab();
      if (!tab) return outcome('TAB_LIMIT', { message: `at most ${this.limits.maxTabs} tabs`, tabs: await this.tabList() });
      this.event('tabOpened', { tab: tab.id, byPage: false });
      if (url) {
        const navigation = await this.navigateTab(tab, url);
        return { ...navigation, tabs: await this.tabList() };
      }
    } else if (action === 'select') {
      const tab = this.tab(tabId);
      if (!tab) return outcome('NO_SUCH_TAB', { tabs: await this.tabList() });
      this.activeTab = tab.id;
      await tab.page.bringToFront().catch(() => {});
    } else if (action === 'close') {
      const tab = this.tab(tabId);
      if (!tab) return outcome('NO_SUCH_TAB', { tabs: await this.tabList() });
      this.event('tabClosed', { tab: tab.id });
      await tab.page.close().catch(() => {});
      this.tabs.delete(tab.id);
      if (this.activeTab === tab.id) this.activeTab = this.tabs.keys().next().value ?? null;
    }
    return outcome('OK', { tabs: await this.tabList() });
  }

  async tabList() {
    const list = [];
    for (const tab of this.tabs.values()) list.push({ tab: tab.id, url: tab.page.url(), title: clip(await tab.page.title().catch(() => ''), 120), active: tab.id === this.activeTab });
    return list;
  }

  async analyseAction({ tab: tabId, name, ref, properties, kinds, parts, images, maxFileBytes }) {
    const tab = this.tab(tabId);
    if (!tab) return outcome('NO_SUCH_TAB');
    if (tab.page.url() === 'about:blank') return outcome('NO_PAGE', { message: 'navigate first' });
    let locator = null;
    if (ref) {
      const resolved = await this.resolveRef(tab, ref);
      if (resolved.reason) return outcome(resolved.reason, { tab: tab.id, ref });
      locator = resolved.locator;
    }
    this.event('analyse', { tab: tab.id, name, ref });
    if (name === 'design') {
      const scopePath = locator ? await locator.evaluate(element => {
        const parts = [];
        for (let current = element; current && current !== document.documentElement; current = current.parentElement) {
          const parent = current.parentElement;
          if (!parent) break;
          parts.unshift(`${current.localName}:nth-child(${Array.prototype.indexOf.call(parent.children, current) + 1})`);
        }
        return ['html', ...parts].join(' > ');
      }) : null;
      const result = await extractDesign({ page: tab.page, cdp: tab.cdp, mainFrameId: tab.mainFrameId, scopePath });
      if (result.reason !== 'OK') return outcome(result.reason, { tab: tab.id });
      return outcome('OK', { tab: tab.id, url: tab.page.url(), tokens: result.tokens, summary: result.summary });
    }
    if (name === 'inspect') {
      const result = await inspectElement({ page: tab.page, cdp: tab.cdp, locator, properties });
      return { tab: tab.id, url: tab.page.url(), ...result };
    }
    const userAgent = await tab.page.evaluate(() => navigator.userAgent).catch(() => '');
    const responseBody = async url => {
      const entry = tab.responses.get(url);
      if (!entry) return null;
      const body = await tab.cdp.send('Network.getResponseBody', { requestId: entry.requestId }).catch(() => null);
      if (!body) return null;
      return { body: Buffer.from(body.body, body.base64Encoded ? 'base64' : 'utf8'), mimeType: entry.mimeType };
    };
    if (name === 'capture') {
      const captured = await capturePage({ page: tab.page, cdp: tab.cdp, mainFrameId: tab.mainFrameId, responses: tab.responses, responseBody, store: this.captureStore, parts, images, userAgent, maxFileBytes: capRequested(maxFileBytes, SETTINGS.assetMaxFileBytes) });
      this.event('pageCaptured', { tab: tab.id, url: clip(tab.page.url(), 200), captureId: captured.captureId, files: captured.files.length, held: captured.files.filter(file => file.held).length, skipped: captured.skipped.length });
      return { tab: tab.id, url: tab.page.url(), ...captured };
    }
    const result = await exportAssets({ page: tab.page, cdp: tab.cdp, mainFrameId: tab.mainFrameId, kinds, userAgent, responseBody, maxFileBytes: capRequested(maxFileBytes, SETTINGS.assetMaxFileBytes) });
    this.event('assetsExported', { tab: tab.id, files: result.files.map(file => ({ kind: file.kind, name: file.name, size: file.size, sourceUrl: clip(file.sourceUrl, 200) })) });
    return { tab: tab.id, url: tab.page.url(), ...result };
  }

  /** The CSS path of a ref's element (a scope for the design and logo analyses). */
  async pathOfRef(tab, ref) {
    const resolved = await this.resolveRef(tab, ref);
    if (resolved.reason) return { reason: resolved.reason };
    const path = await resolved.locator.evaluate(element => {
      const parts = [];
      for (let current = element; current && current !== document.documentElement; current = current.parentElement) {
        const parent = current.parentElement;
        if (!parent) break;
        parts.unshift(`${current.localName}:nth-child(${Array.prototype.indexOf.call(parent.children, current) + 1})`);
      }
      return ['html', ...parts].join(' > ');
    });
    return { path };
  }

  /** Bytes of a URL from the tab's network buffer, or null. */
  bufferedBody(tab, url) {
    const entry = tab.responses.get(url);
    if (!entry) return Promise.resolve(null);
    return tab.cdp.send('Network.getResponseBody', { requestId: entry.requestId })
      .then(body => ({ body: Buffer.from(body.body, body.base64Encoded ? 'base64' : 'utf8'), mimeType: entry.mimeType }))
      .catch(() => null);
  }

  /**
   * The asset ids of the pictures of a text snapshot, by ref: each picture's element is asked what it shows, and that
   * key gets its id from the tab's registry (the same id the asset list names).
   *
   * @returns {Promise<Map<string, string>>}
   */
  async pictureAssetIds(tab, refs) {
    const registry = tab.assets.forNavigation(tab.navigationId);
    const ids = new Map();
    await Promise.all(refs.map(async ref => {
      const facts = await tab.page.locator(`aria-ref=${ref}`).first().evaluate(element => {
        const cssPath = node => {
          const parts = [];
          for (let current = node; current && current.nodeType === 1 && current !== document.documentElement; current = current.parentElement) {
            const parent = current.parentElement;
            if (!parent) break;
            parts.unshift(`${current.localName}:nth-child(${Array.prototype.indexOf.call(parent.children, current) + 1})`);
          }
          return ['html', ...parts].join(' > ');
        };
        const absolute = value => {
          try { return value ? new URL(value, document.baseURI).href.split('#')[0] : null; } catch { return null; }
        };
        if (element.localName === 'img') return { kind: 'image', url: absolute(element.currentSrc || element.getAttribute('src')), selector: cssPath(element) };
        const svg = element.localName === 'svg' ? element : null;
        if (svg) return { kind: 'svg', url: null, selector: cssPath(svg) };
        const match = getComputedStyle(element).backgroundImage.match(/url\(\s*(['"]?)(.*?)\1\s*\)/);
        return match ? { kind: 'background', url: absolute(match[2]), selector: cssPath(element) } : null;
      }, undefined, { timeout: 2000 }).catch(() => null);
      if (!facts || (facts.kind !== 'svg' && !facts.url)) return;
      const key = assetKeyOf(facts);
      ids.set(ref, registry.idFor(key, { kind: facts.kind, url: facts.url, selector: facts.selector }));
      registry.noteRef(key, ref);
    }));
    return ids;
  }

  /** The whole rendered page as the files of one folder (lib/analysis/page-snapshot.mjs); bytes via `files`. */
  async pageSnapshotAction({ tab: tabId, maxBytes }) {
    const tab = this.tab(tabId);
    if (!tab) return outcome('NO_SUCH_TAB');
    if (tab.page.url() === 'about:blank') return outcome('NO_PAGE', { message: 'navigate first' });
    const registry = tab.assets.forNavigation(tab.navigationId);
    const result = await snapshotPage({
      page: tab.page, store: this.captureStore, responses: tab.responses, responseBody: url => this.bufferedBody(tab, url),
      maxBytes: capRequested(maxBytes, CAPTURE_STORE_BYTES),
      referencesOf: url => {
        const key = `url:${url}`;
        return { ref: registry.refByKey.get(key) ?? null, assetId: registry.idByKey.get(key) ?? null };
      },
    });
    this.event('pageSnapshot', { tab: tab.id, url: clip(tab.page.url(), 200), captureId: result.captureId, files: result.files.length, skipped: result.skipped.length, heldBytes: result.heldBytes });
    return outcome('OK', { tab: tab.id, url: tab.page.url(), ...result });
  }

  /** The page's assets, one by one with ids, paged. */
  async assetsAction({ tab: tabId, kinds, cursor, limit }) {
    const tab = this.tab(tabId);
    if (!tab) return outcome('NO_SUCH_TAB');
    if (tab.page.url() === 'about:blank') return outcome('NO_PAGE', { message: 'navigate first' });
    const registry = tab.assets.forNavigation(tab.navigationId);
    const pageAssets = await tab.page.evaluate(collectAssetsInPage, { maxElements: 20_000 });
    const all = buildAssetList(pageAssets, tab.responses, registry);
    return outcome('OK', { tab: tab.id, url: tab.page.url(), ...pageAssetList(all, { kinds, cursor, limit }) });
  }

  /**
   * Single assets by id or ref, as source, svg or png (lib/analysis/asset-save.mjs); bytes via `files`. An id of the
   * picture list (`a5`, `a5#2`) is saved from its place: while the place still shows the listed file, as the element
   * shows it; when the page swapped or moved it (a carousel, a lazy loader), the listed file is taken from the network
   * buffer or fetched again (guarded, also its largest srcset candidate), else MOVED.
   */
  async saveAssetsAction({ tab: tabId, ids, ref, form, maxFileBytes }) {
    const tab = this.tab(tabId);
    if (!tab) return outcome('NO_SUCH_TAB');
    if (tab.page.url() === 'about:blank') return outcome('NO_PAGE', { message: 'navigate first' });
    const registry = tab.assets.forNavigation(tab.navigationId);
    const pictureList = tab.pictureList?.navigationId === tab.navigationId ? tab.pictureList : null;
    const cap = capRequested(maxFileBytes, SETTINGS.assetMaxFileBytes);
    const targets = [];
    if (ref) {
      const resolved = await this.resolveRef(tab, ref);
      targets.push(resolved.reason ? { label: ref, ref, reason: resolved.reason } : { label: ref, ref, locator: resolved.locator.first() });
    }
    for (const id of ids ?? []) {
      const label = id.replace('#', '-');
      const entry = registry.entry(assetIdOfOccurrence(id));
      const place = pictureList?.byId.get(id) ?? null;
      if (!entry || (id.includes('#') && !place)) {
        targets.push({ label, assetId: id, reason: 'NOT_FOUND' });
        continue;
      }
      if (!place || !place.url || !place.selector) {
        targets.push({ label, assetId: id, entry });
        continue;
      }
      const locator = tab.page.locator(locatorSelectorOf(place.selector)).first();
      const facts = await locator.evaluate(elementPictureFactsInPage, undefined, { timeout: 3000 }).catch(() => null);
      const liveUrls = facts ? [facts.currentSrc, facts.src, facts.background, facts.poster].filter(Boolean).map(url => normalizeFileUrl(url) ?? url) : [];
      if (liveUrls.includes(normalizeFileUrl(place.url) ?? place.url)) {
        targets.push({ label, assetId: id, locator, entry: { ...entry, selector: null, pseudo: place.pseudo ?? entry.pseudo ?? null } });
        continue;
      }
      // the place shows another file now: the listed one, never what took its place
      targets.push({ label, assetId: id, remembered: true, urls: [place.largestUrl, place.url].filter(Boolean), entry: { ...entry, selector: null } });
    }
    const userAgent = await tab.page.evaluate(() => navigator.userAgent).catch(() => '');
    const fetchRemembered = async url => {
      const fetched = await guardedFetch(url, { headers: { 'User-Agent': userAgent, ...refererHeader(tab.page.url(), url) }, maxBytes: cap, timeoutMs: 10_000 });
      if (fetched.reason !== 'OK') return null;
      return { body: fetched.body, mimeType: (fetched.contentType ?? 'application/octet-stream').split(';')[0] };
    };
    const result = await saveAssets({ page: tab.page, targets, form, responseBody: url => this.bufferedBody(tab, url), fetchRemembered, store: this.captureStore, maxFileBytes: cap });
    this.event('assetsSaved', { tab: tab.id, form, files: result.files.length, skipped: result.skipped.length });
    return outcome('OK', { tab: tab.id, url: tab.page.url(), ...result });
  }

  /**
   * Every picture of the page with its context (lib/analysis/picture-context.mjs), in page order, after one scroll
   * through the page for lazy pictures (a second, slower one when placeholders remain). `ref` narrows the list to one
   * element. Counts what was not read: below minSize, collapsed or hidden, iframes, a page that grew while scrolling,
   * a layer that covers the page. The list is kept for markPictures and for saves by place until the tab navigates.
   */
  async picturesAction({ tab: tabId, kinds, minSize, ref }) {
    const tab = this.tab(tabId);
    if (!tab) return outcome('NO_SUCH_TAB');
    if (tab.page.url() === 'about:blank') return outcome('NO_PAGE', { message: 'navigate first' });
    const startedAt = Date.now();
    const budgetEndsAt = startedAt + SETTINGS.picturesBudgetMs;
    let scopePath = null;
    if (ref) {
      const scope = await this.pathOfRef(tab, ref);
      if (scope.reason) return outcome(scope.reason, { tab: tab.id, ref });
      scopePath = scope.path;
    }
    const page = tab.page;
    const heightOf = () => page.evaluate(() => Math.max(document.documentElement.scrollHeight, document.body?.scrollHeight ?? 0)).catch(() => 0);
    const heightBefore = await heightOf();
    const cover = await readCoveringLayer(page);
    await loadLazyContent(page, 30_000);
    const placeholders = await page.evaluate(() => [...document.images].filter(image => (image.currentSrc || image.src || '').startsWith('data:') && [...image.attributes].some(attribute => /^data-(lazy-)?(src|srcset|original)$/.test(attribute.name))).length).catch(() => 0);
    if (placeholders > 0 && Date.now() < budgetEndsAt - 20_000) await loadLazyContent(page, 30_000, { stepMs: 350, maxMs: 8000 });
    const heightAfter = await heightOf();
    const registry = tab.assets.forNavigation(tab.navigationId);
    const pageAssets = [...await page.evaluate(collectAssetsInPage, { maxElements: 20_000 }), ...await page.evaluate(collectShadowPicturesInPage, { maxHosts: 2000 }).catch(() => [])];
    const placeholderSelectors = pageAssets.filter(asset => asset.kind === 'image' && String(asset.url ?? '').startsWith('data:') && !asset.selector.includes('>>>')).map(asset => asset.selector);
    if (placeholderSelectors.length) {
      const lazyAddresses = await page.evaluate(readLazyAddressesInPage, { selectors: placeholderSelectors }).catch(() => ({}));
      for (const asset of pageAssets) {
        if (lazyAddresses[asset.selector]) Object.assign(asset, { url: lazyAddresses[asset.selector], lazy: true });
      }
    }
    const { candidates, belowMinSize } = selectPictureCandidates(pageAssets, { kinds, minSize });
    const read = await page.evaluate(readPictureContextInPage, {
      candidates: candidates.map(asset => ({ selector: asset.selector, kind: asset.kind, url: asset.url ?? null, alt: asset.alt ?? null })),
      scopePath, limits: CONTEXT_LIMITS, stackOverlap: STACK_OVERLAP, maxLayers: MAX_STACK_LAYERS,
    });
    const entries = buildPictureEntries(candidates, read.pictures, tab.responses, registry);
    tab.pictureList = { navigationId: tab.navigationId, byId: new Map(entries.map(entry => [entry.id, entry])) };
    const pictures = entries.slice(0, MAX_LISTED_PICTURES).map(({ selector, pseudo, cardBox, assetId, ...entry }) => entry);
    const notRead = {
      belowMinSize, collapsed: read.collapsed, iframes: read.iframes, notListed: Math.max(0, entries.length - MAX_LISTED_PICTURES),
      ...(heightAfter > heightBefore + 200 ? { pageGrew: { fromHeight: heightBefore, toHeight: heightAfter } } : {}),
      ...(cover ? { coveredBy: { kind: cover.kind, tag: cover.tag, id: cover.id } } : {}),
    };
    this.event('pictures', { tab: tab.id, pictures: entries.length, candidates: candidates.length, readMs: Date.now() - startedAt, ...notRead });
    return outcome('OK', { tab: tab.id, url: page.url(), pictures, noPictureCards: read.noPictureCards, total: entries.length, notRead, pageHeight: heightAfter, readMs: Date.now() - startedAt });
  }

  /**
   * One picture of listed pictures (ids of the last `pictures` list of this page, in the asked order): `sheet` = a
   * tile per picture from the file the tab loaded; `crop` = each picture's card as painted; `page` = their page area
   * viewport by viewport at half scale with a frame and the id on each (not while a layer covers the page). Drawn in a
   * blank page of its own. What does not fit is named in `notMarked`.
   */
  async markPicturesAction({ tab: tabId, ids, picture }) {
    const tab = this.tab(tabId);
    if (!tab) return outcome('NO_SUCH_TAB');
    if (tab.page.url() === 'about:blank') return outcome('NO_PAGE', { message: 'navigate first' });
    const pictureList = tab.pictureList?.navigationId === tab.navigationId ? tab.pictureList : null;
    if (!pictureList) return outcome('NOT_LISTED', { tab: tab.id, message: 'list the pictures of this page first (pictures)' });
    const startedAt = Date.now();
    const unknown = ids.filter(id => !pictureList.byId.has(id));
    const { marked, area } = selectMarkArea(ids.filter(id => pictureList.byId.has(id)).map(id => pictureList.byId.get(id)), { picture });
    let made = null;
    let skipped = null;
    if (picture === 'page' && area) {
      const cover = await readCoveringLayer(tab.page);
      if (cover) skipped = 'covered';
      else made = await withDrawingPage(this.browser, drawPage => captureMarkedPagePicture({ page: tab.page, cdp: tab.cdp, drawPage, shown: marked, area }));
    } else if (picture === 'sheet') {
      made = await withDrawingPage(this.browser, drawPage => buildPictureSheet({ page: tab.page, drawPage, shown: marked, responseBody: url => this.bufferedBody(tab, url) }));
    } else if (picture === 'crop') {
      made = await withDrawingPage(this.browser, drawPage => buildCropPicture({ page: tab.page, cdp: tab.cdp, drawPage, shown: marked }));
    }
    if (made && Buffer.byteLength(made.content, 'base64') > MAX_IMAGE_BYTES) return outcome('TOO_LARGE', { tab: tab.id });
    const markedIds = made ? marked.filter(entry => entry.inPicture).map(entry => entry.id) : [];
    const notMarked = marked.filter(entry => !made || !entry.inPicture).map(entry => ({ id: entry.id, why: skipped ?? (entry.offScreen && picture !== 'sheet' ? 'offScreen' : 'noRoom') }));
    this.event('picturesMarked', { tab: tab.id, picture, marked: markedIds.length, notMarked: notMarked.length, unknown: unknown.length, viewports: made?.viewports ?? null, waitedMs: made?.waitedMs ?? null, markMs: Date.now() - startedAt });
    return outcome('OK', { tab: tab.id, url: tab.page.url(), picture: made ? { mode: picture, ...made } : null, ...(skipped ? { skipped } : {}), marked: markedIds, notMarked, unknown, markMs: Date.now() - startedAt });
  }

  /**
   * The page boxes (page coordinates) of marks: picture ids of the last list (`a5`, `a5#2`), asset ids, refs.
   *
   * @returns {Promise<{marks: {label: string, box: object}[], unmarked: string[]}>}
   */
  async markBoxes(tab, labels) {
    const pictureList = tab.pictureList?.navigationId === tab.navigationId ? tab.pictureList : null;
    const registry = tab.assets.forNavigation(tab.navigationId);
    const scroll = await tab.page.evaluate(() => ({ x: window.scrollX, y: window.scrollY })).catch(() => ({ x: 0, y: 0 }));
    const marks = [];
    const unmarked = [];
    for (const label of labels) {
      let locator = null;
      if (/^a\d/.test(label)) {
        const selector = pictureList?.byId.get(label)?.selector ?? registry.entry(assetIdOfOccurrence(label))?.selector ?? null;
        if (selector) locator = tab.page.locator(locatorSelectorOf(selector)).first();
      } else {
        const resolved = await this.resolveRef(tab, label);
        if (!resolved.reason) locator = resolved.locator.first();
      }
      const box = locator ? await locator.boundingBox({ timeout: 2000 }).catch(() => null) : null;
      if (!box || box.width < 1 || box.height < 1) {
        unmarked.push(label);
        continue;
      }
      marks.push({ label, box: { x: box.x + scroll.x, y: box.y + scroll.y, width: box.width, height: box.height } });
    }
    return { marks, unmarked };
  }

  /**
   * The logo: up to 5 candidates with confidence and a contact sheet (`logo-candidates.png`), or the files of one
   * candidate (`candidate`: its number in the list). `ref` narrows the search to that element. Bytes via `files`.
   */
  async logoAction({ tab: tabId, ref, candidate, maxFileBytes }) {
    const tab = this.tab(tabId);
    if (!tab) return outcome('NO_SUCH_TAB');
    if (tab.page.url() === 'about:blank') return outcome('NO_PAGE', { message: 'navigate first' });
    let scopePath = null;
    if (ref) {
      const scope = await this.pathOfRef(tab, ref);
      if (scope.reason) return outcome(scope.reason, { tab: tab.id, ref });
      scopePath = scope.path;
    }
    const ranking = await findLogoCandidates(tab.page, scopePath);
    if (ranking.reason !== 'OK') return outcome(ranking.reason, { tab: tab.id });
    const cap = capRequested(maxFileBytes, SETTINGS.assetMaxFileBytes);
    const userAgent = await tab.page.evaluate(() => navigator.userAgent).catch(() => '');
    // a declared picture or icon the page did not load: the guarded fetch, capped
    const fetchBytes = async (url, maxBytes = cap) => {
      const limit = Math.min(maxBytes, cap);
      const buffered = await this.bufferedBody(tab, url);
      if (buffered) return buffered.body.length > limit ? { reason: 'TOO_LARGE' } : buffered;
      const fetched = await guardedFetch(url, { headers: { 'User-Agent': userAgent, ...refererHeader(tab.page.url(), url) }, maxBytes: limit, timeoutMs: 10_000 });
      if (fetched.reason !== 'OK') return { reason: fetched.reason };
      return { body: fetched.body, mimeType: (fetched.contentType ?? 'application/octet-stream').split(';')[0] };
    };
    const captureId = this.captureStore.begin('save');
    const files = [];
    const skipped = [];
    let fileSequence = 0;
    const hold = (name, bytes, facts) => {
      const fileId = `f${++fileSequence}`;
      const held = this.captureStore.hold(fileId, bytes, captureId);
      if (held.held) files.push({ fileId, name, size: held.size, sha256: held.sha256, held: true, ...facts });
      else skipped.push({ name, reason: 'CAPTURE_STORE_FULL' });
    };
    const candidates = ranking.candidates.map(describeLogoCandidate);
    let chosen = null;
    if (candidate) {
      const picked = ranking.candidates[candidate - 1];
      if (!picked) return outcome('NOT_FOUND', { tab: tab.id, message: `there are ${ranking.candidates.length} candidates`, candidates, decision: ranking.decision });
      chosen = describeLogoCandidate(picked);
      const exported = await exportLogoCandidate({ page: tab.page, candidate: picked, fetchBytes });
      for (const file of exported.files) {
        const { content, kind, size, name, ...facts } = file;
        hold(name, Buffer.from(content, 'base64'), { ...facts, candidate });
      }
      skipped.push(...exported.skipped);
    } else {
      const sheet = await buildLogoContactSheet({ page: tab.page, candidates: ranking.candidates, fetchBytes });
      if (sheet) hold('logo-candidates.png', sheet, { mimeType: 'image/png', sourceUrl: tab.page.url(), preview: true });
      else if (ranking.candidates.length) skipped.push({ name: 'logo-candidates.png', reason: 'PREVIEW_FAILED' });
    }
    this.event('logo', { tab: tab.id, candidates: candidates.length, decision: ranking.decision, candidate: candidate ?? null });
    return outcome('OK', { tab: tab.id, url: tab.page.url(), candidates, decision: ranking.decision, margin: ranking.margin, chosen, captureId, files, skipped });
  }

  /** The held bytes of the last capture, one packet per call (`remaining` names what the next call gets). */
  filesAction({ captureId, fileIds }) {
    const packet = this.captureStore.packet(captureId, fileIds);
    if (packet.reason !== 'OK') return outcome(packet.reason, { captureId, message: 'the capture was replaced or the session closed: capture the page again' });
    return outcome('OK', { captureId, ...packet });
  }

  logAction({ since }) {
    const events = this.events.filter(entry => entry.seq > since);
    return outcome('OK', { events, nextSeq: this.eventSeq, open: !this.closed, navigations: this.navigationCount, transferBytes: this.transferBytes, createdAt: new Date(this.createdAt).toISOString() });
  }

  // ---- file uploads (a session opened with allowFileUploads; the caller chooses the files, never the page)

  /**
   * One part of a file for a later click's file chooser.
   *
   * @param {{uploadId: string|null, name?: string, mimeType?: string, content: string, offset: number, final: boolean}} request
   */
  uploadAction(request) {
    if (!this.options.allowFileUploads) return outcome('UPLOADS_OFF', { message: 'this session takes no file uploads (the host did not switch them on)' });
    const bytes = Buffer.from(request.content, 'base64');
    let upload;
    let uploadId = request.uploadId;
    if (uploadId) {
      upload = this.uploads.get(uploadId);
      if (!upload) return outcome('UPLOAD_UNKNOWN', { uploadId, message: 'no such upload in this session' });
      if (upload.complete) return outcome('UPLOAD_COMPLETE', { uploadId, message: 'the upload is complete already' });
      if (request.offset !== upload.size) return outcome('UPLOAD_OFFSET', { uploadId, size: upload.size, message: `the next part starts at ${upload.size}` });
    } else {
      uploadId = `u${++this.uploadSeq}`;
      upload = { name: request.name, mimeType: request.mimeType, parts: [], size: 0, complete: false };
      this.uploads.set(uploadId, upload);
    }
    if (upload.size + bytes.length > SETTINGS.uploadMaxBytes || this.uploadBytes + bytes.length > SETTINGS.uploadSessionBytes) {
      this.uploadBytes -= upload.size;
      this.uploads.delete(uploadId);
      this.event('uploadRefused', { uploadId, name: upload.name, why: 'TOO_LARGE' });
      return outcome('TOO_LARGE', { uploadId, message: `an upload may have at most ${SETTINGS.uploadMaxBytes} bytes, the session's uploads ${SETTINGS.uploadSessionBytes}` });
    }
    upload.parts.push(bytes);
    upload.size += bytes.length;
    this.uploadBytes += bytes.length;
    upload.complete = request.final;
    if (upload.complete) this.event('uploadReceived', { uploadId, name: upload.name, size: upload.size });
    return outcome('OK', { uploadId, name: upload.name, size: upload.size, complete: upload.complete });
  }

  /**
   * @param {string[]} uploadIds
   * @returns {{reason: string, message: string}|null}
   */
  uploadRefusal(uploadIds) {
    if (!this.options.allowFileUploads) return { reason: 'UPLOADS_OFF', message: 'this session takes no file uploads (the host did not switch them on)' };
    const missing = uploadIds.filter(uploadId => !this.uploads.get(uploadId)?.complete);
    return missing.length ? { reason: 'UPLOAD_UNKNOWN', message: `not uploaded completely: ${missing.join(', ')}` } : null;
  }

  /**
   * A file chooser during an action: filled with the click's complete uploads (their names count as typed text, so a
   * request that carries them needs the operator's yes), else refused with the reason.
   */
  async onFileChooser(tabId, fileChooser) {
    const uploads = this.uploadsForClick;
    if (!this.options.allowFileUploads || !uploads) {
      const reason = this.options.allowFileUploads ? 'NO_FILES' : 'UPLOADS_OFF';
      this.event('fileUploadRefused', { tab: tabId, why: reason });
      return { state: 'refused', reason, message: reason === 'UPLOADS_OFF' ? 'file uploads are switched off for this session' : 'the click named no files to choose' };
    }
    const chosen = fileChooser.isMultiple() ? uploads : uploads.slice(0, 1);
    try {
      await fileChooser.setFiles(chosen.map(upload => ({ name: upload.name, mimeType: upload.mimeType, buffer: Buffer.concat(upload.parts) })));
    } catch (error) {
      return { state: 'refused', reason: 'CHOOSER_FAILED', message: clip(String(error.message ?? error).split('\n')[0], 200) };
    }
    for (const upload of chosen) this.typedTexts.add(upload.name);
    this.event('fileUploadChosen', { tab: tabId, files: chosen.map(upload => upload.name) });
    return { state: 'filled', files: chosen.map(upload => ({ name: upload.name, size: upload.size })), ...(chosen.length < uploads.length ? { message: 'the field takes one file; only the first was chosen' } : {}) };
  }

  limitsView() {
    return {
      maxTabs: this.limits.maxTabs, idleSeconds: this.limits.idleMs / 1000, idleWithConsentSeconds: this.limits.idleWithConsentMs / 1000,
      maxSeconds: this.limits.maxAgeMs / 1000, maxNavigations: this.limits.maxNavigations, maxTransferBytes: this.limits.maxTransferBytes,
      maxTypedChars: SETTINGS.maxTypedChars,
      captureStoreBytes: this.captureStore.maxBytes, assetMaxFileBytes: SETTINGS.assetMaxFileBytes,
      acceptClickDownloads: Boolean(this.options.acceptClickDownloads), maxDownloadBytes: this.maxDownloadBytes,
      downloadSessionBytes: SETTINGS.downloadSessionBytes,
      allowFileUploads: Boolean(this.options.allowFileUploads), uploadMaxBytes: SETTINGS.uploadMaxBytes,
      uploadSessionBytes: SETTINGS.uploadSessionBytes, uploadMaxFilesPerClick: SETTINGS.uploadMaxFilesPerClick,
      snapshotMaxChars: SETTINGS.snapshotMaxChars,
    };
  }
}

const findMain = tree => {
  let main = null;
  const visit = node => {
    if (main || !node || typeof node !== 'object') return;
    if (node.role === 'main') { main = node; return; }
    (node.children ?? []).forEach(visit);
  };
  tree.forEach(visit);
  return main;
};
