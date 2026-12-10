// The marked pictures of a picture list: `page` = the page area of the asked pictures, taken viewport by viewport at
// half scale (pages reveal pictures on scroll, fixed bars would cover them), stitched, with a frame and the id drawn on
// the finished picture; `sheet` = tiles made from the picture files the tab loaded (pictures off screen, in a carousel
// or not yet revealed show there too); `crop` = each picture's card as painted. Also the marks of a screenshot. All
// drawing runs in a blank page of its own context (createImageBitmap on bytes, an OffscreenCanvas), never in the
// foreign page: its scripts and its Content-Security-Policy do not reach the drawing.

import { CARD_BELOW_PICTURE, locatorSelectorOf } from './picture-context.mjs';

/** Scale of the page picture (CSS px → picture px) */
export const PICTURE_SCALE = 0.5;
export const PICTURE_JPEG_QUALITY = 70;
/** How long one viewport waits at most for its pictures to stand (loaded, fully opaque, box unchanged) */
export const VIEWPORT_WAIT_MS = 1500;
/** The interval of the wait's samples */
export const VIEWPORT_SAMPLE_MS = 100;
/** Width of a sheet, a crop picture and a marked screenshot (picture px); columns and tile sizes */
export const SHEET_WIDTH = 640;
export const SHEET_COLUMNS = 4;
const SHEET_TILE_PICTURE = 150;
const SHEET_TILE_LABEL = 22;
export const CROP_COLUMNS = 2;
const CROP_TILE_PICTURE = 420;
/** Height of a card crop (CSS px) at most */
const CROP_MAX_HEIGHT = 900;
/** Bytes of one picture file a sheet decodes at most (a larger one is taken as painted, from the page) */
const SHEET_MAX_FILE_BYTES = 4_000_000;
const SHEET_MAX_TOTAL_BYTES = 40_000_000;
export const MARK_COLOUR = '#e6007e';

/**
 * Runs in the page: hides fixed and sticky bars (at most half a viewport high) until restoreBarsInPage(); returns how
 * many. Self-contained.
 */
export function hideBarsInPage({ attribute }) {
  let count = 0;
  const limit = window.innerHeight / 2;
  let visited = 0;
  for (const element of document.querySelectorAll('body *')) {
    if (++visited > 20_000) break;
    const style = getComputedStyle(element);
    if (style.position !== 'fixed' && style.position !== 'sticky') continue;
    if (style.display === 'none' || style.visibility === 'hidden') continue;
    const rect = element.getBoundingClientRect();
    if (rect.height === 0 || rect.height > limit) continue;
    element.setAttribute(attribute, element.style.getPropertyValue('visibility') + '|' + element.style.getPropertyPriority('visibility'));
    element.style.setProperty('visibility', 'hidden', 'important');
    count++;
  }
  return count;
}

/** Runs in the page: undoes hideBarsInPage(). Self-contained. */
export function restoreBarsInPage({ attribute }) {
  for (const element of document.querySelectorAll(`[${attribute}]`)) {
    const [value, priority] = (element.getAttribute(attribute) ?? '|').split('|');
    if (value) element.style.setProperty('visibility', value, priority);
    else element.style.removeProperty('visibility');
    element.removeAttribute(attribute);
  }
}

/**
 * Runs in the page: scrolls to `y`, then waits until the shown pictures in the viewport stand: a picture element has
 * loaded (complete, a natural size), every picture is fully opaque (the product of its ancestors' opacity) and its box
 * did not move since the last sample; at most `maxWaitMs`. Returns the scroll position, the wait and the boxes of the
 * pictures in view (page coordinates). Self-contained.
 *
 * @param {{y: number, selectors: string[], maxWaitMs: number, sampleMs: number}} input
 */
