// What the logo export keeps besides logo.png, decided in Node from the bytes (pure functions, no page):
//   - readImageFacts(): format, size and animation of picture bytes from their headers (PNG, GIF, JPEG, WebP, SVG);
//   - decideLogoOriginal(): logo.png is the logo element's served raster file drawn on a canvas at `scale` × its size
//     on the page; that very file is kept unchanged as `logo-original.<ext>` only when it adds resolution — logo.png
//     was drawn from it (not the screenshot fallback), it is a still picture, more than `scale` × as wide as the logo
//     on the page and of the same aspect ratio. An animated GIF or a file no larger than the drawing is not kept;
//   - findDeclaredLogoCandidates(): the pictures a site declares as its logo (schema.org Organization logo, og:logo,
//     apple-touch-icon), in that order, for a page where no visible element qualifies as the logo.
import { SETTINGS } from '../settings.mjs';

export const MAX_ORIGINAL_LOGO_BYTES = SETTINGS.logoMaxOriginalBytes;
export const MAX_DECLARED_LOGO_BYTES = SETTINGS.logoMaxDeclaredBytes;
export const ASPECT_RATIO_TOLERANCE = 0.04;
const RASTER_FORMATS = ['png', 'gif', 'jpeg', 'webp'];

const facts = (format, width = null, height = null, animated = false) => ({ format, width, height, animated });

const readPngFacts = bytes => {
  if (bytes.length < 24) return facts('png');
  const width = bytes.readUInt32BE(16);
  const height = bytes.readUInt32BE(20);
  let animated = false;
  for (let offset = 8; offset + 8 <= bytes.length;) {
    const length = bytes.readUInt32BE(offset);
    const type = bytes.toString('latin1', offset + 4, offset + 8);
    if (type === 'acTL') animated = true;
    if (type === 'IDAT' || type === 'IEND') break;
    offset += 12 + length;
  }
  return facts('png', width, height, animated);
};

const readGifFacts = bytes => {
  if (bytes.length < 13) return facts('gif');
  const width = bytes.readUInt16LE(6);
  const height = bytes.readUInt16LE(8);
  const skipSubBlocks = offset => {
    while (offset < bytes.length) {
      const size = bytes[offset];
      offset += 1;
      if (size === 0) return offset;
      offset += size;
    }
    return offset;
  };
  let offset = 13 + ((bytes[10] & 0x80) ? 3 * (2 ** ((bytes[10] & 0x07) + 1)) : 0);
  let frames = 0;
  while (offset < bytes.length && frames < 2) {
    const introducer = bytes[offset];
    if (introducer === 0x2c) {
      frames++;
      const flags = bytes[offset + 9] ?? 0;
      offset += 10 + ((flags & 0x80) ? 3 * (2 ** ((flags & 0x07) + 1)) : 0) + 1;
      offset = skipSubBlocks(offset);
    } else if (introducer === 0x21) {
      offset = skipSubBlocks(offset + 2);
    } else {
      break;
    }
  }
  return facts('gif', width, height, frames > 1);
};

const readJpegFacts = bytes => {
  for (let offset = 2; offset + 9 < bytes.length;) {
    if (bytes[offset] !== 0xff) {
      offset++;
      continue;
    }
    const marker = bytes[offset + 1];
    if (marker === 0xd8 || marker === 0x01 || (marker >= 0xd0 && marker <= 0xd7) || marker === 0xff) {
      offset += marker === 0xff ? 1 : 2;
      continue;
    }
    if (marker >= 0xc0 && marker <= 0xcf && ![0xc4, 0xc8, 0xcc].includes(marker)) {
      return facts('jpeg', bytes.readUInt16BE(offset + 7), bytes.readUInt16BE(offset + 5));
    }
    offset += 2 + bytes.readUInt16BE(offset + 2);
  }
  return facts('jpeg');
};

const readWebpFacts = bytes => {
  const chunk = bytes.toString('latin1', 12, 16);
  if (chunk === 'VP8X' && bytes.length >= 30) {
    return facts('webp', 1 + bytes.readUIntLE(24, 3), 1 + bytes.readUIntLE(27, 3), Boolean(bytes[20] & 0x02));
  }
  if (chunk === 'VP8 ' && bytes.length >= 30) return facts('webp', bytes.readUInt16LE(26) & 0x3fff, bytes.readUInt16LE(28) & 0x3fff);
  if (chunk === 'VP8L' && bytes.length >= 25) {
    const bits = bytes.readUInt32LE(21);
    return facts('webp', (bits & 0x3fff) + 1, ((bits >> 14) & 0x3fff) + 1);
  }
  return facts('webp');
};

