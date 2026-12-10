// Saving single assets of a session page, by asset id (`a3`, from the list or the text snapshot) or by ref (`e12`),
// in one of three forms:
//   source  the served bytes: for a picture the largest srcset candidate (also of the <source> elements of its
//           <picture>) that the page loaded, else the one it shows; a background's file; any listed file
//   svg     self-contained SVG: an inline SVG with its computed styles written in (as the logo export does), or a served
//           SVG file, sanitized either way
//   png     the element as the browser painted it (transparent where the page shows through)
// Bytes come from the tab's network buffer or are made here: no request leaves the renderer. The files are held in
// the session's capture store (kind `save`); the answer carries no bytes.
import { fileNameOfUrl, normalizeFileUrl, pickLargestCandidate } from './capture-select.mjs';
import { exportLogoInPage } from './logo-page.mjs';
import { readImageFacts } from './logo-select.mjs';
import { sanitizeSvg } from './svg.mjs';

/**
 * Runs in the page on the chosen element: what it shows. An element without a picture of its own (a link around a
 * logo) stands for its first img or svg. Self-contained.
 */
export const elementPictureFactsInPage = element => {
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
  const backgroundOf = node => {
    for (const pseudo of [null, '::before', '::after']) {
      const match = getComputedStyle(node, pseudo).backgroundImage.match(/url\(\s*(['"]?)(.*?)\1\s*\)/);
      if (match) return absolute(match[2]);
    }
    return null;
  };
  const ownPicture = node => node.localName === 'img' || node.localName === 'svg' || node.localName === 'video' || Boolean(backgroundOf(node));
  let target = element;
  if (!ownPicture(element)) target = element.querySelector('img, svg, picture img') ?? element;
  const picture = target.localName === 'img' && target.parentElement?.localName === 'picture' ? target.parentElement : null;
  const srcset = value => String(value ?? '').split(/,(?=\s*\S)/).map(entry => {
    const [url, ...descriptor] = entry.trim().split(/\s+/);
    const resolved = absolute(url);
    return resolved ? [resolved, ...descriptor].join(' ') : '';
  }).filter(Boolean).join(', ');
  return {
    tag: target.localName, selector: cssPath(target), elementSelector: cssPath(element),
    currentSrc: target.currentSrc ? absolute(target.currentSrc) : null, src: absolute(target.getAttribute('src')),
    srcsets: target.localName === 'img' ? [srcset(target.getAttribute('srcset')), ...(picture ? [...picture.querySelectorAll('source')].map(source => srcset(source.getAttribute('srcset'))) : [])].filter(Boolean) : [],
    background: target.localName === 'img' || target.localName === 'svg' ? null : backgroundOf(target),
    poster: absolute(target.getAttribute?.('poster')),
    svgMarkup: target.localName === 'svg' && target.outerHTML.length <= 5_000_000 ? target.outerHTML : null,
  };
};

const extensionOf = (bytes, mimeType) => {
  const format = readImageFacts(bytes).format;
  if (format) return format === 'jpeg' ? 'jpg' : format;
  const mime = String(mimeType ?? '').split(';')[0];
  return { 'text/css': 'css', 'application/json': 'json', 'text/javascript': 'js', 'application/javascript': 'js', 'font/woff2': 'woff2', 'font/woff': 'woff', 'application/pdf': 'pdf', 'video/mp4': 'mp4', 'text/html': 'html' }[mime] ?? null;
};

const named = (label, url, bytes, mimeType, fallback) => {
  let name = url ? fileNameOfUrl(url, fallback) : fallback;
  const extension = extensionOf(bytes, mimeType);
  if (extension && !name.toLowerCase().endsWith(`.${extension}`)) name = `${name.replace(/\.[a-z0-9]{1,5}$/i, '')}.${extension}`;
  return `${label}-${name}`;
};

/**
 * @param {{page: import('playwright-core').Page, targets: {label: string, assetId?: string, ref?: string, locator?: import('playwright-core').Locator, entry?: object, reason?: string}[],
 *   form: 'source'|'svg'|'png', responseBody: (url: string) => Promise<{body: Buffer, mimeType: string}|null>,
 *   store: import('../session/capture-store.mjs').CaptureStore, maxFileBytes: number}} input
 * @returns {Promise<{reason: string, captureId: string, files: object[], skipped: object[]}>}
 */
export const saveAssets = async ({ page, targets, form, responseBody, store, maxFileBytes, fetchRemembered = null }) => {
  const captureId = store.begin('save');
  const files = [];
  const skipped = [];
  let fileSequence = 0;
  const pageUrl = page.url();
  const hold = (target, bytes, facts) => {
    if (bytes.length > maxFileBytes) {
      skipped.push({ assetId: target.assetId ?? null, ref: target.ref ?? null, form, reason: 'TOO_LARGE', message: `${bytes.length} bytes, at most ${maxFileBytes}` });
      return;
    }
    const fileId = `f${++fileSequence}`;
    const result = store.hold(fileId, bytes, captureId);
    if (!result.held) {
      skipped.push({ assetId: target.assetId ?? null, ref: target.ref ?? null, form, reason: 'CAPTURE_STORE_FULL', message: 'the session holds too many bytes: take or drop earlier files first' });
      return;
    }
    const image = readImageFacts(bytes);
    files.push({ fileId, assetId: target.assetId ?? null, ref: target.ref ?? null, form, size: result.size, sha256: result.sha256, width: image.width, height: image.height, held: true, ...facts });
  };
  const refuse = (target, reason, message) => skipped.push({ assetId: target.assetId ?? null, ref: target.ref ?? null, form, reason, message });

  for (const target of targets) {
    if (target.reason) {
      refuse(target, target.reason, target.reason === 'STALE_REF' ? 'take a snapshot again' : 'list the assets again: the page changed or the id is unknown');
      continue;
    }
    const entry = target.entry ?? null;
    const locator = target.locator ?? (entry?.selector ? page.locator(`css=${entry.selector}`).first() : null);
    const facts = locator ? await locator.evaluate(elementPictureFactsInPage).catch(() => null) : null;
    if (locator && !facts) {
      refuse(target, 'NOT_FOUND', 'the element is gone: list the assets again');
      continue;
    }
    if (form === 'png') {
      if (!facts || target.remembered) {
        refuse(target, 'NOT_AN_ELEMENT', 'this asset is a file of the page, not an element: save it as source');
        continue;
      }
      const element = page.locator(`css=${facts.elementSelector}`).first();
      const box = await element.boundingBox().catch(() => null);
      if (!box || box.width < 1 || box.height < 1) {
        refuse(target, 'NOT_VISIBLE', 'the element has no size on the page');
        continue;
      }
      const picture = await element.screenshot({ type: 'png', omitBackground: true, timeout: 15_000, animations: 'disabled' }).catch(() => null);
      if (!picture) refuse(target, 'ACTION_FAILED', 'the element could not be painted');
      else hold(target, picture, { name: `${target.label}.png`, mimeType: 'image/png', sourceUrl: pageUrl, selector: facts.elementSelector, renderedWidth: Math.round(box.width), renderedHeight: Math.round(box.height) });
      continue;
    }
    if (form === 'svg') {
      if (facts?.tag === 'svg') {
        const exported = await page.evaluate(exportLogoInPage, { path: facts.selector, withPng: false }).catch(() => null);
        const svg = exported?.svg ?? facts.svgMarkup;
        if (svg) {
          hold(target, Buffer.from(sanitizeSvg(svg), 'utf8'), { name: `${target.label}.svg`, mimeType: 'image/svg+xml', sourceUrl: pageUrl, selector: facts.selector, selfContained: Boolean(exported?.svg), sanitized: true });
          continue;
        }
      }
      const url = facts ? (facts.background ?? facts.currentSrc ?? facts.src) : entry?.url;
      const body = url ? await responseBody(url) : null;
      if (body && readImageFacts(body.body).format === 'svg') {
        hold(target, Buffer.from(sanitizeSvg(body.body.toString('utf8')), 'utf8'), { name: named(target.label, url, body.body, 'image/svg+xml', 'asset.svg'), mimeType: 'image/svg+xml', sourceUrl: url, selector: facts?.selector ?? null, sanitized: true });
        continue;
      }
      refuse(target, 'NO_SVG', 'this asset is no SVG: save it as source or png');
      continue;
    }
    // source: the served bytes
    if (facts?.tag === 'svg' && facts.svgMarkup) {
      hold(target, Buffer.from(sanitizeSvg(facts.svgMarkup), 'utf8'), { name: `${target.label}.svg`, mimeType: 'image/svg+xml', sourceUrl: pageUrl, selector: facts.selector, sanitized: true, inline: true });
      continue;
    }
    const candidates = [];
    if (target.remembered) {
      // a picture place that shows another file now: the listed file (its largest srcset candidate first)
      candidates.push(...(target.urls ?? []));
    } else if (entry?.url && !['image', 'background'].includes(entry.kind)) {
      // a listed file (stylesheet, icon, font, media, document, data): its own address, not what its element shows
      candidates.push(entry.url);
    } else if (facts) {
      const largest = facts.srcsets.length ? pickLargestCandidate(facts.srcsets.join(', '), facts.currentSrc ?? facts.src) : null;
      candidates.push(largest, facts.currentSrc, facts.src, facts.background, facts.poster);
    } else if (entry?.url) {
      candidates.push(entry.url);
    }
    const urls = [...new Set(candidates.filter(Boolean).map(url => normalizeFileUrl(url) ?? url))];
    let saved = false;
    for (const [index, url] of urls.entries()) {
      const body = (await responseBody(url)) ?? (target.remembered && fetchRemembered ? await fetchRemembered(url) : null);
      if (!body) continue;
      const isSvg = readImageFacts(body.body).format === 'svg';
      const bytes = isSvg ? Buffer.from(sanitizeSvg(body.body.toString('utf8')), 'utf8') : body.body;
      hold(target, bytes, {
        name: named(target.label, url, bytes, body.mimeType, 'asset'), mimeType: isSvg ? 'image/svg+xml' : (body.mimeType || null), sourceUrl: url,
        selector: facts?.selector ?? null, ...(isSvg ? { sanitized: true } : {}),
        ...(index > 0 && urls[0] ? { largestNotLoaded: urls[0], note: 'the page did not load its largest candidate: the one it showed is saved' } : {}),
      });
      saved = true;
      break;
    }
    if (!saved && target.remembered) refuse(target, 'MOVED', 'the page moved or swapped this picture and its listed file could not be fetched: list the pictures again');
    else if (!saved) refuse(target, urls.length ? 'NOT_BUFFERED' : 'NO_SOURCE', urls.length ? `the page holds no bytes of ${urls[0]}: fetch the address as a file` : 'the element shows no served picture: save it as png or svg');
  }
  return { reason: 'OK', captureId, files, skipped };
};
