// The assets of a session page, listed one by one with an id (`a<n>`), and saved one by one. The list reads the page
// (pictures, computed backgrounds also of ::before / ::after, inline SVGs, icons, stylesheets, media, linked documents)
// and the tab's responses (fonts, fetch / XHR data, and what the page loaded besides). Ids live per tab and page: the
// same picture keeps its id in the list, in the text snapshot and in a save, until the tab navigates.
import { normalizeFileUrl, pickLargestCandidate } from './capture-select.mjs';
import { categorizeResponse } from './snapshot-select.mjs';

/** The kinds an asset list names, in this order. */
export const ASSET_LIST_KINDS = ['image', 'background', 'svg', 'icon', 'stylesheet', 'font', 'media', 'document', 'data'];
export const ASSET_SAVE_FORMS = ['source', 'svg', 'png'];
export const DEFAULT_ASSET_PAGE_SIZE = 50;
export const MAX_ASSET_PAGE_SIZE = 200;
const DOCUMENT_FILE = /\.(pdf|docx?|xlsx?|pptx?|odt|ods|odp|rtf|csv|zip|epub)(\?|#|$)/i;
const DOCUMENT_MIME = /^application\/(pdf|msword|vnd\.|zip|rtf|epub)|^text\/csv/;

/**
 * Runs in the page: element-bound assets in page order. Self-contained (serialized into the page).
 *
 * @param {{maxElements?: number}} options
 */
export function collectAssetsInPage({ maxElements = 20_000 }) {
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
  const regionOf = element => {
    if (element.closest('header, [role="banner"]')) return 'header';
    if (element.closest('nav, [role="navigation"]')) return 'nav';
    if (element.closest('footer, [role="contentinfo"]')) return 'footer';
    if (element.closest('aside, [role="complementary"]')) return 'aside';
    if (element.closest('main, [role="main"]')) return 'main';
    const top = element.getBoundingClientRect().top + window.scrollY;
    return top < 200 ? 'top' : 'page';
  };
  const box = element => {
    const rect = element.getBoundingClientRect();
    return { width: Math.round(rect.width), height: Math.round(rect.height) };
  };
  const absoluteSrcset = value => String(value ?? '').split(/,(?=\s*\S)/).map(entry => {
    const [url, ...descriptor] = entry.trim().split(/\s+/);
    const resolved = absolute(url);
    return resolved ? [resolved, ...descriptor].join(' ') : '';
  }).filter(Boolean).join(', ');
  const assets = [];
  for (const image of document.querySelectorAll('img, input[type="image"]')) {
    const url = image.currentSrc || absolute(image.getAttribute('src'));
    if (!url) continue;
    const picture = image.parentElement?.localName === 'picture' ? image.parentElement : null;
    const srcsets = [absoluteSrcset(image.getAttribute('srcset')), ...(picture ? [...picture.querySelectorAll('source')].map(source => absoluteSrcset(source.getAttribute('srcset'))) : [])].filter(Boolean);
    assets.push({ kind: 'image', url: absolute(url), srcsets, src: absolute(image.getAttribute('src')), selector: cssPath(image), region: regionOf(image), ...box(image), naturalWidth: image.naturalWidth || null, naturalHeight: image.naturalHeight || null, alt: image.getAttribute('alt') });
  }
  let visited = 0;
  for (const element of document.querySelectorAll('body, body *')) {
    if (++visited > maxElements) break;
    if (element.closest('svg') && element.localName !== 'svg') continue;
    for (const pseudo of [null, '::before', '::after']) {
      const style = getComputedStyle(element, pseudo);
      if (pseudo && (!style.content || style.content === 'none' || style.content === 'normal')) continue;
      const value = style.backgroundImage;
      if (!value || value === 'none') continue;
      for (const match of value.matchAll(/url\(\s*(['"]?)(.*?)\1\s*\)/g)) {
        const url = absolute(match[2]);
        if (url && /^https?:/.test(url)) assets.push({ kind: 'background', url, pseudo, selector: cssPath(element), region: regionOf(element), ...box(element), alt: element.getAttribute('aria-label') });
      }
    }
  }
  for (const svg of document.querySelectorAll('svg')) {
    if (svg.parentElement?.closest('svg')) continue;
    const size = box(svg);
    if (size.width === 0 && size.height === 0) continue;
    assets.push({ kind: 'svg', url: null, selector: cssPath(svg), region: regionOf(svg), ...size, bytes: svg.outerHTML.length, alt: svg.getAttribute('aria-label') ?? svg.querySelector('title')?.textContent ?? null });
  }
  for (const link of document.querySelectorAll('link[rel~="icon"], link[rel="apple-touch-icon"], link[rel="apple-touch-icon-precomposed"], link[rel="mask-icon"]')) {
    const url = absolute(link.getAttribute('href'));
    if (url) assets.push({ kind: 'icon', url, selector: cssPath(link), region: null, alt: link.getAttribute('sizes') ? `sizes ${link.getAttribute('sizes')}` : null });
  }
  for (const link of document.querySelectorAll('link[rel~="stylesheet"][href]')) {
    const url = absolute(link.getAttribute('href'));
    if (url) assets.push({ kind: 'stylesheet', url, selector: cssPath(link), region: null });
  }
  for (const element of document.querySelectorAll('video, audio')) {
    for (const url of [element.getAttribute('src'), ...[...element.querySelectorAll('source[src]')].map(source => source.getAttribute('src'))].map(absolute).filter(Boolean)) {
      assets.push({ kind: 'media', url, selector: cssPath(element), region: regionOf(element), ...box(element) });
    }
    if (element.getAttribute('poster')) assets.push({ kind: 'image', url: absolute(element.getAttribute('poster')), srcsets: [], selector: cssPath(element), region: regionOf(element), ...box(element), alt: 'poster' });
  }
  for (const anchor of document.querySelectorAll('a[href]')) {
    const url = absolute(anchor.getAttribute('href'));
    if (url && /^https?:/.test(url) && /\.(pdf|docx?|xlsx?|pptx?|odt|ods|odp|rtf|csv|zip|epub)(\?|$)/i.test(url)) {
      assets.push({ kind: 'document', url, selector: cssPath(anchor), region: regionOf(anchor), alt: (anchor.innerText || anchor.getAttribute('aria-label') || '').replace(/\s+/g, ' ').trim().slice(0, 120) || null });
    }
  }
  return assets;
}

/**
 * The id registry of one tab: one id per asset key (a URL, or `svg:<selector>` for an inline SVG), reset when the tab
 * navigates.
 */
export class AssetRegistry {
  constructor() {
    this.navigationId = null;
    this.reset(null);
  }

  /**
   * @param {number|null} navigationId
   */
  reset(navigationId) {
    this.navigationId = navigationId;
    this.idByKey = new Map();
    this.entryById = new Map();
    this.refByKey = new Map();
    this.next = 0;
  }

  /**
   * @param {number} navigationId The tab's current navigation
   * @returns {AssetRegistry} This registry, emptied when the tab navigated since
   */
  forNavigation(navigationId) {
    if (this.navigationId !== navigationId) this.reset(navigationId);
    return this;
  }

  /**
   * @param {string} key
   * @param {object} entry Facts to remember (selector, url, kind) for a save
   * @returns {string} The id (`a<n>`)
   */
  idFor(key, entry = {}) {
    let id = this.idByKey.get(key);
    if (!id) {
      id = `a${++this.next}`;
      this.idByKey.set(key, id);
    }
    this.entryById.set(id, { ...(this.entryById.get(id) ?? {}), ...entry, key });
    return id;
  }

  /**
   * @param {string} key
   * @param {string} ref The snapshot ref of an element that shows the asset
   */
  noteRef(key, ref) {
    if (!this.refByKey.has(key)) this.refByKey.set(key, ref);
  }

  /** @returns {object|null} What the registry knows of an id */
  entry(id) {
    return this.entryById.get(id) ?? null;
  }
}

/** The key of an asset: its URL without fragment, or the inline SVG's selector. */
export const assetKeyOf = asset => (asset.kind === 'svg' || !asset.url ? `svg:${asset.selector}` : `url:${normalizeFileUrl(asset.url) ?? asset.url}`);

/**
 * One entry per asset: the page's element-bound assets first (page order), then what only the responses name (fonts,
 * fetch / XHR data, documents and other loaded pictures, stylesheets). Ids from the registry.
 *
 * @param {object[]} pageAssets What collectAssetsInPage() returned
 * @param {Map<string, {mimeType?: string, type?: string, status?: number, size?: number|null}>} responses The tab's responses by URL
 * @param {AssetRegistry} registry
 * @returns {object[]}
 */
export const buildAssetList = (pageAssets, responses, registry) => {
  const byKey = new Map();
  const add = asset => {
    const key = assetKeyOf(asset);
    const known = byKey.get(key);
    if (known) {
      known.uses++;
      return;
    }
    const response = asset.url ? responses.get(asset.url) : null;
    const largestUrl = asset.kind === 'image' ? pickLargestCandidate((asset.srcsets ?? []).join(', '), null) : null;
    const entry = {
      id: registry.idFor(key, { kind: asset.kind, url: asset.url ?? null, selector: asset.selector ?? null, pseudo: asset.pseudo ?? null }),
      kind: asset.kind, region: asset.region ?? null, url: asset.url ?? null,
      mime: response?.mimeType ?? (asset.kind === 'svg' ? 'image/svg+xml' : null), size: response?.size ?? asset.bytes ?? null,
      status: response?.status ?? null, width: asset.width ?? null, height: asset.height ?? null,
      naturalWidth: asset.naturalWidth ?? null, naturalHeight: asset.naturalHeight ?? null, alt: asset.alt ?? null,
      selector: asset.selector ?? null, pseudo: asset.pseudo ?? null, ref: registry.refByKey.get(key) ?? null,
      buffered: asset.kind === 'svg' ? true : Boolean(response), uses: 1,
      ...(largestUrl && largestUrl !== asset.url ? { largestUrl } : {}),
    };
    byKey.set(key, entry);
  };
  for (const asset of pageAssets) add(asset);
  for (const [url, response] of responses) {
    if (!/^https?:/.test(url) || byKey.has(`url:${normalizeFileUrl(url)}`)) continue;
    const category = categorizeResponse({ type: response.type, mimeType: response.mimeType, url });
    const kind = DOCUMENT_FILE.test(url) || DOCUMENT_MIME.test(String(response.mimeType ?? '')) ? 'document'
      : { image: 'image', stylesheet: 'stylesheet', font: 'font', media: 'media', data: 'data' }[category] ?? null;
    if (kind) add({ kind, url, region: null });
  }
  const order = kind => ASSET_LIST_KINDS.indexOf(kind);
  return [...byKey.values()].sort((first, second) => order(first.kind) - order(second.kind) || Number(first.id.slice(1)) - Number(second.id.slice(1)));
};

/**
 * @param {object[]} assets
 * @param {{kinds?: string[]|null, cursor?: number, limit?: number}} options
 * @returns {{assets: object[], total: number, nextCursor: number|null, counts: Record<string, number>}}
 */
export const pageAssetList = (assets, { kinds = null, cursor = 0, limit = DEFAULT_ASSET_PAGE_SIZE }) => {
  const counts = Object.fromEntries(ASSET_LIST_KINDS.map(kind => [kind, assets.filter(asset => asset.kind === kind).length]));
  const filtered = kinds?.length ? assets.filter(asset => kinds.includes(asset.kind)) : assets;
  const page = filtered.slice(cursor, cursor + limit);
  return { assets: page, total: filtered.length, nextCursor: cursor + page.length < filtered.length ? cursor + page.length : null, counts };
};