/**
 * Format, pixel size and animation of picture bytes, read from their headers (never decoded).
 *
 * @param {Buffer} bytes
 * @returns {{format: 'png'|'gif'|'jpeg'|'webp'|'svg'|null, width: number|null, height: number|null, animated: boolean}}
 */
export const readImageFacts = bytes => {
  if (!Buffer.isBuffer(bytes) || bytes.length < 4) return facts(null);
  if (bytes.subarray(0, 8).equals(Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]))) return readPngFacts(bytes);
  if (/^GIF8[79]a$/.test(bytes.toString('latin1', 0, 6))) return readGifFacts(bytes);
  if (bytes[0] === 0xff && bytes[1] === 0xd8) return readJpegFacts(bytes);
  if (bytes.toString('latin1', 0, 4) === 'RIFF' && bytes.toString('latin1', 8, 12) === 'WEBP') return readWebpFacts(bytes);
  const head = bytes.subarray(0, 2048).toString('utf8').replace(/^﻿/, '').trimStart();
  if (head.startsWith('<') && /<svg[\s>]/i.test(head)) return facts('svg');
  return facts(null);
};

/**
 * Whether the served raster file of the logo — the file logo.png was rendered from — is also kept unchanged, in its
 * served format and size, as `logo-original.<ext>`.
 *
 * @param {{imageFacts: ReturnType<typeof readImageFacts>, byteLength: number, drawnFromBytes: boolean,
 *   renderedWidth: number|null, renderedHeight: number|null, scale?: number}} input drawnFromBytes: logo.png was drawn
 *   on the canvas from this served file (not a screenshot of the element); rendered: the logo's box on the page in CSS
 *   pixels; kept only when the file is wider than rendered × scale (the drawing's width in logo.png)
 * @returns {{keep: boolean, reason: string}} reason: KEPT, NOT_DRAWN_FROM_BYTES, NOT_RASTER, ANIMATED, TOO_LARGE,
 *   UNKNOWN_SIZE, NOT_LARGER, OTHER_ASPECT_RATIO
 */
export const decideLogoOriginal = ({ imageFacts, byteLength, drawnFromBytes, renderedWidth, renderedHeight, scale = 2 }) => {
  if (!drawnFromBytes) return { keep: false, reason: 'NOT_DRAWN_FROM_BYTES' };
  if (!imageFacts || !RASTER_FORMATS.includes(imageFacts.format)) return { keep: false, reason: 'NOT_RASTER' };
  if (imageFacts.animated) return { keep: false, reason: 'ANIMATED' };
  if (byteLength > MAX_ORIGINAL_LOGO_BYTES) return { keep: false, reason: 'TOO_LARGE' };
  if (!imageFacts.width || !imageFacts.height || !renderedWidth || !renderedHeight) return { keep: false, reason: 'UNKNOWN_SIZE' };
  if (imageFacts.width <= renderedWidth * scale) return { keep: false, reason: 'NOT_LARGER' };
  const servedRatio = imageFacts.width / imageFacts.height;
  const renderedRatio = renderedWidth / renderedHeight;
  if (Math.abs(servedRatio - renderedRatio) / renderedRatio > ASPECT_RATIO_TOLERANCE) return { keep: false, reason: 'OTHER_ASPECT_RATIO' };
  return { keep: true, reason: 'KEPT' };
};

const largestIconSize = sizes => Math.max(0, ...String(sizes ?? '').split(/\s+/).map(size => parseInt(size, 10) || 0));

/**
 * The pictures the site declares as its logo, strongest signal first: the schema.org Organization logo, og:logo, then
 * the largest apple-touch-icon. Only http(s) addresses.
 *
 * @param {{jsonLdLogo?: string|null, ogLogo?: string|null, icons?: {rel: string, url: string, sizes?: string|null}[]}} raw
 * @returns {{source: string, url: string}[]}
 */
