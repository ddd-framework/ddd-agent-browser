// Picture bytes for the logo tests, built in code: a solid RGB PNG of any size, a GIF of one or several 1×1 frames
// (the animated one stands in for a large animated feature icon), a JPEG and a WebP header, and the HTML of the fixture
// pages where a generic icon sits next to the logo.
import zlib from 'node:zlib';

const crcTable = Array.from({ length: 256 }, (_, index) => {
  let value = index;
  for (let bit = 0; bit < 8; bit++) value = value & 1 ? 0xedb88320 ^ (value >>> 1) : value >>> 1;
  return value >>> 0;
});
const crc32 = bytes => {
  let crc = 0xffffffff;
  for (const byte of bytes) crc = crcTable[(crc ^ byte) & 0xff] ^ (crc >>> 8);
  return (crc ^ 0xffffffff) >>> 0;
};
const pngChunk = (type, data) => {
  const length = Buffer.alloc(4);
  length.writeUInt32BE(data.length);
  const typeAndData = Buffer.concat([Buffer.from(type, 'latin1'), data]);
  const crc = Buffer.alloc(4);
  crc.writeUInt32BE(crc32(typeAndData));
  return Buffer.concat([length, typeAndData, crc]);
};

/**
 * @param {number} width
 * @param {number} height
 * @param {[number, number, number]} rgb
 * @param {{animated?: boolean}} options animated: an acTL chunk before the image data (an APNG)
 * @returns {Buffer}
 */
export const solidPng = (width, height, rgb, { animated = false } = {}) => {
  const header = Buffer.alloc(13);
  header.writeUInt32BE(width, 0);
  header.writeUInt32BE(height, 4);
  header[8] = 8;
  header[9] = 2;
  const row = Buffer.concat([Buffer.from([0]), Buffer.from(Array.from({ length: width }, () => rgb).flat())]);
  const chunks = [pngChunk('IHDR', header)];
  if (animated) chunks.push(pngChunk('acTL', Buffer.from([0, 0, 0, 2, 0, 0, 0, 0])));
  chunks.push(pngChunk('IDAT', zlib.deflateSync(Buffer.concat(Array.from({ length: height }, () => row)))), pngChunk('IEND', Buffer.alloc(0)));
  return Buffer.concat([Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]), ...chunks]);
};

/**
 * A GIF of 1×1 frames with a NETSCAPE loop extension; the logical screen says width × height.
 *
 * @param {number} frames
 * @param {{width?: number, height?: number}} options
 * @returns {Buffer}
 */
export const gifWithFrames = (frames, { width = 1, height = 1 } = {}) => {
  const screen = Buffer.alloc(7);
  screen.writeUInt16LE(width, 0);
  screen.writeUInt16LE(height, 2);
  screen[4] = 0x80;
  const palette = Buffer.from([0, 0, 0, 255, 255, 255]);
  const loop = Buffer.from([0x21, 0xff, 0x0b, ...Buffer.from('NETSCAPE2.0', 'latin1'), 0x03, 0x01, 0x00, 0x00, 0x00]);
  const frame = Buffer.from([0x21, 0xf9, 0x04, 0x00, 0x0a, 0x00, 0x00, 0x00, 0x2c, 0, 0, 0, 0, 1, 0, 1, 0, 0x00, 0x02, 0x02, 0x44, 0x01, 0x00]);
  return Buffer.concat([Buffer.from('GIF89a', 'latin1'), screen, palette, loop, ...Array.from({ length: frames }, () => frame), Buffer.from([0x3b])]);
};

/** The start of a baseline JPEG with its frame header (SOF0) of width × height; enough for readImageFacts(). */
export const jpegHeader = (width, height) => {
  const app0 = Buffer.from([0xff, 0xe0, 0x00, 0x10, ...Buffer.from('JFIF\0', 'latin1'), 1, 1, 0, 0, 1, 0, 1, 0, 0]);
  const sof = Buffer.from([0xff, 0xc0, 0x00, 0x11, 0x08, height >> 8, height & 0xff, width >> 8, width & 0xff, 0x03, 1, 0x22, 0, 2, 0x11, 1, 3, 0x11, 1]);
  return Buffer.concat([Buffer.from([0xff, 0xd8]), app0, sof, Buffer.from([0xff, 0xd9])]);
};

