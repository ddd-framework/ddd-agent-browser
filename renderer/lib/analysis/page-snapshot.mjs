// snapshotPage: the whole rendered page as the files of one folder, for the caller to store as they are:
//   index.html     the rendered DOM, references to stored files rewritten to local relative paths, the others made
//                  absolute; inert (a policy without scripts, script elements as text/plain, no event attributes)
//   screenshot.png the full page (above 16,000 px in parts screenshot-01.png, …)
//   css/ img/ svg/ fonts/ js/ data/ media/ html/ other/   every body of the tab's network buffer, inline SVGs as files
//   manifest.json  per file: path, url, mime, size, status, role, used by (selector, ref, asset id)
// Bytes come only from what the page loaded (the network buffer) or are made here: nothing new leaves the renderer.
// Within the cap the files are stored in a fixed priority (snapshot-select.mjs); what is left out is listed in the
// manifest and the answer (`skipped: "cap"`), never cut silently. The answer carries no bytes: the caller takes them
// with the `files` action (one capture of kind `page`).
import { loadLazyContent, MAX_SCREENSHOT_HEIGHT } from './capture.mjs';
import { normalizeFileUrl } from './capture-select.mjs';
import { MANIFEST_RESERVE_BYTES, assignLocalPaths, buildSnapshotManifest, categorizeResponse, rewriteCssReferences, selectWithinCap } from './snapshot-select.mjs';
import { sanitizeSvg } from './svg.mjs';
import { CONSENT_STYLE_MARKER } from '../consent.mjs';

/** Height of one screenshot file of the snapshot. */
export const SNAPSHOT_SCREENSHOT_PART_HEIGHT = 16_000;

/**
 * Runs in the page: which elements use which address, and the inline SVGs. Self-contained (serialized into the page).
 *
 * @param {{maxSvgs: number}} options
 */
