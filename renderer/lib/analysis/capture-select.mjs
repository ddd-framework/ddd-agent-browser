// Pure parts of the page capture (no browser, no network): which parts a request asks for, the largest candidate of a
// srcset, the content-image rule, file names and the merge of the candidates the page reported. Unit-tested.

/** The parts a capture can be asked for; `all` means every one of them plus scripts and every other loaded file. */
export const CAPTURE_PARTS = ['text', 'html', 'images', 'screenshots', 'logo', 'stylesheets', 'fonts', 'media', 'all'];

/** The default parts of a page download. */
export const DEFAULT_CAPTURE_PARTS = ['text', 'html', 'images', 'screenshots'];

/** `content`: pictures that carry content (rendered edge of at least this many pixels); `all`: every picture. */
export const IMAGE_SELECTIONS = ['content', 'all'];

/** The shorter rendered edge a picture needs to count as a content picture (a pre-selection, never a limit). */
export const CONTENT_IMAGE_MIN_EDGE = 64;

/** Height of one screenshot part of the whole page. */
export const SCREENSHOT_PART_HEIGHT = 2000;

/**
 * @param {string[]} parts The requested parts
 * @returns {{text: boolean, html: boolean, images: boolean, screenshots: boolean, logo: boolean, stylesheets: boolean,
 *   fonts: boolean, media: boolean, scripts: boolean, other: boolean}} What the capture collects
 */
export const expandParts = parts => {
  const all = parts.includes('all');
  const has = part => all || parts.includes(part);
  return {
    text: has('text'), html: has('html'), images: has('images'), screenshots: has('screenshots'), logo: has('logo'),
    stylesheets: has('stylesheets'), fonts: has('fonts'), media: has('media'), scripts: all, other: all,
  };
};

/**
 * The candidate of a srcset with the largest width (`480w`) or density (`2x`); the src when the srcset is empty.
 *
 * @param {string|null} srcset The srcset attribute, URLs already absolute
 * @param {string|null} src The src attribute, absolute
 * @returns {string|null}
 */
export const pickLargestCandidate = (srcset, src) => {
  let best = null;
  let bestScore = -1;
  for (const entry of String(srcset ?? '').split(/,(?=\s*\S)/)) {
    const [url, descriptor = '1x'] = entry.trim().split(/\s+/);
    if (!url) continue;
    const match = descriptor.match(/^(\d+(?:\.\d+)?)([wx])$/i);
    // a width descriptor outranks every density descriptor
    const score = match ? (match[2].toLowerCase() === 'w' ? 1_000_000 + Number(match[1]) : Number(match[1])) : 1;
    if (score > bestScore) {
      best = url;
      bestScore = score;
    }
  }
  return best ?? (src || null);
};

/**
 * @param {number} width Rendered width in CSS pixels
 * @param {number} height Rendered height
 * @returns {boolean} Whether the picture counts as a content picture
 */
export const isContentImage = (width, height) => Math.min(width, height) >= CONTENT_IMAGE_MIN_EDGE;

/**
 * A file name from the URL's last path segment, safe for every file system: letters, digits, `.`, `_`, `-`.
 *
 * @param {string} url
 * @param {string} fallback The name when the URL has none (a data: URL, a path ending in `/`)
 * @returns {string}
 */
export const fileNameOfUrl = (url, fallback) => {
  let base = '';
  try {
    const parsed = new URL(url);
    if (parsed.protocol === 'http:' || parsed.protocol === 'https:') base = decodeURIComponent(parsed.pathname.split('/').filter(Boolean).pop() ?? '');
  } catch {
    // the fallback
  }
  base = base.replace(/ß/g, 'ss').normalize('NFKD').replace(/[̀-ͯ]/g, '').replace(/[^\w.-]+/g, '-').replace(/^[-.]+/, '').slice(0, 80);
  return base || fallback;
};

/**
 * @param {string} url
 * @returns {string|null} The URL without its fragment, or null when it is no http(s) or data URL
 */
export const normalizeFileUrl = url => {
  try {
    const parsed = new URL(url);
    if (parsed.protocol === 'data:') return url;
    if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') return null;
    parsed.hash = '';
    return parsed.href;
  } catch {
    return null;
  }
};

/** The order in which one URL found in several places keeps its role (the first wins). */
const ROLE_RANK = ['logo', 'image', 'background', 'poster', 'socialPreview', 'icon', 'stylesheet', 'font', 'media', 'script', 'other'];

/**
 * Merges the candidates the page reported into one entry per URL: the strongest role, every `usedAs`, the largest
 * rendered size, the first alt text that was set.
 *
 * @param {{url: string, role: string, usedAs?: string, width?: number, height?: number, renderedWidth?: number,
 *   renderedHeight?: number, alt?: string|null}[]} candidates
 * @returns {object[]} One entry per URL, in the order of first appearance
 */
export const mergeCandidates = candidates => {
  const byUrl = new Map();
  for (const candidate of candidates) {
    const url = normalizeFileUrl(candidate.url);
    if (!url) continue;
    const known = byUrl.get(url);
    if (!known) {
      byUrl.set(url, {
        url, role: candidate.role, usedAs: candidate.usedAs ? [candidate.usedAs] : [], width: candidate.width ?? null,
        height: candidate.height ?? null, renderedWidth: candidate.renderedWidth ?? null,
        renderedHeight: candidate.renderedHeight ?? null, alt: candidate.alt ?? null,
      });
      continue;
    }
    if (ROLE_RANK.indexOf(candidate.role) >= 0 && ROLE_RANK.indexOf(candidate.role) < ROLE_RANK.indexOf(known.role)) known.role = candidate.role;
    if (candidate.usedAs && !known.usedAs.includes(candidate.usedAs)) known.usedAs.push(candidate.usedAs);
    if ((candidate.renderedWidth ?? 0) * (candidate.renderedHeight ?? 0) > (known.renderedWidth ?? 0) * (known.renderedHeight ?? 0)) {
      known.renderedWidth = candidate.renderedWidth;
      known.renderedHeight = candidate.renderedHeight;
    }
    known.width ??= candidate.width ?? null;
    known.height ??= candidate.height ?? null;
    if (known.alt === null && candidate.alt !== undefined && candidate.alt !== null) known.alt = candidate.alt;
  }
  return [...byUrl.values()];
};

/**
 * @param {number} pageHeight Full height of the page in CSS pixels
 * @param {number} partHeight
 * @returns {{y: number, height: number}[]} The clips of the screenshot parts, top to bottom
 */
export const screenshotPartClips = (pageHeight, partHeight = SCREENSHOT_PART_HEIGHT) => {
  const clips = [];
  for (let y = 0; y < pageHeight; y += partHeight) clips.push({ y, height: Math.min(partHeight, pageHeight - y) });
  return clips;
};

/**
 * @param {string} url A data: URL
 * @returns {{bytes: Buffer, mimeType: string}|null}
 */
export const decodeDataUrl = url => {
  const match = String(url).match(/^data:([^;,]*)((?:;[^;,]*)*?)(;base64)?,(.*)$/s);
  if (!match) return null;
  const bytes = match[3] ? Buffer.from(match[4], 'base64') : Buffer.from(decodeURIComponent(match[4]), 'utf8');
  return { bytes, mimeType: match[1] || 'text/plain' };
};