export async function settleViewportInPage({ y, selectors, maxWaitMs, sampleMs }) {
  // the element that scrolls the page: the document, or (a page whose body or wrapper scrolls) that element
  const scrollerOf = () => {
    const root = document.scrollingElement ?? document.documentElement;
    if (root.scrollHeight > window.innerHeight + 1) return null;
    for (const element of [document.body, ...(document.body?.children ?? [])]) {
      if (!element) continue;
      const style = getComputedStyle(element);
      if (/(auto|scroll)/.test(style.overflowY) && element.scrollHeight > element.clientHeight + 1 && element.clientHeight >= window.innerHeight * 0.6) return element;
    }
    return null;
  };
  const scroller = scrollerOf();
  // instant: a page with `scroll-behavior: smooth` would still be on its way when the picture is taken
  if (scroller) scroller.scrollTo({ top: y, left: 0, behavior: 'instant' });
  else window.scrollTo({ top: y, left: 0, behavior: 'instant' });
  const offsetY = () => window.scrollY + (scroller ? scroller.scrollTop : 0);
  const frame = () => new Promise(resolve => requestAnimationFrame(() => resolve()));
  await frame();
  await frame();
  const startedAt = performance.now();
  const elements = selectors.map(selector => {
    try { return document.querySelector(selector); } catch { return null; }
  });
  const read = () => {
    const viewportHeight = window.innerHeight;
    return elements.map(element => {
      if (!element) return null;
      const rect = element.getBoundingClientRect();
      if (rect.bottom <= 0 || rect.top >= viewportHeight || rect.width === 0 || rect.height === 0) return null;
      let opacity = 1;
      for (let current = element; current; current = current.parentElement) opacity *= Number(getComputedStyle(current).opacity);
      const loaded = element.localName !== 'img' || (element.complete && element.naturalWidth > 0);
      return { x: rect.left + window.scrollX, y: rect.top + offsetY(), width: rect.width, height: rect.height, opacity, loaded };
    });
  };
  let previous = read();
  let pending = 0;
  let timedOut = false;
  for (;;) {
    await new Promise(resolve => setTimeout(resolve, sampleMs));
    const current = read();
    pending = 0;
    for (const [index, facts] of current.entries()) {
      if (!facts) continue;
      const before = previous[index];
      const moved = !before || Math.abs(before.x - facts.x) > 1 || Math.abs(before.y - facts.y) > 1 || Math.abs(before.width - facts.width) > 1 || Math.abs(before.height - facts.height) > 1;
      if (!facts.loaded || facts.opacity < 0.99 || moved) pending++;
    }
    previous = current;
    if (pending === 0) break;
    if (performance.now() - startedAt >= maxWaitMs) {
      timedOut = true;
      break;
    }
  }
  const boxes = {};
  for (const [index, facts] of previous.entries()) {
    if (facts) boxes[index] = { x: Math.round(facts.x), y: Math.round(facts.y), width: Math.round(facts.width), height: Math.round(facts.height) };
  }
  return { scrollY: offsetY(), windowY: window.scrollY, waitedMs: Math.round(performance.now() - startedAt), timedOut, pending, boxes };
}

/**
 * Runs in the page: draws the parts on one canvas and the marks on top; returns a JPEG as base64. Self-contained.
 *
 * @param {{width: number, height: number, parts: {content: string, top: number, cropFrom: number, cropTo: number}[],
 *   marks: {label: string, x: number, y: number, width: number, height: number}[], scale: number, quality: number,
 *   colour: string}} input parts in picture px: `top` where the part goes, cropFrom / cropTo the rows of the part
 */
export async function composeMarkedPictureInPage({ width, height, parts, marks, quality, colour }) {
  const bytesOf = base64 => Uint8Array.from(atob(base64), character => character.charCodeAt(0));
  const canvas = new OffscreenCanvas(width, height);
  const context = canvas.getContext('2d');
  context.fillStyle = '#ffffff';
  context.fillRect(0, 0, width, height);
  for (const part of parts) {
    const bitmap = await createImageBitmap(new Blob([bytesOf(part.content)], { type: 'image/jpeg' }));
    const rows = Math.max(0, Math.min(part.cropTo, bitmap.height) - part.cropFrom);
    if (rows > 0) context.drawImage(bitmap, 0, part.cropFrom, bitmap.width, rows, 0, part.top, bitmap.width, rows);
    bitmap.close();
  }
  context.font = 'bold 13px Arial, Helvetica, sans-serif';
  context.textBaseline = 'top';
  for (const mark of marks) {
    context.strokeStyle = colour;
    context.lineWidth = 2;
    context.strokeRect(mark.x + 1, mark.y + 1, Math.max(2, mark.width - 2), Math.max(2, mark.height - 2));
    const labelWidth = Math.ceil(context.measureText(mark.label).width) + 8;
    const labelX = Math.max(0, Math.min(mark.x, width - labelWidth));
    const labelY = Math.max(0, Math.min(mark.y, height - 18));
    context.fillStyle = colour;
    context.fillRect(labelX, labelY, labelWidth, 18);
    context.fillStyle = '#ffffff';
    context.fillText(mark.label, labelX + 4, labelY + 3);
  }
  const blob = await canvas.convertToBlob({ type: 'image/jpeg', quality: quality / 100 });
  const buffer = new Uint8Array(await blob.arrayBuffer());
  let binary = '';
  for (let offset = 0; offset < buffer.length; offset += 0x8000) binary += String.fromCharCode(...buffer.subarray(offset, offset + 0x8000));
  return btoa(binary);
}

