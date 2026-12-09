// Pure parts of the page snapshot (no browser, unit-tested): the role and folder of a loaded file, its local path in
// the snapshot folder, the choice of what fits in the cap in a fixed priority order, the rewrite of the references in a
// stored stylesheet, and the manifest.
import { fileNameOfUrl, normalizeFileUrl } from './capture-select.mjs';

/**
 * Store order when the cap is reached, first stored first: the rendered DOM, the screenshot, stylesheets, pictures
 * (images and inline SVGs), fonts, scripts and data, everything else. What does not fit is listed as skipped `cap`.
 */
export const SNAPSHOT_PRIORITY = { dom: 0, screenshot: 1, stylesheet: 2, image: 3, svg: 3, font: 4, script: 5, data: 5, html: 6, media: 6, other: 6 };

/** The folder of each role in the snapshot folder. */
export const SNAPSHOT_FOLDERS = { stylesheet: 'css', image: 'img', svg: 'svg', font: 'fonts', script: 'js', data: 'data', html: 'html', media: 'media', other: 'other' };

/** Room kept for manifest.json, which is written last. */
export const MANIFEST_RESERVE_BYTES = 1_000_000;

const EXTENSION_OF_MIME = {
  'text/css': 'css', 'text/html': 'html', 'application/json': 'json', 'text/javascript': 'js', 'application/javascript': 'js',
  'image/png': 'png', 'image/jpeg': 'jpg', 'image/gif': 'gif', 'image/webp': 'webp', 'image/avif': 'avif', 'image/svg+xml': 'svg',
  'image/x-icon': 'ico', 'image/vnd.microsoft.icon': 'ico', 'font/woff2': 'woff2', 'font/woff': 'woff', 'font/ttf': 'ttf', 'font/otf': 'otf',
  'application/font-woff': 'woff', 'video/mp4': 'mp4', 'video/webm': 'webm', 'audio/mpeg': 'mp3', 'application/pdf': 'pdf', 'text/plain': 'txt', 'application/xml': 'xml', 'text/xml': 'xml',
};

/**
 * @param {{type?: string|null, mimeType?: string|null, url?: string}} response What Network.responseReceived named
 * @returns {'stylesheet'|'image'|'font'|'script'|'data'|'html'|'media'|'other'}
 */
export const categorizeResponse = ({ type = null, mimeType = null, url = '' }) => {
  const mime = String(mimeType ?? '').toLowerCase();
  if (type === 'Stylesheet' || mime === 'text/css') return 'stylesheet';
  if (type === 'Image' || mime.startsWith('image/')) return 'image';
  if (type === 'Font' || mime.startsWith('font/') || /font|woff/.test(mime) || /\.(woff2?|ttf|otf|eot)(\?|$)/i.test(url)) return 'font';
  if (type === 'Script' || /javascript|ecmascript/.test(mime)) return 'script';
  if (type === 'XHR' || type === 'Fetch' || type === 'EventSource' || /json/.test(mime)) return 'data';
  if (type === 'Media' || mime.startsWith('video/') || mime.startsWith('audio/')) return 'media';
  if (type === 'Document' || mime === 'text/html') return 'html';
  return 'other';
};

/**
 * Local paths for the snapshot's files: `<folder>/<name>`, names made safe, a second file of the same name gets `-2`,
 * a name without an extension gets one from its type.
 *
 * @param {{role: string, url: string, mimeType?: string|null, path?: string}[]} entries Entries with a `path` keep it
 * @returns {object[]} The entries with `path`
 */
export const assignLocalPaths = entries => {
  const used = new Set(entries.filter(entry => entry.path).map(entry => entry.path.toLowerCase()));
  return entries.map(entry => {
    if (entry.path) return entry;
    const folder = SNAPSHOT_FOLDERS[entry.role] ?? 'other';
    let name = fileNameOfUrl(entry.url, entry.role);
    const extension = EXTENSION_OF_MIME[String(entry.mimeType ?? '').toLowerCase().split(';')[0]];
    if (!/\.[a-z0-9]{1,5}$/i.test(name) && extension) name += `.${extension}`;
    const dot = name.lastIndexOf('.');
    const [stem, suffix] = dot > 0 ? [name.slice(0, dot), name.slice(dot)] : [name, ''];
    let path = `${folder}/${name}`;
    for (let index = 2; used.has(path.toLowerCase()); index++) path = `${folder}/${stem}-${index}${suffix}`;
    used.add(path.toLowerCase());
    return { ...entry, path };
  });
};

