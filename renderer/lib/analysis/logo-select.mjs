// What the logo export keeps besides logo.png, decided in Node from the bytes (pure functions, no page):
//   - readImageFacts(): format, size and animation of picture bytes from their headers (PNG, GIF, JPEG, WebP, SVG);
//   - decideLogoOriginal(): logo.png is the logo element's served raster file drawn on a canvas at `scale` × its size
//     on the page; that very file is kept unchanged as `logo-original.<ext>` only when it adds resolution — logo.png
//     was drawn from it (not the screenshot fallback), it is a still picture, more than `scale` × as wide as the logo
//     on the page and of the same aspect ratio. An animated GIF or a file no larger than the drawing is not kept;
//   - findDeclaredLogoCandidates(): the pictures a site declares as its logo (schema.org Organization logo, og:logo,
//     apple-touch-icon), in that order, for a page where no visible element qualifies as the logo.

export const MAX_ORIGINAL_LOGO_BYTES = 2_000_000;
export const MAX_DECLARED_LOGO_BYTES = 2_000_000;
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