/**
 * Runs in the page: a sheet of tiles (picture fitted, label below) as JPEG base64. Self-contained.
 *
 * @param {{tiles: {label: string, content: string|null, mimeType: string|null}[], columns: number, width: number,
 *   pictureHeight: number, labelHeight: number, quality: number, colour: string}} input
 */
export async function composeSheetInPage({ tiles, columns, width, pictureHeight, labelHeight, quality, colour }) {
  const bytesOf = base64 => Uint8Array.from(atob(base64), character => character.charCodeAt(0));
  const tileWidth = Math.floor(width / columns);
  const tileHeight = pictureHeight + labelHeight;
  const rows = Math.ceil(tiles.length / columns);
  const canvas = new OffscreenCanvas(width, Math.max(1, rows * tileHeight));
  const context = canvas.getContext('2d');
  context.fillStyle = '#ffffff';
  context.fillRect(0, 0, canvas.width, canvas.height);
  context.textBaseline = 'top';
  const missing = [];
  for (const [index, tile] of tiles.entries()) {
    const left = (index % columns) * tileWidth;
    const top = Math.floor(index / columns) * tileHeight;
    let drawn = false;
    if (tile.content) {
      try {
        const bitmap = await createImageBitmap(new Blob([bytesOf(tile.content)], { type: tile.mimeType ?? 'application/octet-stream' }));
        const scale = Math.min((tileWidth - 8) / bitmap.width, (pictureHeight - 8) / bitmap.height, 1);
        const drawWidth = bitmap.width * scale;
        const drawHeight = bitmap.height * scale;
        context.drawImage(bitmap, left + (tileWidth - drawWidth) / 2, top + (pictureHeight - drawHeight) / 2, drawWidth, drawHeight);
        bitmap.close();
        drawn = true;
      } catch {
        drawn = false;
      }
    }
    if (!drawn) {
      missing.push(index);
      context.fillStyle = '#eeeeee';
      context.fillRect(left + 4, top + 4, tileWidth - 8, pictureHeight - 8);
      context.fillStyle = '#666666';
      context.font = '12px Arial, Helvetica, sans-serif';
      context.fillText('no picture', left + 10, top + pictureHeight / 2 - 6);
    }
    context.strokeStyle = '#cccccc';
    context.lineWidth = 1;
    context.strokeRect(left + 0.5, top + 0.5, tileWidth - 1, tileHeight - 1);
    const [id, ...rest] = tile.label.split(' ');
    context.font = 'bold 13px Arial, Helvetica, sans-serif';
    const idWidth = Math.ceil(context.measureText(id).width) + 8;
    context.fillStyle = colour;
    context.fillRect(left + 4, top + pictureHeight + 2, idWidth, 18);
    context.fillStyle = '#ffffff';
    context.fillText(id, left + 8, top + pictureHeight + 5);
    context.fillStyle = '#111111';
    context.font = '12px Arial, Helvetica, sans-serif';
    let caption = rest.join(' ');
    while (caption && context.measureText(caption).width > tileWidth - idWidth - 14) caption = `${caption.slice(0, -2)}…`;
    context.fillText(caption, left + idWidth + 8, top + pictureHeight + 5);
  }
  const blob = await canvas.convertToBlob({ type: 'image/jpeg', quality: quality / 100 });
  const buffer = new Uint8Array(await blob.arrayBuffer());
  let binary = '';
  for (let offset = 0; offset < buffer.length; offset += 0x8000) binary += String.fromCharCode(...buffer.subarray(offset, offset + 0x8000));
  return { content: btoa(binary), width: canvas.width, height: canvas.height, missing };
}

/**
 * The viewports that cover [fromY, toY): each starts where the last one's pixels ended.
 * Pure: used by captureMarkedPagePicture and the unit tests.
 *
 * @param {{fromY: number, toY: number, viewportHeight: number, pageHeight: number}} input
 * @returns {number[]} The scroll positions to ask for
 */
