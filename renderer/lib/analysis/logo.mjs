// The logo of a page: candidates (lib/analysis/logo-candidates-page.mjs reads the facts in the page,
// logo-select.mjs ranks them), the files of one candidate (logo.svg / logo.png / logo-original.<ext>, or the declared
// picture as logo.<ext>) and a contact sheet of the candidates (logo-candidates.png). Bytes come from the page's
// network buffer, an element as the browser painted it, or (only for a declared picture or an icon the page did not
// load) the guarded fetch with a cap of its own.
import { collectLogoFactsInPage } from './logo-candidates-page.mjs';
import { exportLogoInPage } from './logo-page.mjs';
import { MAX_DECLARED_LOGO_BYTES, decideLogo, decideLogoOriginal, isUsableDeclaredLogo, rankLogoCandidates, readImageFacts } from './logo-select.mjs';
import { sanitizeSvg } from './svg.mjs';

const file = (kind, name, mimeType, sourceUrl, bytes, extra = {}) => ({ kind, name, mimeType, sourceUrl, size: bytes.length, content: bytes.toString('base64'), ...extra });

/** What an answer says of a candidate (no SVG text, no bytes). */
export const describeLogoCandidate = candidate => ({
  candidate: candidate.candidate, key: candidate.key, source: candidate.source, type: candidate.type, url: candidate.url,
  selector: candidate.path, pseudo: candidate.pseudo, width: candidate.width, height: candidate.height, alt: candidate.alt,
  score: candidate.score, confidence: candidate.confidence, declaredAs: candidate.declaredAs, reasons: candidate.reasons,
});

/**
 * @param {import('playwright-core').Page} page
 * @param {string|null} scopePath CSS path of a subtree (a ref's element) to search instead of the page
 * @returns {Promise<{reason: string, candidates: object[], decision: string, margin: number|null}>}
 */
export const findLogoCandidates = async (page, scopePath = null) => {
  const facts = await page.evaluate(collectLogoFactsInPage, { scopePath });
  if (facts?.error) return { reason: facts.error, candidates: [], decision: 'none', margin: null };
  return { reason: 'OK', ...rankLogoCandidates(facts) };
};

/**
 * The files of one logo candidate.
 *
 * @param {{page: import('playwright-core').Page, candidate: object, fetchBytes: (url: string, maxBytes?: number) => Promise<{body?: Buffer, mimeType?: string, reason?: string}>}} target
 * @returns {Promise<{files: object[], skipped: object[], usable: boolean}>} usable false: a declared picture or icon
 *   that is no SVG or still picture within the cap (the next candidate may stand in)
 */
