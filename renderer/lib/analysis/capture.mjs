// capturePage: the page of a session tab as files for a download, answered WITHOUT bytes. The page facts (title,
// headings, links, Open Graph, JSON-LD types), one entry per file (pictures, logo, stylesheets, fonts, media, scripts,
// screenshots, page.html, source.html) with its role, source URL, size and hash where the bytes are known, and whether
// the session holds them (`held`). Held bytes come from the page's network buffer or are made here (screenshots, the
// serialised DOM, the logo export); the caller takes them with the `files` action. Everything else the caller fetches
// by its URL through the guarded `/browser/fetch`. Nothing is requested here that the page did not load itself, except
// the logo export's guarded fetch of an unbuffered logo.
import { exportAssets } from './assets.mjs';
import {
  SCREENSHOT_PART_HEIGHT, decodeDataUrl, expandParts, fileNameOfUrl, isContentImage, mergeCandidates,
  pickLargestCandidate, screenshotPartClips,
} from './capture-select.mjs';
import { integerFromEnv } from '../settings.mjs';


/** Height of the page the screenshot parts cover (a technical bound against endless pages, not a product limit). */
export const MAX_SCREENSHOT_HEIGHT = integerFromEnv('RENDER_CAPTURE_MAX_SCREENSHOT_HEIGHT', 200_000);

/**
 * Runs in the page: facts and file candidates. Self-contained (no outer references), it is serialised into the page.
 *
 * @param {{images: string, scripts: boolean, minEdge: number}} options
 */