export const planViewports = ({ fromY, toY, viewportHeight, pageHeight }) => {
  const positions = [];
  const maxScroll = Math.max(0, pageHeight - viewportHeight);
  for (let covered = fromY; covered < toY && positions.length < 40;) {
    const y = Math.min(covered, maxScroll);
    positions.push(y);
    const next = y + viewportHeight;
    if (next <= covered) break;
    covered = next;
  }
  return positions;
};

/**
 * The page area of the shown pictures, viewport by viewport, with the marks. Restores the scroll position and the bars.
 *
 * @param {{page: import('playwright-core').Page, cdp: import('playwright-core').CDPSession, drawPage: import('playwright-core').Page,
 *   shown: object[], area: {fromY: number, toY: number}, scale?: number, quality?: number, maxWaitMs?: number}} target
 *   drawPage: a blank page of its own context (withDrawingPage)
 * @returns {Promise<{content: string, format: string, width: number, height: number, fromY: number, toY: number,
 *   scale: number, viewports: number, waitedMs: number, timedOutViewports: number, barsHidden: number}>}
 */
export const captureMarkedPagePicture = async ({ page, cdp, drawPage, shown, area, scale = PICTURE_SCALE, quality = PICTURE_JPEG_QUALITY, maxWaitMs = VIEWPORT_WAIT_MS }) => {
  const viewport = page.viewportSize();
  const marked = shown.filter(entry => entry.inPicture);
  const selectors = marked.map(entry => entry.selector);
  const attribute = `data-ddd-bar-${Math.random().toString(36).slice(2, 10)}`;
  const facts = await page.evaluate(() => ({ scrollY: window.scrollY + Math.max(document.body?.scrollTop ?? 0, 0), pageHeight: Math.max(document.documentElement.scrollHeight, document.body?.scrollHeight ?? 0), width: document.documentElement.clientWidth }));
  const toY = Math.min(area.toY, facts.pageHeight);
  const fromY = Math.min(area.fromY, Math.max(0, toY - 1));
  const width = Math.min(viewport.width, facts.width || viewport.width);
  const parts = [];
  const boxes = new Map();
  let waitedMs = 0;
  let timedOutViewports = 0;
  let barsHidden = 0;
  let barsAreHidden = false;
  let covered = fromY;
  try {
    for (const y of planViewports({ fromY, toY, viewportHeight: viewport.height, pageHeight: facts.pageHeight })) {
      if (!barsAreHidden && (parts.length > 0 || y > 0)) {
        barsHidden = await page.evaluate(hideBarsInPage, { attribute });
        barsAreHidden = true;
      }
      const settled = await page.evaluate(settleViewportInPage, { y, selectors, maxWaitMs, sampleMs: VIEWPORT_SAMPLE_MS });
      waitedMs += settled.waitedMs;
      if (settled.timedOut) timedOutViewports++;
      for (const [index, box] of Object.entries(settled.boxes)) boxes.set(Number(index), box);
      const top = settled.scrollY;
      const shot = await cdp.send('Page.captureScreenshot', { format: 'jpeg', quality, clip: { x: 0, y: settled.windowY, width, height: viewport.height, scale }, captureBeyondViewport: false });
      const end = Math.min(toY, top + viewport.height);
      if (end > covered) {
        parts.push({ content: shot.data, top: Math.round((covered - fromY) * scale), cropFrom: Math.round((covered - top) * scale), cropTo: Math.round((end - top) * scale) });
        covered = end;
      }
      if (covered >= toY) break;
    }
  } finally {
    if (barsAreHidden) await page.evaluate(restoreBarsInPage, { attribute }).catch(() => {});
    await page.evaluate(settleViewportInPage, { y: facts.scrollY, selectors: [], maxWaitMs: 0, sampleMs: 0 }).catch(() => {});
  }
  const pictureWidth = Math.round(width * scale);
  const pictureHeight = Math.max(1, Math.round((covered - fromY) * scale));
  // a mark per shown picture: its box as last seen in a viewport, else as listed
  const marks = [];
  for (const [index, entry] of marked.entries()) {
    const box = boxes.get(index) ?? entry.box;
    if (box.y + box.height <= fromY || box.y >= covered) continue;
    marks.push({ label: entry.id, x: Math.round(box.x * scale), y: Math.round((box.y - fromY) * scale), width: Math.round(box.width * scale), height: Math.round(box.height * scale) });
  }
  const content = await drawPage.evaluate(composeMarkedPictureInPage, { width: pictureWidth, height: pictureHeight, parts, marks, quality, colour: MARK_COLOUR });
  return { content, format: 'jpeg', width: pictureWidth, height: pictureHeight, fromY, toY: covered, scale, viewports: parts.length, waitedMs, timedOutViewports, barsHidden };
};