export const findDeclaredLogoCandidates = raw => {
  const touchIcons = (raw.icons ?? []).filter(icon => /apple-touch-icon/i.test(icon.rel ?? '') && icon.url)
    .sort((first, second) => largestIconSize(second.sizes) - largestIconSize(first.sizes));
  const candidates = [
    { source: 'schema.org', url: raw.jsonLdLogo ?? null },
    { source: 'og:logo', url: raw.ogLogo ?? null },
    ...touchIcons.slice(0, 1).map(icon => ({ source: 'apple-touch-icon', url: icon.url })),
  ];
  const seen = new Set();
  return candidates.filter(candidate => {
    if (!candidate.url || !/^https?:\/\//i.test(candidate.url) || seen.has(candidate.url)) return false;
    seen.add(candidate.url);
    return true;
  });
};

/**
 * Whether bytes of a declared logo are usable as the logo file: an SVG, or a still raster picture within the size cap.
 *
 * @param {ReturnType<typeof readImageFacts>} imageFacts
 * @param {number} byteLength
 * @returns {boolean}
 */
export const isUsableDeclaredLogo = (imageFacts, byteLength) => {
  if (byteLength > MAX_DECLARED_LOGO_BYTES) return false;
  if (imageFacts.format === 'svg') return true;
  return RASTER_FORMATS.includes(imageFacts.format) && !imageFacts.animated;
};

// ---- the logo ranking (rankLogoCandidates): the facts of lib/analysis/logo-candidates-page.mjs, scored in Node.
//
// Order of the places, strongest first (the base score of each tier):
//   1. homeLink       an img / svg / background (also ::before / ::after) inside a link to the start page that sits in a
//                     nav, [role=navigation] or the top 200 px of the page (not "the first <header>": a hero can be one)
//      topLogo        an element in a nav or the top 200 px whose own words name a logo or brand, without the home link
//   2. declared       the schema.org Organization logo and og:logo, each a candidate of its own
//      footer         a logo in the footer (its own logo word or a home link): kept, below the declared logo
//   3. appleTouchIcon the largest apple-touch-icon
//   4. favicon        the largest icon link
// Words match whole words only (`logo`, `brand`: "marketing" or "brandname" do not). Penalties always apply, a logo word
// never waives them: a generic icon (`icon`, `icons` as a word, e.g. `icon-ai.gif`) and a GIF lose.

export const LOGO_WORD = /(?:^|[^a-z0-9])(logo|brand)(?:[^a-z0-9]|$)/;
export const GENERIC_ICON_WORD = /(?:^|[^a-z0-9])icons?(?:[^a-z0-9]|$)/;
export const LOGO_TIER_SCORES = { homeLink: 100, topLogo: 80, declared: 60, footer: 45, appleTouchIcon: 30, favicon: 20 };
/** How many candidates an answer names. */
export const MAX_LOGO_CANDIDATES = 5;
/** The best candidate is clearly ahead when it reaches this score and leads the next one by at least LOGO_CLEAR_MARGIN. */
export const LOGO_CLEAR_MINIMUM_SCORE = 50;
export const LOGO_CLEAR_MARGIN = 15;

const urlKey = url => {
  try {
    const parsed = new URL(url);
    return parsed.host + parsed.pathname;
  } catch {
    return null;
  }
};

const isGifUrl = url => /\.gif$/i.test((() => {
  try { return new URL(url).pathname; } catch { return ''; }
})());

/**
 * Ranks the logo candidates of a page.
 *
 * @param {{elements?: object[], icons?: {rel: string, url: string, sizes?: string|null}[], jsonLdLogo?: string|null,
 *   ogLogo?: string|null, viewportWidth?: number}} facts What collectLogoFactsInPage() returned
 * @returns {{candidates: object[], decision: 'clear'|'unsure'|'none', margin: number|null}} candidates: at most
 *   MAX_LOGO_CANDIDATES, best first, each `{candidate (1…5), key, source, type, url, path, pseudo, width, height, score,
 *   confidence, declaredAs, reasons[]}`; `key` is the element's CSS path or the URL (it names the candidate again)
 */
export const rankLogoCandidates = facts => {
  const viewportWidth = facts.viewportWidth ?? 1280;
  const declared = [[facts.jsonLdLogo, 'schema.org'], [facts.ogLogo, 'og:logo']].filter(([url]) => url && /^https?:\/\//i.test(url));
  const declaredByKey = new Map(declared.map(([url, source]) => [urlKey(url), source]));
  const ranked = [];
  for (const element of facts.elements ?? []) {
    const ownWord = LOGO_WORD.test(element.ownWords ?? '');
    const nearWord = LOGO_WORD.test(element.nearWords ?? '');
    const atTop = element.top < 200 || (element.anchorTop !== null && element.anchorTop !== undefined && element.anchorTop < 200);
    let source = null;
    if (element.inHomeLink && (element.inNav || atTop) && !element.inFooter) source = 'homeLink';
    else if (ownWord && (element.inNav || element.top < 200) && !element.inFooter) source = 'topLogo';
    else if (element.inFooter && (ownWord || nearWord || element.inHomeLink)) source = 'footer';
    if (!source) continue;
    let score = LOGO_TIER_SCORES[source];
    const reasons = [source];
    if (ownWord) {
      score += 10;
      reasons.push('own logo word');
    } else if (nearWord) {
      score += 4;
      reasons.push('logo word of its link or wrapper');
    }
    const declaredAs = element.url ? declaredByKey.get(urlKey(element.url)) ?? null : null;
    if (declaredAs) {
      score += 8;
      reasons.push(`declared (${declaredAs})`);
    }
    if (element.left < viewportWidth / 2) score += 2;
    if (element.width >= 40 && element.width <= 420 && element.height <= 160) {
      score += 4;
      reasons.push('logo size');
    }
    if (GENERIC_ICON_WORD.test(element.ownWords ?? '')) {
      score -= 50;
      reasons.push('generic icon');
    }
    if (element.url && isGifUrl(element.url)) {
      score -= 20;
      reasons.push('GIF');
    }
    ranked.push({
      key: element.path, source, type: element.type, url: element.url ?? null, path: element.path, pseudo: element.pseudo ?? null,
      width: element.width, height: element.height, alt: element.alt ?? null, linksToStart: Boolean(element.inHomeLink),
      svgChars: element.svgChars ?? null, score, declaredAs, reasons,
    });
  }
  const hasElementWith = url => ranked.some(entry => entry.url && urlKey(entry.url) === urlKey(url));
  for (const [url, source] of declared) {
    if (hasElementWith(url) || ranked.some(entry => entry.source === 'declared' && urlKey(entry.url) === urlKey(url))) continue;
    ranked.push({ key: url, source: 'declared', type: 'declared', url, path: null, pseudo: null, width: null, height: null, alt: null, linksToStart: false, svgChars: null, score: LOGO_TIER_SCORES.declared + (isGifUrl(url) ? -20 : 0), declaredAs: source, reasons: [`declared (${source})`] });
  }
  const largestFirst = icons => [...icons].sort((first, second) => largestIconSize(second.sizes) - largestIconSize(first.sizes));
  const icons = (facts.icons ?? []).filter(icon => icon.url && /^https?:\/\//i.test(icon.url));
  const touchIcon = largestFirst(icons.filter(icon => /apple-touch-icon/.test(icon.rel ?? '')))[0] ?? null;
  const favicon = largestFirst(icons.filter(icon => /(^|\s)icon(\s|$)/.test(icon.rel ?? '')))[0] ?? null;
  for (const [icon, source] of [[touchIcon, 'appleTouchIcon'], [favicon, 'favicon']]) {
    if (!icon || hasElementWith(icon.url) || ranked.some(entry => entry.url && urlKey(entry.url) === urlKey(icon.url))) continue;
    ranked.push({ key: icon.url, source, type: 'icon', url: icon.url, path: null, pseudo: null, width: largestIconSize(icon.sizes) || null, height: largestIconSize(icon.sizes) || null, alt: null, linksToStart: false, svgChars: null, score: LOGO_TIER_SCORES[source] + (isGifUrl(icon.url) ? -20 : 0), declaredAs: null, reasons: [source] });
  }
  // stable: equal scores keep page order
  const sorted = ranked.map((entry, index) => ({ entry, index })).sort((first, second) => second.entry.score - first.entry.score || first.index - second.index).map(({ entry }) => entry);
  // one candidate per picture: the same URL or the same element twice keeps its best entry
  const seen = new Set();
  const unique = sorted.filter(entry => {
    const identity = entry.url ? `url:${urlKey(entry.url)}` : `path:${entry.path}`;
    if (seen.has(identity)) return false;
    seen.add(identity);
    return true;
  });
  const top = unique.slice(0, MAX_LOGO_CANDIDATES);
  const weights = top.map(entry => Math.exp(entry.score / 12));
  const totalWeight = weights.reduce((sum, weight) => sum + weight, 0);
  // a penalised candidate (a generic icon, a GIF) keeps a low confidence even when it is the only one
  const candidates = top.map((entry, index) => ({
    candidate: index + 1, ...entry,
    confidence: Math.round((weights[index] / totalWeight) * Math.min(1, Math.max(0, entry.score) / 60) * (isPenalised(entry) ? 0.3 : 1) * 100) / 100,
  }));
  return { candidates, ...decideLogo(candidates) };
};

const isPenalised = candidate => (candidate.reasons ?? []).some(reason => reason === 'generic icon' || reason === 'GIF');

/**
 * @param {{score: number, reasons?: string[]}[]} candidates Ranked, best first; a penalised best (a generic icon, a
 *   GIF) is never clear
 * @returns {{decision: 'clear'|'unsure'|'none', margin: number|null}} clear: the best is far enough ahead to be stored
 *   without asking; unsure: list the candidates and let someone choose
 */
export const decideLogo = candidates => {
  if (candidates.length === 0) return { decision: 'none', margin: null };
  const margin = candidates.length > 1 ? candidates[0].score - candidates[1].score : null;
  const clear = candidates[0].score >= LOGO_CLEAR_MINIMUM_SCORE && (margin === null || margin >= LOGO_CLEAR_MARGIN) && !isPenalised(candidates[0]);
  return { decision: clear ? 'clear' : 'unsure', margin };
};