/** The start of an extended WebP (VP8X) of width × height, with the animation flag when asked. */
export const webpHeader = (width, height, { animated = false } = {}) => {
  const bytes = Buffer.alloc(30);
  bytes.write('RIFF', 0, 'latin1');
  bytes.writeUInt32LE(22, 4);
  bytes.write('WEBPVP8X', 8, 'latin1');
  bytes.writeUInt32LE(10, 16);
  bytes[20] = animated ? 0x02 : 0x00;
  bytes.writeUIntLE(width - 1, 24, 3);
  bytes.writeUIntLE(height - 1, 27, 3);
  return bytes;
};

/** The animated feature icon next to the logo (an `icon-*.gif`, as large as such icons are served). */
export const ANIMATED_ICON_GIF = gifWithFrames(2, { width: 48, height: 48 });
/** The logo as served at the size it is shown (160 × 40). */
export const LOGO_PNG = solidPng(160, 40, [0x0a, 0x7d, 0x5c]);
/** The logo as served four times as large as it is shown (640 × 160). */
export const LARGE_LOGO_PNG = solidPng(640, 160, [0x0a, 0x7d, 0x5c]);
/** The logo a site only declares (schema.org / og:logo), square. */
export const DECLARED_LOGO_PNG = solidPng(180, 180, [0xe4, 0x57, 0x2e]);

const page = (title, head, body) => `<!doctype html><html lang="en"><head><meta charset="utf-8"><title>${title}</title>${head}</head><body style="margin:0">${body}<main><h1>${title}</h1><p>A page for the logo tests.</p></main></body></html>`;
const organization = logo => `<script type="application/ld+json">{"@context":"https://schema.org","@type":"Organization","name":"Example","logo":"${logo}"}</script>`;
const HEADER_STYLE = 'display:flex;align-items:center;gap:16px;padding:16px 32px';

/**
 * The logo pages of fixtures.test, by path.
 *
 * - `/logo-icon-beside`: the logo in the start link of a brand wrapper whose background is the animated icon, the icon
 *   next to it in the same link; the logo is the only one exported, logo.png only.
 * - `/logo-large-original`: the logo served at 4× its shown size: logo.png and logo-original.png.
 * - `/logo-declared-only`: only the icon in the header; the site declares its logo in JSON-LD and og:logo.
 */
export const LOGO_PAGES = {
  '/logo-icon-beside': () => page('Logo beside an icon', organization('/brand/example-logo.png'),
    `<header style="${HEADER_STYLE}"><div class="brand-bar" style="background-image:url(/img/icon-ai.gif)"><a href="/" class="brand-link">`
    + '<img src="/img/icon-ai.gif" class="feature-icon" alt="AI" width="48" height="48">'
    + '<img src="/brand/example-logo.png" alt="Example" width="160" height="40"></a></div>'
    + '<nav><a href="/a">Products</a><a href="/b">About</a></nav></header>'),
  '/logo-large-original': () => page('Logo larger than shown', '',
    `<header style="${HEADER_STYLE}"><a href="/"><img src="/brand/example-logo-large.png" alt="Example" width="160" height="40"></a>`
    + '<a href="/ai"><img src="/img/icon-ai.gif" alt="AI" width="48" height="48"></a></header>'),
  '/logo-declared-only': () => page('Logo only declared', organization('/brand/example-declared-logo.png') + '<meta property="og:logo" content="/brand/example-declared-logo.png">',
    `<header style="${HEADER_STYLE}"><a href="/"><img src="/img/icon-ai.gif" alt="AI" width="48" height="48"></a><nav><a href="/a">Products</a></nav></header>`),
  '/img/icon-ai.gif': () => ({ type: 'image/gif', body: ANIMATED_ICON_GIF }),
  '/brand/example-logo.png': () => ({ type: 'image/png', body: LOGO_PNG }),
  '/brand/example-logo-large.png': () => ({ type: 'image/png', body: LARGE_LOGO_PNG }),
  '/brand/example-declared-logo.png': () => ({ type: 'image/png', body: DECLARED_LOGO_PNG }),
};