export const collectCaptureInPage = ({ images, scripts, minEdge }) => {
  const absolute = value => {
    try {
      return value ? new URL(value, document.baseURI).href : null;
    } catch {
      return null;
    }
  };
  const clipText = (value, limit) => {
    const text = String(value ?? '').replace(/\s+/g, ' ').trim();
    return text.length > limit ? text.slice(0, limit) + '…' : text;
  };
  const absoluteSrcset = srcset => String(srcset ?? '').split(/,(?=\s*\S)/).map(entry => {
    const [url, ...descriptor] = entry.trim().split(/\s+/);
    const resolved = absolute(url);
    return resolved ? [resolved, ...descriptor].join(' ') : '';
  }).filter(Boolean).join(', ');
  const box = element => {
    const rect = element.getBoundingClientRect();
    return { renderedWidth: Math.round(rect.width), renderedHeight: Math.round(rect.height) };
  };
  const hostOf = value => {
    try {
      return new URL(value).hostname.toLowerCase().replace(/^www\./, '');
    } catch {
      return '';
    }
  };
  const pageHost = hostOf(location.href);
  const candidates = [];

  // pictures: img (largest srcset candidate; in a picture the img's own source), CSS backgrounds, posters
  for (const image of document.querySelectorAll('img')) {
    const size = box(image);
    const isContent = Math.min(size.renderedWidth, size.renderedHeight) >= minEdge;
    if (images !== 'all' && !isContent) continue;
    const inPicture = image.parentElement?.localName === 'picture';
    candidates.push({
      kind: 'img', srcset: inPicture ? '' : absoluteSrcset(image.getAttribute('srcset')), src: absolute(image.getAttribute('src')),
      currentSrc: image.currentSrc || null, role: 'image', usedAs: inPicture ? 'picture' : 'img',
      width: image.naturalWidth || null, height: image.naturalHeight || null, ...size,
      alt: image.hasAttribute('alt') ? image.getAttribute('alt') : null,
    });
    if (images === 'all') {
      for (const source of inPicture ? image.parentElement.querySelectorAll('source') : []) {
        candidates.push({ kind: 'img', srcset: absoluteSrcset(source.getAttribute('srcset')), src: null, role: 'image', usedAs: 'picture', ...size, alt: null });
      }
      if (image.currentSrc) candidates.push({ kind: 'url', url: image.currentSrc, role: 'image', usedAs: 'img', ...size, alt: null });
    }
  }
  for (const element of document.querySelectorAll('*')) {
    const background = getComputedStyle(element).backgroundImage;
    if (!background || background === 'none') continue;
    const size = box(element);
    if (images !== 'all' && Math.min(size.renderedWidth, size.renderedHeight) < minEdge) continue;
    for (const match of background.matchAll(/url\(\s*(['"]?)(.*?)\1\s*\)/g)) {
      candidates.push({ kind: 'url', url: absolute(match[2]), role: 'background', usedAs: 'background', ...size });
    }
  }
  for (const video of document.querySelectorAll('video[poster]')) {
    candidates.push({ kind: 'url', url: absolute(video.getAttribute('poster')), role: 'poster', usedAs: 'poster', ...box(video) });
  }
  const meta = name => document.querySelector(`meta[property="${name}"], meta[name="${name}"]`)?.getAttribute('content') ?? null;
  for (const name of ['og:image', 'og:image:url', 'og:image:secure_url', 'twitter:image', 'twitter:image:src']) {
    const value = meta(name);
    if (value) candidates.push({ kind: 'url', url: absolute(value), role: 'socialPreview', usedAs: name });
  }
  for (const link of document.querySelectorAll('link[rel~="icon"], link[rel="apple-touch-icon"], link[rel="apple-touch-icon-precomposed"], link[rel="mask-icon"]')) {
    candidates.push({ kind: 'url', url: absolute(link.getAttribute('href')), role: 'icon', usedAs: link.getAttribute('rel') });
  }

  // other files of the page
  const stylesheets = [...document.querySelectorAll('link[rel~="stylesheet"][href]')].map(link => absolute(link.getAttribute('href'))).filter(Boolean);
  const inlineStyles = [...document.querySelectorAll('style')].map(style => style.textContent ?? '').filter(text => text.trim() !== '');
  const media = [];
  for (const element of document.querySelectorAll('video, audio')) {
    const own = absolute(element.getAttribute('src'));
    if (own) media.push({ url: own, usedAs: element.localName });
    for (const source of element.querySelectorAll('source[src]')) media.push({ url: absolute(source.getAttribute('src')), usedAs: element.localName });
  }
  const scriptUrls = scripts ? [...document.querySelectorAll('script[src]')].map(script => absolute(script.getAttribute('src'))).filter(Boolean) : [];
  const resources = performance.getEntriesByType('resource').map(entry => ({ url: entry.name, initiatorType: entry.initiatorType }));

  // page facts
  const headings = [...document.querySelectorAll('h1, h2, h3, h4, h5, h6')].map(heading => ({ level: Number(heading.localName[1]), text: clipText(heading.innerText, 200) })).filter(heading => heading.text !== '');
  const openGraph = {};
  for (const element of document.querySelectorAll('meta[property^="og:"]')) openGraph[element.getAttribute('property')] = clipText(element.getAttribute('content'), 500);
  const jsonLdTypes = new Set();
  const visitJsonLd = node => {
    if (Array.isArray(node)) return node.forEach(visitJsonLd);
    if (!node || typeof node !== 'object') return;
    for (const type of [node['@type']].flat()) if (typeof type === 'string') jsonLdTypes.add(type);
    for (const value of Object.values(node)) if (value && typeof value === 'object') visitJsonLd(value);
  };
  for (const script of document.querySelectorAll('script[type="application/ld+json"]')) {
    try {
      visitJsonLd(JSON.parse(script.textContent ?? ''));
    } catch {
      // not JSON: no type
    }
  }
  const links = new Map();
  for (const anchor of document.querySelectorAll('a[href]')) {
    const href = absolute(anchor.getAttribute('href'));
    if (!href || !/^https?:/.test(href)) continue;
    const url = href.split('#')[0];
    if (links.has(url)) continue;
    links.set(url, { url, text: clipText(anchor.innerText || anchor.getAttribute('aria-label') || anchor.getAttribute('title'), 200), internal: hostOf(url) === pageHost, rel: anchor.getAttribute('rel') || null });
  }
  const bodyText = document.body?.innerText ?? '';
  return {
    page: {
      title: document.title ?? '', language: document.documentElement.getAttribute('lang') || null,
      canonical: absolute(document.querySelector('link[rel="canonical"]')?.getAttribute('href')),
      description: meta('description'), headings, openGraph, jsonLdTypes: [...jsonLdTypes], links: [...links.values()],
      wordCount: bodyText.split(/\s+/).filter(Boolean).length,
    },
    candidates, stylesheets, inlineStyles, media, scriptUrls, resources,
    pageHeight: Math.max(document.documentElement.scrollHeight, document.body?.scrollHeight ?? 0),
  };
};

/**
 * Scrolls through the page once so lazy pictures load, then back to the top.
 *
 * @param {import('playwright-core').Page} page
 * @param {number} limit Lowest point to scroll to, in CSS pixels
 * @param {{stepMs?: number, maxMs?: number}} options stepMs: the wait per step; maxMs: the whole scroll at most
 */
export const loadLazyContent = async (page, limit, { stepMs = 120, maxMs = 30_000 } = {}) => {
  await page.evaluate(async ({ maximum, wait, budget }) => {
    const startedAt = Date.now();
    // the element that scrolls the page: the document, or (a page whose body or wrapper scrolls) that element
    let scroller = window;
    const root = document.scrollingElement ?? document.documentElement;
    if (root.scrollHeight <= window.innerHeight + 1) {
      for (const element of [document.body, ...(document.body?.children ?? [])]) {
        if (!element) continue;
        const style = getComputedStyle(element);
        if (/(auto|scroll)/.test(style.overflowY) && element.scrollHeight > element.clientHeight + 1 && element.clientHeight >= window.innerHeight * 0.6) {
          scroller = element;
          break;
        }
      }
    }
    const step = Math.max(200, Math.floor(window.innerHeight * 0.9));
    const bottom = Math.min(maximum, Math.max(document.documentElement.scrollHeight, document.body?.scrollHeight ?? 0));
    for (let offset = 0; offset < bottom && Date.now() - startedAt < budget; offset += step) {
      scroller.scrollTo({ top: offset, left: 0, behavior: 'instant' });
      await new Promise(resolve => setTimeout(resolve, wait));
    }
    scroller.scrollTo({ top: 0, left: 0, behavior: 'instant' });
    await new Promise(resolve => setTimeout(resolve, 200));
  }, { maximum: limit, wait: stepMs, budget: maxMs }).catch(() => {});
};

/** The CDP resource types (Network.responseReceived) of the roles a download names. */
const ROLE_OF_RESOURCE_TYPE = { Image: 'image', Stylesheet: 'stylesheet', Font: 'font', Media: 'media', Script: 'script' };

/**
 * @param {{page: import('playwright-core').Page, cdp: import('playwright-core').CDPSession, mainFrameId: string,
 *   responses: Map<string, {requestId: string, mimeType: string, type: string, status?: number}>,
 *   responseBody: (url: string) => Promise<{body: Buffer, mimeType: string}|null>, store: import('../session/capture-store.mjs').CaptureStore,
 *   parts: string[], images: string, userAgent: string, maxFileBytes?: number}} target
 * @returns {Promise<object>} {reason, captureId, page, files, skipped}
 */
export const capturePage = async ({ page, cdp, mainFrameId, responses, responseBody, store, parts, images, userAgent, maxFileBytes = undefined }) => {
  const wants = expandParts(parts);
  const captureId = store.begin();
  const files = [];
  const skipped = [];
  let fileSequence = 0;
  const pageUrl = page.url();

  /** A file whose bytes are made or read here: held when the store has room, else listed without bytes. */
  const addHeld = (entry, bytes) => {
    const fileId = `f${++fileSequence}`;
    const { held, size, sha256 } = store.hold(fileId, bytes);
    if (!held && entry.generated) {
      // a made file has no URL to fetch it by
      skipped.push({ role: entry.role, name: entry.name, reason: 'CAPTURE_STORE_FULL' });
      return;
    }
    files.push({ fileId, ...entry, size, sha256, held });
  };
  /** A file of the page: the bytes from the network buffer when it still has them, else only its URL. */
  const addPageFile = async entry => {
    if (entry.sourceUrl.startsWith('data:')) {
      const decoded = decodeDataUrl(entry.sourceUrl);
      if (!decoded) {
        skipped.push({ role: entry.role, reason: 'INVALID_DATA_URL' });
        return;
      }
      addHeld({ ...entry, sourceUrl: pageUrl, inline: true, mimeType: decoded.mimeType, generated: true }, decoded.bytes);
      return;
    }
    const buffered = await responseBody(entry.sourceUrl);
    if (buffered) {
      addHeld({ ...entry, mimeType: buffered.mimeType || entry.mimeType || null }, buffered.body);
      return;
    }
    files.push({ fileId: `f${++fileSequence}`, ...entry, size: null, sha256: null, held: false });
  };

  await loadLazyContent(page, MAX_SCREENSHOT_HEIGHT);
  const raw = await page.evaluate(collectCaptureInPage, { images, scripts: wants.scripts, minEdge: 64 });

  // made files first: they have no URL, so they must fit
  if (wants.text || wants.html) {
    addHeld({ role: 'html', name: 'page.html', mimeType: 'text/html', sourceUrl: pageUrl, usedAs: ['dom'], generated: true }, Buffer.from(await page.content(), 'utf8'));
  }
  if (wants.html) {
    const source = await responseBody(pageUrl);
    if (source) addHeld({ role: 'html', name: 'source.html', mimeType: source.mimeType || 'text/html', sourceUrl: pageUrl, usedAs: ['source'], generated: true }, source.body);
    else skipped.push({ role: 'html', name: 'source.html', reason: 'NOT_BUFFERED' });
  }
  if (wants.screenshots) {
    const viewport = await page.screenshot({ type: 'png', timeout: 15000, animations: 'disabled', caret: 'hide' }).catch(() => null);
    if (viewport) addHeld({ role: 'screenshot', name: 'screenshot-viewport.png', mimeType: 'image/png', sourceUrl: pageUrl, usedAs: ['viewport'], generated: true }, viewport);
    const viewportSize = page.viewportSize();
    const pageHeight = Math.min(raw.pageHeight, MAX_SCREENSHOT_HEIGHT);
    if (viewportSize && pageHeight > 0) {
      for (const [index, clip] of screenshotPartClips(pageHeight, SCREENSHOT_PART_HEIGHT).entries()) {
        const name = `screenshot-page-${String(index + 1).padStart(2, '0')}.jpg`;
        const part = await page.screenshot({ type: 'jpeg', quality: 75, fullPage: true, clip: { x: 0, y: clip.y, width: viewportSize.width, height: clip.height }, timeout: 30000, animations: 'disabled', caret: 'hide' }).catch(() => null);
        if (part) addHeld({ role: 'screenshot', name, mimeType: 'image/jpeg', sourceUrl: pageUrl, usedAs: ['page'], top: clip.y, generated: true }, part);
        else skipped.push({ role: 'screenshot', name, reason: 'SCREENSHOT_FAILED' });
      }
      if (raw.pageHeight > MAX_SCREENSHOT_HEIGHT) skipped.push({ role: 'screenshot', reason: `PAGE_HEIGHT (the parts cover the first ${MAX_SCREENSHOT_HEIGHT} px of ${raw.pageHeight} px)` });
    }
  }
  if (wants.logo) {
    const exported = await exportAssets({ page, cdp, mainFrameId, responseBody, kinds: ['logo'], userAgent, ...(maxFileBytes ? { maxFileBytes } : {}) });
    for (const file of exported.files) {
      const { content, kind, size, ...facts } = file;
      addHeld({ ...facts, role: 'logo', usedAs: ['logo'], generated: true }, Buffer.from(content, 'base64'));
    }
    for (const entry of exported.skipped) skipped.push({ role: 'logo', sourceUrl: entry.sourceUrl ?? null, reason: entry.reason });
  }
  if (wants.stylesheets) {
    for (const [index, text] of raw.inlineStyles.entries()) {
      addHeld({ role: 'stylesheet', name: `stylesheet-inline-${String(index + 1).padStart(2, '0')}.css`, mimeType: 'text/css', sourceUrl: pageUrl, usedAs: ['style'], inline: true, generated: true }, Buffer.from(text, 'utf8'));
    }
  }

  // the page's own files, one entry per URL
  const candidates = [];
  if (wants.images) {
    for (const candidate of raw.candidates) {
      const url = candidate.kind === 'img' ? pickLargestCandidate(candidate.srcset, candidate.src) : candidate.url;
      if (!url) continue;
      if (images !== 'all' && (candidate.role === 'image' || candidate.role === 'background') && !isContentImage(candidate.renderedWidth ?? 0, candidate.renderedHeight ?? 0)) continue;
      candidates.push({ ...candidate, url });
    }
  }
  if (wants.stylesheets) for (const url of raw.stylesheets) candidates.push({ url, role: 'stylesheet', usedAs: 'link' });
  if (wants.media) for (const entry of raw.media) candidates.push({ url: entry.url, role: 'media', usedAs: entry.usedAs });
  if (wants.scripts) for (const url of raw.scriptUrls) candidates.push({ url, role: 'script', usedAs: 'script' });
  // what the page loaded besides: fonts and media by their resource type, with `all` every other file too
  for (const resource of raw.resources) {
    const response = responses.get(resource.url);
    const role = ROLE_OF_RESOURCE_TYPE[response?.type] ?? (resource.initiatorType === 'video' || resource.initiatorType === 'audio' ? 'media' : 'other');
    if ((role === 'font' && wants.fonts) || (role === 'media' && wants.media) || (wants.images && images === 'all' && role === 'image') || (wants.other && role !== 'font' && role !== 'media')) {
      candidates.push({ url: resource.url, role, usedAs: resource.initiatorType || 'resource' });
    }
  }
  const pageUrlWithoutFragment = pageUrl.split('#')[0];
  for (const candidate of mergeCandidates(candidates)) {
    if (candidate.url === pageUrlWithoutFragment) continue;
    await addPageFile({
      role: candidate.role, name: fileNameOfUrl(candidate.url, `${candidate.role}`), sourceUrl: candidate.url,
      mimeType: responses.get(candidate.url)?.mimeType ?? null, usedAs: candidate.usedAs, width: candidate.width,
      height: candidate.height, renderedWidth: candidate.renderedWidth, renderedHeight: candidate.renderedHeight, alt: candidate.alt,
    });
  }

  const main = responses.get(pageUrl);
  return {
    reason: 'OK',
    captureId,
    page: { url: pageUrl, statusCode: main?.status ?? null, ...raw.page },
    files: files.map(({ generated, ...file }) => file),
    skipped,
    heldBytes: store.heldBytes,
  };
};