export const exportLogoCandidate = async ({ page, candidate, fetchBytes }) => {
  const files = [];
  const skipped = [];
  const pageUrl = page.url();
  if (!candidate.path) {
    // a declared picture or an icon: the file itself, if it is a usable logo file
    const fetched = await fetchBytes(candidate.url, MAX_DECLARED_LOGO_BYTES);
    if (!fetched.body) return { files, skipped: [{ kind: 'logo', sourceUrl: candidate.url, reason: fetched.reason ?? 'FETCH_FAILED' }], usable: false };
    const imageFacts = readImageFacts(fetched.body);
    if (!isUsableDeclaredLogo(imageFacts, fetched.body.length)) return { files, skipped: [{ kind: 'logo', sourceUrl: candidate.url, reason: 'NOT_A_LOGO_FILE' }], usable: false };
    const isSvg = imageFacts.format === 'svg';
    const bytes = isSvg ? Buffer.from(sanitizeSvg(fetched.body.toString('utf8')), 'utf8') : fetched.body;
    const extension = imageFacts.format === 'jpeg' ? 'jpg' : imageFacts.format;
    const declared = candidate.declaredAs ?? (candidate.source === 'appleTouchIcon' ? 'apple-touch-icon' : candidate.source);
    files.push(file('logo', `logo.${extension}`, isSvg ? 'image/svg+xml' : `image/${imageFacts.format}`, candidate.url, bytes, {
      declared, note: `declared by the site (${declared}); no logo element chosen on the page`,
      ...(isSvg ? { sanitized: true } : { width: imageFacts.width, height: imageFacts.height }),
    }));
    return { files, skipped, usable: true };
  }
  // an element: the logo as seen, drawing plus its surface (a wrapper's background and radius), PNG on a transparent canvas
  let rasterDataUrl = null;
  let served = null;
  if (candidate.type !== 'svg' && candidate.url) {
    const fetched = await fetchBytes(candidate.url);
    if (fetched.body) {
      const imageFacts = readImageFacts(fetched.body);
      const isSvg = imageFacts.format === 'svg' || (imageFacts.format === null && (/svg/.test(fetched.mimeType ?? '') || /\.svg(\?|$)/i.test(candidate.url)));
      const bytes = isSvg ? Buffer.from(sanitizeSvg(fetched.body.toString('utf8')), 'utf8') : fetched.body;
      // an SVG file is the same logo as a vector: kept as logo.svg; a raster file is decided after the drawing
      if (isSvg) files.push(file('logo', 'logo.svg', 'image/svg+xml', candidate.url, bytes, { sanitized: true }));
      else served = { bytes, imageFacts, mimeType: fetched.mimeType };
      if (bytes.length <= 5_000_000) rasterDataUrl = `data:${isSvg ? 'image/svg+xml' : (fetched.mimeType || 'image/png')};base64,${bytes.toString('base64')}`;
    } else {
      skipped.push({ kind: 'logo', sourceUrl: candidate.url, reason: fetched.reason ?? 'FETCH_FAILED' });
    }
  }
  const exported = await page.evaluate(exportLogoInPage, { path: candidate.path, rasterDataUrl, scale: 2 }).catch(error => ({ error: String(error.message ?? error) }));
  const surface = exported.background ? { background: exported.background, radius: exported.radius } : {};
  if (exported.svg) files.push(file('logo', 'logo.svg', 'image/svg+xml', pageUrl, Buffer.from(sanitizeSvg(exported.svg), 'utf8'), { sanitized: true, selfContained: true, ...surface }));
  if (exported.svgOnDark) files.push(file('logo', 'logo-on-dark.svg', 'image/svg+xml', pageUrl, Buffer.from(sanitizeSvg(exported.svgOnDark), 'utf8'), { sanitized: true, selfContained: true, note: 'the light drawing without its surface, for dark backgrounds' }));
  if (exported.png) {
    files.push(file('logo', 'logo.png', 'image/png', pageUrl, Buffer.from(exported.png.split(',')[1], 'base64'), { transparent: true, scale: 2, ...surface }));
  } else {
    // the canvas could not draw it: the element as rendered, without the page background
    const picture = await page.locator(`css=${candidate.path}`).first().screenshot({ type: 'png', omitBackground: true, timeout: 8000, animations: 'disabled' }).catch(() => null);
    if (picture) files.push(file('logo', 'logo.png', 'image/png', pageUrl, picture, { rendered: true, transparent: false, note: exported.pngError ?? exported.error ?? null }));
  }
  // the served file that logo.png was rendered from, kept unchanged beside it only when it adds resolution
  if (served) {
    const decision = decideLogoOriginal({
      imageFacts: served.imageFacts, byteLength: served.bytes.length, drawnFromBytes: Boolean(exported.png) && !exported.svg,
      renderedWidth: exported.logoWidth ?? null, renderedHeight: exported.logoHeight ?? null, scale: 2,
    });
    if (decision.keep) {
      const extension = served.imageFacts.format === 'jpeg' ? 'jpg' : served.imageFacts.format;
      files.push(file('logo', `logo-original.${extension}`, `image/${served.imageFacts.format}`, candidate.url, served.bytes, { width: served.imageFacts.width, height: served.imageFacts.height, note: 'the logo as served, larger than logo.png' }));
    }
  }
  return { files, skipped, usable: true };
};

/**
 * The logo files of a page when the best candidate is clearly ahead; otherwise none, and the candidates are named.
 * A declared picture or icon that is no usable logo file drops out and the ranking is decided again.
 *
 * @param {{page: import('playwright-core').Page, fetchBytes: Function, ranking?: object}} target
 * @returns {Promise<{files: object[], skipped: object[], ranking: object, chosen: object|null}>}
 */