export function collectSnapshotUsesInPage({ maxSvgs = 300 }) {
  const absolute = value => {
    try { return value ? new URL(value, document.baseURI).href.split('#')[0] : null; } catch { return null; }
  };
  const cssPath = element => {
    const parts = [];
    for (let current = element; current && current.nodeType === 1 && current !== document.documentElement; current = current.parentElement) {
      const parent = current.parentElement;
      if (!parent) break;
      parts.unshift(`${current.localName}:nth-child(${Array.prototype.indexOf.call(parent.children, current) + 1})`);
    }
    return ['html', ...parts].join(' > ');
  };
  const uses = {};
  const use = (url, element, as) => {
    const key = absolute(url);
    if (!key || !/^https?:/.test(key)) return;
    const list = uses[key] ?? (uses[key] = []);
    if (list.length < 5) list.push({ selector: cssPath(element), as });
  };
  const srcsetUrls = value => String(value ?? '').split(/,(?=\s*\S)/).map(entry => entry.trim().split(/\s+/)[0]).filter(Boolean);
  for (const element of document.querySelectorAll('img, source, video, audio, iframe, embed, object, script[src], link[href], input[type="image"]')) {
    for (const attribute of ['src', 'href', 'poster', 'data']) if (element.hasAttribute(attribute)) use(element.getAttribute(attribute), element, element.localName);
    for (const url of srcsetUrls(element.getAttribute('srcset'))) use(url, element, `${element.localName} srcset`);
    if (element.localName === 'img' && element.currentSrc) use(element.currentSrc, element, 'img');
  }
  let visited = 0;
  for (const element of document.querySelectorAll('body *')) {
    if (++visited > 20_000) break;
    for (const pseudo of [null, '::before', '::after']) {
      const value = getComputedStyle(element, pseudo).backgroundImage;
      if (!value || value === 'none') continue;
      for (const match of value.matchAll(/url\(\s*(['"]?)(.*?)\1\s*\)/g)) use(match[2], element, pseudo ? `background ${pseudo}` : 'background');
    }
  }
  const svgs = [];
  for (const svg of document.querySelectorAll('svg')) {
    if (svg.parentElement?.closest('svg')) continue;
    if (svgs.length >= maxSvgs) break;
    const markup = svg.outerHTML;
    if (markup.length > 2_000_000) continue;
    svgs.push({ selector: cssPath(svg), markup, label: svg.getAttribute('aria-label') ?? svg.querySelector('title')?.textContent ?? null });
  }
  return {
    uses, svgs, title: document.title ?? '',
    pageHeight: Math.max(document.documentElement.scrollHeight, document.body?.scrollHeight ?? 0),
  };
}

/**
 * Runs in the page: the rendered DOM as inert HTML with local references. Self-contained.
 *
 * @param {{pathByUrl: Record<string, string>}} input stored files: URL without fragment → path in the folder
 * @returns {string}
 */
export function serializeSnapshotDomInPage({ pathByUrl, ownStyleMarker = null }) {
  const resolve = value => {
    if (value === null || value === undefined) return value;
    const trimmed = String(value).trim();
    if (trimmed === '' || /^(data:|#|about:|mailto:|tel:)/i.test(trimmed)) return value;
    if (/^javascript:/i.test(trimmed)) return '#';
    try {
      const absolute = new URL(trimmed, document.baseURI).href;
      const hash = absolute.indexOf('#');
      const withoutFragment = hash >= 0 ? absolute.slice(0, hash) : absolute;
      const stored = pathByUrl[withoutFragment];
      return stored ? stored + (hash >= 0 ? absolute.slice(hash) : '') : absolute;
    } catch {
      return value;
    }
  };
  const rewriteCss = text => String(text).replace(/url\(\s*(['"]?)(.*?)\1\s*\)/g, (whole, quote, reference) => `url(${quote}${resolve(reference)}${quote})`);
  const clone = document.documentElement.cloneNode(true);
  for (const base of clone.querySelectorAll('base')) base.remove();
  // the renderer's own style (the consent fallback) is not the site's
  if (ownStyleMarker) for (const style of clone.querySelectorAll('style')) if ((style.textContent ?? '').startsWith(ownStyleMarker)) style.remove();
  for (const meta of clone.querySelectorAll('meta[http-equiv]')) {
    if (/^(refresh|content-security-policy)$/i.test(meta.getAttribute('http-equiv') ?? '')) meta.remove();
  }
  for (const element of [clone, ...clone.querySelectorAll('*')]) {
    for (const attribute of [...element.attributes]) {
      const name = attribute.name.toLowerCase();
      if (name.startsWith('on')) {
        element.removeAttribute(attribute.name);
        element.setAttribute(`data-snapshot-${name}`, attribute.value);
      } else if (['src', 'href', 'poster', 'data', 'action', 'xlink:href'].includes(name)) {
        element.setAttribute(attribute.name, resolve(attribute.value));
      } else if (name === 'srcset' || name === 'imagesrcset') {
        element.setAttribute(attribute.name, attribute.value.split(/,(?=\s*\S)/).map(entry => {
          const [url, ...descriptor] = entry.trim().split(/\s+/);
          return [resolve(url), ...descriptor].join(' ');
        }).join(', '));
      } else if (name === 'style') {
        element.setAttribute('style', rewriteCss(attribute.value));
      }
    }
    if (element.localName === 'style') element.textContent = rewriteCss(element.textContent ?? '');
    if (element.localName === 'script') {
      if (element.hasAttribute('type')) element.setAttribute('data-snapshot-type', element.getAttribute('type'));
      element.setAttribute('type', 'text/plain');
    }
  }
  const head = clone.querySelector('head') ?? clone.insertBefore(document.createElement('head'), clone.firstChild);
  const policy = document.createElement('meta');
  policy.setAttribute('http-equiv', 'Content-Security-Policy');
  policy.setAttribute('content', "script-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'");
  head.insertBefore(policy, head.firstChild);
  if (!head.querySelector('meta[charset]')) {
    const charset = document.createElement('meta');
    charset.setAttribute('charset', 'utf-8');
    head.insertBefore(charset, head.firstChild);
  }
  return `<!doctype html>\n<!-- page snapshot of ${document.location.href.replace(/--/g, '%2D%2D')}: stored text, inert -->\n${clone.outerHTML}`;
}

/**
 * @param {{page: import('playwright-core').Page, store: import('../session/capture-store.mjs').CaptureStore,
 *   responses: Map<string, {requestId: string, mimeType: string, type: string, status?: number}>,
 *   responseBody: (url: string) => Promise<{body: Buffer, mimeType: string}|null>, maxBytes: number,
 *   referencesOf?: (url: string) => {ref?: string|null, assetId?: string|null}}} target
 * @returns {Promise<object>} {reason, captureId, page, files[{fileId, path, role, mimeType, size, sha256, sourceUrl,
 *   status, held}], skipped[{path, role, sourceUrl, mimeType, size, status, reason}], heldBytes, capBytes}
 */
export const snapshotPage = async ({ page, store, responses, responseBody, maxBytes, referencesOf = () => ({}) }) => {
  const captureId = store.begin('page');
  const capBytes = Math.min(maxBytes, store.freeBytes);
  const pageUrl = page.url();
  const documentUrl = normalizeFileUrl(pageUrl);
  await loadLazyContent(page, MAX_SCREENSHOT_HEIGHT);
  const raw = await page.evaluate(collectSnapshotUsesInPage, { maxSvgs: 300 });
  const notes = [];
  const usedBy = url => (raw.uses[url] ?? []).map(entry => ({ ...entry, ...referencesOf(url) }));

  // the screenshot: one PNG of the whole page, in parts above SNAPSHOT_SCREENSHOT_PART_HEIGHT
  const entries = [];
  const viewport = page.viewportSize();
  const pageHeight = Math.min(raw.pageHeight, MAX_SCREENSHOT_HEIGHT);
  if (raw.pageHeight > MAX_SCREENSHOT_HEIGHT) notes.push(`the screenshot covers the first ${MAX_SCREENSHOT_HEIGHT} px of ${raw.pageHeight} px`);
  if (viewport && pageHeight > 0) {
    const parts = Math.ceil(pageHeight / SNAPSHOT_SCREENSHOT_PART_HEIGHT);
    for (let index = 0; index < parts; index++) {
      const y = index * SNAPSHOT_SCREENSHOT_PART_HEIGHT;
      const height = Math.min(SNAPSHOT_SCREENSHOT_PART_HEIGHT, pageHeight - y);
      const path = parts === 1 ? 'screenshot.png' : `screenshot-${String(index + 1).padStart(2, '0')}.png`;
      const bytes = await page.screenshot({ type: 'png', fullPage: true, clip: { x: 0, y, width: viewport.width, height }, timeout: 60_000, animations: 'disabled', caret: 'hide' }).catch(() => null);
      if (bytes) entries.push({ role: 'screenshot', path, url: pageUrl, mimeType: 'image/png', size: bytes.length, bytes, status: null, usedBy: [], top: y });
      else notes.push(`${path} could not be taken`);
    }
  }

  // every body of the network buffer; the document itself as source.html
  for (const [url, response] of responses) {
    const normalized = normalizeFileUrl(url);
    if (!normalized || normalized.startsWith('data:')) continue;
    const isDocument = normalized === documentUrl;
    const role = isDocument ? 'html' : categorizeResponse({ type: response.type, mimeType: response.mimeType, url });
    const body = await responseBody(url);
    entries.push({
      role, url: normalized, mimeType: body?.mimeType || response.mimeType || null, status: response.status ?? null,
      size: body ? body.body.length : (response.size ?? null), bytes: body?.body ?? null, usedBy: usedBy(normalized),
      ...(isDocument ? { path: 'source.html' } : {}), ...(body ? {} : { skipped: 'notBuffered' }),
    });
  }
  for (const [index, svg] of raw.svgs.entries()) {
    const bytes = Buffer.from(sanitizeSvg(svg.markup), 'utf8');
    entries.push({ role: 'svg', path: `svg/svg-${String(index + 1).padStart(3, '0')}.svg`, url: null, mimeType: 'image/svg+xml', status: null, size: bytes.length, bytes, usedBy: [{ selector: svg.selector, as: 'inline svg' }], label: svg.label });
  }

  // the DOM is first in the order: its size before the rewrite (plus a margin) is reserved for it
  const domEstimate = Buffer.byteLength(await page.content().catch(() => ''), 'utf8');
  const domReserve = Math.ceil(domEstimate * 1.25) + 64_000;
  const withPaths = assignLocalPaths(entries);
  const fitsDom = domReserve + MANIFEST_RESERVE_BYTES <= capBytes;
  const { stored, skipped } = selectWithinCap(withPaths, Math.max(0, capBytes - MANIFEST_RESERVE_BYTES - (fitsDom ? domReserve : 0)));

  const pathByUrl = new Map(stored.filter(entry => entry.url && entry.role !== 'screenshot').map(entry => [entry.url, entry.path]));
  for (const entry of stored) {
    if (entry.role === 'stylesheet' && entry.bytes) {
      entry.bytes = Buffer.from(rewriteCssReferences(entry.bytes.toString('utf8'), entry.url, entry.path, pathByUrl), 'utf8');
      entry.size = entry.bytes.length;
      entry.rewritten = true;
    }
  }
  const domEntry = { role: 'dom', path: 'index.html', url: pageUrl, mimeType: 'text/html', status: responses.get(pageUrl)?.status ?? null, usedBy: [] };
  if (fitsDom) {
    const html = await page.evaluate(serializeSnapshotDomInPage, { pathByUrl: Object.fromEntries(pathByUrl), ownStyleMarker: CONSENT_STYLE_MARKER });
    domEntry.bytes = Buffer.from(html, 'utf8');
    domEntry.size = domEntry.bytes.length;
    stored.unshift(domEntry);
  } else {
    skipped.unshift({ ...domEntry, size: domEstimate, skipped: 'cap' });
  }

  // hold in the order chosen; a file the store cannot take after all (another capture holds bytes) is skipped `cap`
  const files = [];
  const kept = [];
  let fileSequence = 0;
  for (const entry of stored) {
    const fileId = `f${++fileSequence}`;
    const { held, size, sha256 } = store.hold(fileId, entry.bytes, captureId);
    if (!held) {
      skipped.push({ ...entry, skipped: 'cap' });
      continue;
    }
    entry.sha256 = sha256;
    kept.push(entry);
    files.push({ fileId, path: entry.path, role: entry.role, mimeType: entry.mimeType, size, sha256, sourceUrl: entry.url, status: entry.status, held: true, ...(entry.rewritten ? { rewritten: true } : {}) });
  }
  const manifest = buildSnapshotManifest({
    page: { url: pageUrl, title: raw.title, statusCode: responses.get(pageUrl)?.status ?? null }, viewport, capturedAt: new Date().toISOString(),
    capBytes, stored: kept, skipped, notes,
  });
  const manifestBytes = Buffer.from(JSON.stringify(manifest, null, 2), 'utf8');
  const manifestId = `f${++fileSequence}`;
  const manifestHold = store.hold(manifestId, manifestBytes, captureId);
  if (manifestHold.held) files.push({ fileId: manifestId, path: 'manifest.json', role: 'manifest', mimeType: 'application/json', size: manifestHold.size, sha256: manifestHold.sha256, sourceUrl: null, status: null, held: true });
  return {
    reason: 'OK',
    captureId,
    page: { url: pageUrl, title: raw.title, statusCode: responses.get(pageUrl)?.status ?? null },
    files,
    skipped: skipped.map(entry => ({ path: entry.path, role: entry.role, sourceUrl: entry.url ?? null, mimeType: entry.mimeType ?? null, size: entry.size ?? null, status: entry.status ?? null, reason: entry.skipped })),
    heldBytes: files.reduce((sum, file) => sum + file.size, 0),
    capBytes,
    ...(manifestHold.held ? {} : { manifestMissing: true }),
  };
};