/**
 * A sheet of the shown pictures that are `inPicture`: each tile from the file the tab loaded (network buffer), else as
 * the page paints the element; label = id and the start of its heading, caption or text.
 *
 * @param {{page: import('playwright-core').Page, drawPage: import('playwright-core').Page, shown: object[],
 *   responseBody: (url: string) => Promise<{body: Buffer, mimeType: string}|null>, quality?: number}} target
 */
export const buildPictureSheet = async ({ page, drawPage, shown, responseBody, quality = PICTURE_JPEG_QUALITY }) => {
  const tiles = [];
  let totalBytes = 0;
  for (const entry of shown.filter(item => item.inPicture)) {
    let content = null;
    let mimeType = null;
    const url = entry.url;
    const buffered = url && entry.kind !== 'svg' ? await responseBody(url) : null;
    if (buffered && buffered.body.length <= SHEET_MAX_FILE_BYTES && totalBytes + buffered.body.length <= SHEET_MAX_TOTAL_BYTES && !/svg/i.test(buffered.mimeType ?? '')) {
      content = buffered.body.toString('base64');
      mimeType = buffered.mimeType;
      totalBytes += buffered.body.length;
    } else if (entry.selector && !entry.offScreen) {
      const painted = await page.locator(locatorSelectorOf(entry.selector)).first().screenshot({ type: 'jpeg', quality, timeout: 4000, animations: 'disabled' }).catch(() => null);
      if (painted) {
        content = painted.toString('base64');
        mimeType = 'image/jpeg';
      }
    }
    const context = entry.context ?? {};
    const text = context.heading ?? context.caption ?? context.text ?? context.after ?? entry.alt ?? '';
    tiles.push({ label: `${entry.id} ${String(text).replace(/\s+/g, ' ').trim()}`.trim(), content, mimeType });
  }
  if (tiles.length === 0) return null;
  const sheet = await drawPage.evaluate(composeSheetInPage, { tiles, columns: SHEET_COLUMNS, width: SHEET_WIDTH, pictureHeight: SHEET_TILE_PICTURE, labelHeight: SHEET_TILE_LABEL, quality, colour: MARK_COLOUR });
  return { content: sheet.content, format: 'jpeg', width: sheet.width, height: sheet.height, tiles: tiles.length, missingTiles: sheet.missing.length };
};

/**
 * Each picture's card as the page paints it (the picture and its card, cut CARD_BELOW_PICTURE below the picture and
 * at CROP_MAX_HEIGHT), scrolled into view and waited for like a page viewport; two columns, the id on each tile.
 *
 * @param {{page: import('playwright-core').Page, cdp: import('playwright-core').CDPSession, drawPage: import('playwright-core').Page,
 *   shown: object[], quality?: number, maxWaitMs?: number}} target
 */