export const exportBestLogo = async ({ page, fetchBytes, ranking = null }) => {
  const found = ranking ?? await findLogoCandidates(page);
  const skipped = [];
  let candidates = [...found.candidates];
  while (candidates.length) {
    const { decision } = decideLogo(candidates);
    if (decision !== 'clear') {
      skipped.push({ kind: 'logo', reason: 'UNSURE', message: 'no candidate is clearly ahead: list the candidates and choose one', candidates: candidates.map(describeLogoCandidate) });
      return { files: [], skipped, ranking: found, chosen: null };
    }
    const exported = await exportLogoCandidate({ page, candidate: candidates[0], fetchBytes });
    skipped.push(...exported.skipped);
    if (exported.usable && exported.files.length) return { files: exported.files, skipped, ranking: found, chosen: candidates[0] };
    candidates = candidates.slice(1);
  }
  skipped.push({ kind: 'logo', reason: 'NOT_FOUND' });
  return { files: [], skipped, ranking: found, chosen: null };
};

/**
 * Runs in the page: one PNG with a tile per candidate (its picture, its number, confidence and place). Self-contained.
 *
 * @param {{tiles: {label: string, dataUrl: string|null}[]}} input
 */
export async function drawLogoContactSheetInPage({ tiles }) {
  const tileWidth = 240;
  const tileHeight = 150;
  const pictureHeight = 110;
  const canvas = document.createElement('canvas');
  canvas.width = tileWidth * tiles.length;
  canvas.height = tileHeight;
  const context = canvas.getContext('2d');
  context.fillStyle = '#ffffff';
  context.fillRect(0, 0, canvas.width, canvas.height);
  for (const [index, tile] of tiles.entries()) {
    const left = index * tileWidth;
    // a checkerboard shows transparency
    for (let y = 0; y < pictureHeight; y += 10) for (let x = 0; x < tileWidth - 10; x += 10) {
      context.fillStyle = ((x + y) / 10) % 2 === 0 ? '#eeeeee' : '#ffffff';
      context.fillRect(left + 5 + x, 5 + y, 10, 10);
    }
    if (tile.dataUrl) {
      try {
        const image = new Image();
        image.src = tile.dataUrl;
        await image.decode();
        const width = image.naturalWidth || 200;
        const height = image.naturalHeight || 100;
        const scale = Math.min((tileWidth - 20) / width, (pictureHeight - 10) / height, 4);
        context.drawImage(image, left + 5 + ((tileWidth - 10) - width * scale) / 2, 5 + ((pictureHeight) - height * scale) / 2, width * scale, height * scale);
      } catch {
        tile.label += ' (no picture)';
      }
    }
    context.strokeStyle = '#cccccc';
    context.strokeRect(left + 0.5, 0.5, tileWidth - 1, tileHeight - 1);
    context.fillStyle = '#111111';
    context.font = '13px sans-serif';
    context.fillText(tile.label.slice(0, 34), left + 8, pictureHeight + 26);
  }
  return canvas.toDataURL('image/png');
}

/**
 * The contact sheet of the candidates as PNG bytes, or null when the page cannot draw it.
 *
 * @param {{page: import('playwright-core').Page, candidates: object[], fetchBytes: Function}} target
 * @returns {Promise<Buffer|null>}
 */
export const buildLogoContactSheet = async ({ page, candidates, fetchBytes }) => {
  if (candidates.length === 0) return null;
  const tiles = [];
  for (const candidate of candidates) {
    let dataUrl = null;
    if (candidate.path) {
      const picture = await page.locator(`css=${candidate.path}`).first().screenshot({ type: 'png', omitBackground: true, timeout: 8000, animations: 'disabled' }).catch(() => null);
      if (picture) dataUrl = `data:image/png;base64,${picture.toString('base64')}`;
    } else if (candidate.url) {
      const fetched = await fetchBytes(candidate.url, MAX_DECLARED_LOGO_BYTES);
      if (fetched.body) {
        const format = readImageFacts(fetched.body).format;
        if (format === 'svg') dataUrl = `data:image/svg+xml;base64,${Buffer.from(sanitizeSvg(fetched.body.toString('utf8')), 'utf8').toString('base64')}`;
        else if (format) dataUrl = `data:image/${format};base64,${fetched.body.toString('base64')}`;
      }
    }
    tiles.push({ label: `${candidate.candidate} · ${Math.round(candidate.confidence * 100)} % · ${candidate.source}`, dataUrl });
  }
  const png = await page.evaluate(drawLogoContactSheetInPage, { tiles }).catch(() => null);
  return typeof png === 'string' && png.startsWith('data:image/png;base64,') ? Buffer.from(png.split(',')[1], 'base64') : null;
};