/**
 * What fits: entries in priority order (stable within a role), each stored while the budget holds, every other one
 * skipped `cap`. An entry without bytes (`notBuffered`) is skipped as such and costs nothing.
 *
 * @param {{role: string, size: number|null, skipped?: string}[]} entries
 * @param {number} budgetBytes
 * @returns {{stored: object[], skipped: object[], usedBytes: number}}
 */
export const selectWithinCap = (entries, budgetBytes) => {
  const ordered = entries.map((entry, index) => ({ entry, index }))
    .sort((first, second) => (SNAPSHOT_PRIORITY[first.entry.role] ?? 9) - (SNAPSHOT_PRIORITY[second.entry.role] ?? 9) || first.index - second.index)
    .map(({ entry }) => entry);
  const stored = [];
  const skipped = [];
  let usedBytes = 0;
  for (const entry of ordered) {
    if (entry.skipped) {
      skipped.push(entry);
      continue;
    }
    if (usedBytes + (entry.size ?? 0) > budgetBytes) {
      skipped.push({ ...entry, skipped: 'cap' });
      continue;
    }
    usedBytes += entry.size ?? 0;
    stored.push(entry);
  }
  return { stored, skipped, usedBytes };
};

/**
 * @param {string} fromPath Path of the referring file in the snapshot folder (`css/site.css`)
 * @param {string} toPath Path of the referred file (`img/logo.svg`)
 * @returns {string} The relative reference (`../img/logo.svg`)
 */
export const relativePath = (fromPath, toPath) => {
  const from = fromPath.split('/').slice(0, -1);
  const to = toPath.split('/');
  let common = 0;
  while (common < from.length && common < to.length - 1 && from[common] === to[common]) common++;
  return [...from.slice(common).map(() => '..'), ...to.slice(common)].join('/');
};

/**
 * The references of a stored stylesheet (`url(…)`, `@import "…"`) that point at a stored file, rewritten to its
 * local path; every other reference made absolute.
 *
 * @param {string} cssText
 * @param {string} cssUrl Address the stylesheet was served from (relative references resolve against it)
 * @param {string} cssPath The stylesheet's path in the snapshot folder
 * @param {Map<string, string>} pathByUrl Stored files: normalized URL → path
 * @returns {string}
 */
export const rewriteCssReferences = (cssText, cssUrl, cssPath, pathByUrl) => {
  const resolve = reference => {
    if (/^(data:|#|about:)/i.test(reference.trim())) return null;
    try {
      const absolute = new URL(reference.trim(), cssUrl).href;
      const fragment = absolute.includes('#') ? absolute.slice(absolute.indexOf('#')) : '';
      const stored = pathByUrl.get(normalizeFileUrl(absolute));
      return stored ? relativePath(cssPath, stored) + fragment : absolute;
    } catch {
      return null;
    }
  };
  return cssText
    .replace(/url\(\s*(['"]?)(.*?)\1\s*\)/g, (whole, quote, reference) => {
      const target = resolve(reference);
      return target === null ? whole : `url(${quote}${target}${quote})`;
    })
    .replace(/@import\s+(['"])(.*?)\1/g, (whole, quote, reference) => {
      const target = resolve(reference);
      return target === null ? whole : `@import ${quote}${target}${quote}`;
    });
};

/**
 * @param {{page: {url: string, title: string, statusCode: number|null}, viewport: object|null, capturedAt: string,
 *   capBytes: number, stored: object[], skipped: object[], notes?: string[]}} snapshot
 * @returns {object} manifest.json: one entry per file (path, url, mime, size, status, role, usedBy[{selector, ref,
 *   assetId}], sha256), one per file left out with `skipped` (`cap`, `notBuffered`)
 */
export const buildSnapshotManifest = ({ page, viewport, capturedAt, capBytes, stored, skipped, notes = [] }) => {
  const describe = entry => ({
    path: entry.path, url: entry.url ?? null, mime: entry.mimeType ?? null, size: entry.size ?? null, status: entry.status ?? null,
    role: entry.role, usedBy: entry.usedBy ?? [], ...(entry.sha256 ? { sha256: entry.sha256 } : {}),
  });
  return {
    manifestVersion: 1,
    page: { url: page.url, title: page.title, statusCode: page.statusCode ?? null },
    viewport,
    capturedAt,
    capBytes,
    storedBytes: stored.reduce((sum, entry) => sum + (entry.size ?? 0), 0),
    files: stored.map(describe),
    skipped: skipped.map(entry => ({ ...describe(entry), skipped: entry.skipped })),
    notes: ['The files are the bytes the page loaded. HTML and scripts are stored as text, never executed: index.html carries a policy that forbids scripts, and its script elements are inert (type="text/plain").', ...notes],
  };
};