export const buildCropPicture = async ({ page, cdp, drawPage, shown, quality = PICTURE_JPEG_QUALITY, maxWaitMs = VIEWPORT_WAIT_MS }) => {
  const tileWidth = Math.floor(SHEET_WIDTH / CROP_COLUMNS);
  const viewport = page.viewportSize();
  const scrollY = await page.evaluate(() => window.scrollY + Math.max(document.body?.scrollTop ?? 0, 0)).catch(() => 0);
  const tiles = [];
  let waitedMs = 0;
  try {
    for (const entry of shown.filter(item => item.inPicture)) {
      const top = Math.max(0, Math.min(entry.box.y, entry.cardBox.y) - 8);
      const pictureBottom = entry.box.y + entry.box.height;
      const bottom = Math.min(top + CROP_MAX_HEIGHT, Math.max(pictureBottom, Math.min(entry.cardBox.y + entry.cardBox.height, pictureBottom + CARD_BELOW_PICTURE)) + 8);
      const left = Math.max(0, Math.min(entry.box.x, entry.cardBox.x) - 8);
      const right = Math.min(viewport.width, Math.max(entry.box.x + entry.box.width, entry.cardBox.x + entry.cardBox.width) + 8);
      const settled = await page.evaluate(settleViewportInPage, { y: Math.max(0, top - 40), selectors: entry.selector.includes('>>>') ? [] : [entry.selector], maxWaitMs, sampleMs: VIEWPORT_SAMPLE_MS });
      waitedMs += settled.waitedMs;
      const width = Math.max(1, right - left);
      const scale = Math.min(1, (tileWidth - 8) / width, (CROP_TILE_PICTURE - 8) / Math.max(1, bottom - top));
      // the card's place in the window now (a page whose body scrolls keeps window.scrollY at 0)
      const clipY = top - settled.scrollY + settled.windowY;
      const shot = await cdp.send('Page.captureScreenshot', { format: 'jpeg', quality, clip: { x: left, y: clipY, width, height: Math.max(1, bottom - top), scale }, captureBeyondViewport: true }).catch(() => null);
      tiles.push({ label: entry.id, content: shot?.data ?? null, mimeType: 'image/jpeg' });
    }
  } finally {
    await page.evaluate(settleViewportInPage, { y: scrollY, selectors: [], maxWaitMs: 0, sampleMs: 0 }).catch(() => {});
  }
  if (tiles.length === 0) return null;
  const sheet = await drawPage.evaluate(composeSheetInPage, { tiles, columns: CROP_COLUMNS, width: SHEET_WIDTH, pictureHeight: CROP_TILE_PICTURE, labelHeight: SHEET_TILE_LABEL, quality, colour: MARK_COLOUR });
  return { content: sheet.content, format: 'jpeg', width: sheet.width, height: sheet.height, tiles: tiles.length, missingTiles: sheet.missing.length, waitedMs };
};

/**
 * A screenshot with marks: the viewport, or a part of the page from `fromY`, scaled to SHEET_WIDTH, a frame and label
 * on every mark (page coordinates). Restores the scroll position.
 *
 * @param {{page: import('playwright-core').Page, cdp: import('playwright-core').CDPSession, drawPage: import('playwright-core').Page,
 *   marks: {label: string, box: {x: number, y: number, width: number, height: number}}[], fromY?: number|null, height?: number|null,
 *   quality?: number}} target fromY null: the viewport as it is
 */
export const captureMarkedScreenshot = async ({ page, cdp, drawPage, marks, fromY = null, height = null, quality = PICTURE_JPEG_QUALITY }) => {
  const viewport = page.viewportSize();
  const facts = await page.evaluate(() => ({ scrollY: window.scrollY, width: document.documentElement.clientWidth, pageHeight: Math.max(document.documentElement.scrollHeight, document.body?.scrollHeight ?? 0) }));
  const width = Math.min(viewport.width, facts.width || viewport.width);
  const top = fromY ?? facts.scrollY;
  const clipHeight = Math.max(1, Math.min(height ?? viewport.height, facts.pageHeight - top));
  const scale = SHEET_WIDTH / width;
  const shot = await cdp.send('Page.captureScreenshot', { format: 'jpeg', quality, clip: { x: 0, y: top, width, height: clipHeight, scale }, captureBeyondViewport: fromY !== null });
  const pictureHeight = Math.round(clipHeight * scale);
  const drawn = marks.filter(mark => mark.box && mark.box.y + mark.box.height > top && mark.box.y < top + clipHeight)
    .map(mark => ({ label: mark.label, x: Math.round(mark.box.x * scale), y: Math.round((mark.box.y - top) * scale), width: Math.round(mark.box.width * scale), height: Math.round(mark.box.height * scale) }));
  const content = await drawPage.evaluate(composeMarkedPictureInPage, { width: SHEET_WIDTH, height: pictureHeight, parts: [{ content: shot.data, top: 0, cropFrom: 0, cropTo: pictureHeight }], marks: drawn, quality, colour: MARK_COLOUR });
  return { content, format: 'jpeg', width: SHEET_WIDTH, height: pictureHeight, fromY: top, marked: drawn.map(mark => mark.label) };
};

/**
 * Runs `work` with a blank page of a context of its own (no route, no address loaded), closed afterwards.
 *
 * @template T
 * @param {import('playwright-core').Browser} browser
 * @param {(drawPage: import('playwright-core').Page) => Promise<T>} work
 * @returns {Promise<T>}
 */
export const withDrawingPage = async (browser, work) => {
  const context = await browser.newContext({ javaScriptEnabled: true, serviceWorkers: 'block' });
  try {
    await context.route('**/*', route => route.abort());
    const drawPage = await context.newPage();
    return await work(drawPage);
  } finally {
    await context.close().catch(() => {});
  }
};
