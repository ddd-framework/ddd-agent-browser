// Pictures with their context (the `pictures` action): every picture of the session's page with the text that belongs
// to it, in page order, one entry per place. The caller filters; the `markPictures` action then shows the chosen ones
// (lib/analysis/marked-picture.mjs). Built on the asset list: the candidates are what collectAssetsInPage() found (plus
// pictures inside open shadow roots), and each keeps the id the tab's registry gives its file (the same id the asset
// list, a text snapshot and a save use); a second place of the same file is `a5#2`.
//
// Per picture: its card (from the picture up while the parent holds no second picture and is no landmark), from the
// card the caption, heading, text by block, price (`<del>` = was), mail and phone, short hidden text (a name shown on
// hover), the link; without text in the card the text before or after it, chosen by geometry, a legend entry for a
// short marker (①), or the text of the matching block of a row that follows (group rows). `via` names the source,
// `weak` a pairing that may be wrong. Pictures that lie on each other inside one card are one stack (at most 3 layers,
// the layer visible at rest leads); a fading slider is never one stack.
import { assetKeyOf } from './asset-list.mjs';
import { pickLargestCandidate } from './capture-select.mjs';

/** The kinds a picture list reads, and the default. */
export const PICTURE_KINDS = ['image', 'background', 'svg'];
export const DEFAULT_PICTURE_KINDS = ['image', 'background'];
/** `markPictures`: `sheet` = tiles of the picture files; `crop` = each picture's card as painted; `page` = the page area */
export const PICTURE_MODES = ['sheet', 'crop', 'page'];
/** The shortest side a picture needs (CSS px; the larger of shown and natural size): keeps icons and pixels out */
export const DEFAULT_MIN_SIZE = 48;
export const MAX_MIN_SIZE = 2000;
/** Ids one `markPictures` call takes */
export const MAX_MARKED_PICTURES = 60;
/** Pictures one list names at most (the rest is counted) */
export const MAX_LISTED_PICTURES = 400;
/** Page height (CSS px) one marked page picture covers at most */
export const MAX_PICTURE_AREA_HEIGHT = 6000;
/** Tiles one sheet holds at most */
export const MAX_SHEET_TILES = 48;
/** Cards one crop picture holds at most */
export const MAX_CROP_TILES = 12;
/** Lengths of the context fields (characters); `card` caps a card's whole text */
export const CONTEXT_LIMITS = {
  heading: 80, caption: 160, text: 160, hidden: 80, before: 160, after: 160, legend: 160, section: 80, link: 300, linkLabel: 60,
  attribute: 80, price: 30, mail: 80, phone: 40, card: 600, noPictureCards: 40,
};
/** Overlap (of the larger box) above which pictures of one card are one stack */
export const STACK_OVERLAP = 0.6;
/** Layers one stack has at most */
export const MAX_STACK_LAYERS = 3;
/** An occurrence id: the file's asset id, and `#n` for its n-th place on the page (n ≥ 2) */
export const OCCURRENCE_ID_PATTERN = /^a\d{1,7}(#\d{1,3})?$/;
/** @returns {string} The asset id of an occurrence id (`a5#2` → `a5`) */
export const assetIdOfOccurrence = occurrenceId => String(occurrenceId).split('#')[0];
/** Where an entry's text comes from (`via`) */
export const CONTEXT_SOURCES = ['caption', 'card', 'legend', 'order', 'before', 'after', 'hidden', 'alt', 'file'];
/** Space (CSS px) a page picture shows above the first and below the last card */
const AREA_MARGIN = 40;
/** Below a picture, at most this much of its card shows in a page picture or a crop */
export const CARD_BELOW_PICTURE = 400;

/**
 * Runs in the page: pictures inside open shadow roots (img elements), as asset-list entries with a selector
 * `<host path> >>> <path inside the root>`. Self-contained.
 */
export function collectShadowPicturesInPage({ maxHosts = 2000 }) {
  const pathFrom = (element, stop) => {
    const parts = [];
    for (let current = element; current && current !== stop && current.nodeType === 1; current = current.parentElement ?? null) {
      const parent = current.parentElement ?? current.parentNode;
      if (!parent || !parent.children) break;
      parts.unshift(`${current.localName}:nth-child(${Array.prototype.indexOf.call(parent.children, current) + 1})`);
      if (!current.parentElement) break;
    }
    return parts.join(' > ');
  };
  const regionOf = element => {
    const host = element.getRootNode()?.host ?? element;
    if (host.closest('header, [role="banner"]')) return 'header';
    if (host.closest('nav, [role="navigation"]')) return 'nav';
    if (host.closest('footer, [role="contentinfo"]')) return 'footer';
    if (host.closest('aside, [role="complementary"]')) return 'aside';
    if (host.closest('main, [role="main"]')) return 'main';
    return host.getBoundingClientRect().top + window.scrollY < 200 ? 'top' : 'page';
  };
  const found = [];
  const visit = (root, prefix, depth) => {
    if (depth > 4) return;
    let hosts = 0;
    for (const element of root.querySelectorAll('*')) {
      if (!element.shadowRoot || ++hosts > maxHosts) continue;
      const hostPath = prefix ? `${prefix} >>> ${pathFrom(element, null)}` : `html > ${pathFrom(element, document.documentElement)}`;
      for (const image of element.shadowRoot.querySelectorAll('img')) {
        const url = image.currentSrc || image.src;
        if (!url) continue;
        const rect = image.getBoundingClientRect();
        found.push({ kind: 'image', url: new URL(url, document.baseURI).href.split('#')[0], srcsets: [], selector: `${hostPath} >>> ${pathFrom(image, null)}`, region: regionOf(image), width: Math.round(rect.width), height: Math.round(rect.height), naturalWidth: image.naturalWidth || null, naturalHeight: image.naturalHeight || null, alt: image.getAttribute('alt') });
      }
      visit(element.shadowRoot, hostPath, depth + 1);
    }
  };
  visit(document, '', 0);
  return found;
}

/**
 * Runs in the page: the context of each candidate. Self-contained (serialized into the page).
 *
 * @param {{candidates: {selector: string, kind: string, url: string|null, alt: string|null}[], scopePath: string|null,
 *   limits: object, stackOverlap: number, maxLayers: number}} input
 * @returns {{pictures: object[], noPictureCards: object[], collapsed: number, iframes: number}}
 */
export function readPictureContextInPage({ candidates, scopePath, limits, stackOverlap, maxLayers }) {
  const LANDMARKS = new Set(['main', 'header', 'footer', 'nav', 'section', 'form', 'body', 'html']);
  const SKIPPED_TEXT_PARENTS = new Set(['script', 'style', 'noscript', 'template', 'title']);
  const INLINE_DISPLAYS = new Set(['inline', 'inline-block', 'inline-flex', 'inline-grid', 'contents', 'ruby', 'ruby-text']);
  const SLIDER = /(^|[\s_-])(swiper|slick|carousel|splide|flickity|glide|slider|slideshow|owl|fade)([\s_-]|$)/i;
  const PRICE = /(?:(?:€|EUR|CHF|£|\$|USD)\s?\d{1,3}(?:[.,'   ]\d{3})*(?:[.,]\d{1,2})?|\d{1,3}(?:[.'   ]\d{3})*(?:,\d{1,2}|\.\d{2})?\s?(?:€|EUR|CHF|£|\$|USD))(?![\w])/u;
  const MAIL = /[\w.+-]+@[\w-]+(?:\.[\w-]+)+/;
  const PHONE = /\+?\d[\d ()./-]{6,}\d/;
  const MARKER = /^(?:[①-⑳❶-➓]|\(?[0-9]{1,2}\)?|\(?[A-Za-z]\)?)$/;
  const squeeze = value => String(value ?? '').replace(/[\s­​]+/g, ' ').trim();
  const clip = (value, limit) => {
    const text = squeeze(value);
    return text.length > limit ? `${text.slice(0, limit - 1)}…` : text;
  };
  const absolute = value => {
    try { return value ? new URL(value, document.baseURI).href : null; } catch { return null; }
  };
  // a selector of the asset list (`html > body > div:nth-child(2) > img:nth-child(1)`), with `>>>` into shadow roots
  const resolveSteps = (root, path) => {
    let current = root;
    for (const step of path.split('>').map(part => part.trim()).filter(Boolean)) {
      if (step === 'html') { current = document.documentElement; continue; }
      const match = /^([\w-]+):nth-child\((\d+)\)$/.exec(step);
      if (!match || !current) return null;
      const child = current.children?.[Number(match[2]) - 1];
      if (!child || child.localName !== match[1].toLowerCase()) return null;
      current = child;
    }
    return current;
  };
  const resolve = selector => {
    const [first, ...inner] = selector.split(' >>> ');
    let element = resolveSteps(document, first);
    for (const part of inner) element = element?.shadowRoot ? resolveSteps(element.shadowRoot, part) : null;
    return element;
  };
  const parentOf = element => element.parentElement ?? element.getRootNode()?.host ?? null;
  const contains = (outer, inner) => {
    for (let current = inner; current; current = parentOf(current)) if (current === outer) return true;
    return false;
  };
  const pageBox = element => {
    const rect = element.getBoundingClientRect();
    return { x: Math.round(rect.left + window.scrollX), y: Math.round(rect.top + window.scrollY), width: Math.round(rect.width), height: Math.round(rect.height) };
  };
  const styleCache = new Map();
  const styleOf = element => {
    let style = styleCache.get(element);
    if (!style) styleCache.set(element, style = getComputedStyle(element));
    return style;
  };
  const opacityOf = element => {
    let opacity = 1;
    for (let current = element; current; current = parentOf(current)) opacity *= Number(styleOf(current).opacity);
    return opacity;
  };
  const isInSlider = element => {
    for (let current = element, depth = 0; current && depth < 8; current = parentOf(current), depth++) {
      if (current.getAttribute?.('aria-roledescription') === 'slide' || (typeof current.className === 'string' && SLIDER.test(current.className))) return true;
    }
    return false;
  };
  const docWidth = document.documentElement.clientWidth;
  const viewportTouchesPage = rect => rect.right > 0 && rect.left < docWidth;
  // a picture the page does not show now: in a closed part (display none, a closed details, hidden), or moved off the
  // page with all its clipping ancestors (a folded menu); a carousel slide (off screen in an on-screen track) is shown
  const placeOf = element => {
    for (let current = element; current; current = parentOf(current)) {
      const style = styleOf(current);
      if (style.display === 'none' || style.visibility === 'hidden' || style.contentVisibility === 'hidden') return 'collapsed';
      if (current.localName === 'details' && !current.open && !contains(current.querySelector('summary') ?? document.createElement('i'), element)) return 'collapsed';
    }
    const rect = element.getBoundingClientRect();
    if (rect.width === 0 || rect.height === 0) return 'collapsed';
    if (viewportTouchesPage(rect)) {
      for (let ancestor = parentOf(element), depth = 0; ancestor && ancestor !== document.body && depth < 20; ancestor = parentOf(ancestor), depth++) {
        const style = styleOf(ancestor);
        if (style.overflowX === 'visible' && style.overflowY === 'visible') continue;
        const outer = ancestor.getBoundingClientRect();
        const width = Math.min(rect.right, outer.right) - Math.max(rect.left, outer.left);
        const height = Math.min(rect.bottom, outer.bottom) - Math.max(rect.top, outer.top);
        if (width <= 0 || height <= 0 || width * height < 0.5 * rect.width * rect.height) return viewportTouchesPage(outer) && outer.width > 0 && outer.height > 0 ? 'offScreen' : 'collapsed';
      }
      return 'shown';
    }
    for (let ancestor = parentOf(element), depth = 0; ancestor && ancestor !== document.body && depth < 20; ancestor = parentOf(ancestor), depth++) {
      const style = styleOf(ancestor);
      if (style.overflowX === 'visible' && style.overflowY === 'visible') continue;
      const outer = ancestor.getBoundingClientRect();
      return viewportTouchesPage(outer) && outer.width > 0 && outer.height > 0 ? 'offScreen' : 'collapsed';
    }
    return 'collapsed';
  };

  const scope = scopePath ? resolve(scopePath) : null;
  const items = [];
  let collapsed = 0;
  for (const [index, candidate] of candidates.entries()) {
    const element = resolve(candidate.selector);
    if (!element || (scope && !contains(scope, element))) continue;
    const place = placeOf(element);
    if (place === 'collapsed') { collapsed++; continue; }
    items.push({ index, candidate, element, box: pageBox(element), place, natural: element.localName === 'img' ? (element.naturalWidth || 0) * (element.naturalHeight || 0) : 0, opacity: opacityOf(element) });
  }

  // stacks: pictures of one card that lie on each other (a hover swap, a background frame around a photo), at most
  // `maxLayers`; the layer visible at rest leads, else the largest raster picture. Never in a slider.
  const overlapShare = (first, second) => {
    const width = Math.min(first.x + first.width, second.x + second.width) - Math.max(first.x, second.x);
    const height = Math.min(first.y + first.height, second.y + second.height) - Math.max(first.y, second.y);
    if (width <= 0 || height <= 0) return 0;
    return (width * height) / Math.max(first.width * first.height, second.width * second.height, 1);
  };
  const lowestCommon = (first, second) => {
    let common = first;
    while (common && !contains(common, second)) common = parentOf(common);
    return common;
  };
  const textOutside = (container, part) => {
    let text = '';
    const walker = document.createTreeWalker(container, NodeFilter.SHOW_TEXT);
    for (let node = walker.nextNode(); node; node = walker.nextNode()) {
      if (!part.contains(node) && !SKIPPED_TEXT_PARENTS.has(node.parentElement?.localName)) text += node.nodeValue;
    }
    return text.trim();
  };
  // the size a picture is shown at (a pseudo-element's own size, not its host's box)
  const shownArea = item => (item.candidate.width && item.candidate.height ? item.candidate.width * item.candidate.height : item.box.width * item.box.height);
  const mayStack = (first, second) => {
    if (overlapShare(first.box, second.box) <= stackOverlap) return false;
    // an icon laid on a picture (a zoom glyph, a badge) is no layer of it
    if (Math.min(shownArea(first), shownArea(second)) < 0.25 * Math.max(shownArea(first), shownArea(second))) return false;
    if (isInSlider(first.element) || isInSlider(second.element)) return false;
    if (contains(first.element, second.element) || contains(second.element, first.element)) return true;
    const common = lowestCommon(first.element, second.element);
    if (!common) return false;
    for (const item of [first, second]) {
      let branch = item.element;
      while (parentOf(branch) && parentOf(branch) !== common) branch = parentOf(branch);
      if (branch !== item.element && textOutside(branch, item.element) !== '') return false;
    }
    return true;
  };
  const weight = item => (item.opacity >= 0.5 ? 1e15 : 0) + (item.candidate.kind === 'svg' || /\.svg(\?|#|$)/i.test(item.candidate.url ?? '') ? 0 : 1e13) + (item.natural || item.box.width * item.box.height);
  const leaders = [];
  for (const item of items) {
    const leader = leaders.find(other => other.layers.length < maxLayers && other.layers.every(layer => mayStack(layer, item)));
    if (!leader) {
      item.layers = [item];
      leaders.push(item);
      continue;
    }
    if (weight(item) > weight(leader)) {
      item.layers = [...leader.layers, item];
      leaders[leaders.indexOf(leader)] = item;
    } else {
      leader.layers.push(item);
    }
  }
  const stackOfElement = new Map();
  leaders.forEach((leader, stackIndex) => leader.layers.forEach(layer => stackOfElement.set(layer.element, stackIndex)));
  const stacksInside = new Map();
  for (const [element, stackIndex] of stackOfElement) {
    for (let current = element; current; current = parentOf(current)) {
      let stacks = stacksInside.get(current);
      if (!stacks) stacksInside.set(current, stacks = new Set());
      stacks.add(stackIndex);
    }
  }
  // the card: up while the parent holds no second picture and is no landmark
  for (const leader of leaders) {
    let card = leader.element;
    for (let parent = parentOf(leader.element); parent; parent = parentOf(parent)) {
      if (LANDMARKS.has(parent.localName) || (stacksInside.get(parent)?.size ?? 0) > 1) break;
      if (scope && !contains(scope, parent)) break;
      card = parent;
    }
    leader.card = card;
    // the card search stopped at once: a second picture right beside it (a grid of bare pictures, a gallery)
    leader.cardAborted = card === leader.element || leader.layers.every(layer => contains(layer.element, card));
  }
  const cards = leaders.map(leader => leader.card);
  const inAnyCard = node => cards.some(card => contains(card, node));
  const headingSelector = 'h1, h2, h3, h4, h5, h6, [role="heading"]';
  const isHeading = element => /^h[1-6]$/.test(element.localName) || element.getAttribute?.('role') === 'heading';
  const freeHeadings = [...document.querySelectorAll(headingSelector)].filter(heading => !inAnyCard(heading) && squeeze(heading.textContent) !== '');
  const partOf = element => element.closest?.('main, header, footer, nav, aside, [role="main"], [role="banner"], [role="contentinfo"]') ?? document.body;
  const landmarkOf = element => parentOf(element)?.closest?.('main, header, footer, nav, section, form, aside') ?? document.body;

  const hiddenCache = new Map();
  const isHidden = (element, root) => {
    if (hiddenCache.has(element)) return hiddenCache.get(element);
    let hidden = false;
    let opacity = 1;
    for (let current = element; current && current !== parentOf(root); current = parentOf(current)) {
      const style = styleOf(current);
      if (style.display === 'none' || style.visibility === 'hidden' || style.visibility === 'collapse') { hidden = true; break; }
      opacity *= Number(style.opacity);
    }
    if (!hidden && opacity < 0.05) hidden = true;
    if (!hidden) {
      const rect = element.getBoundingClientRect();
      if (rect.width === 0 || rect.height === 0) hidden = true;
    }
    hiddenCache.set(element, hidden);
    return hidden;
  };
  const blockOf = (element, root) => {
    for (let current = element; current && current !== root; current = parentOf(current)) {
      if (!INLINE_DISPLAYS.has(styleOf(current).display)) return current;
    }
    return root;
  };
  // the text of an element block by block (inline pieces joined as the page shows them); hidden text apart; prices in
  // a <del> or <s> apart
  const blockText = (root, excluded, hiddenRoot = root, separator = ' · ') => {
    const pieces = [];
    let current = null;
    // an element with an open shadow root shows that root's text (a web component card)
    const nodes = [];
    for (const walkRoot of [root, root.shadowRoot].filter(Boolean)) {
      const walker = document.createTreeWalker(walkRoot, NodeFilter.SHOW_TEXT | NodeFilter.SHOW_ELEMENT);
      for (let node = walker.nextNode(); node && nodes.length < 5000; node = walker.nextNode()) nodes.push(node);
    }
    for (const node of nodes) {
      if (node.nodeType === 1) {
        if (node.localName === 'br' && pieces.length) pieces[pieces.length - 1].text += ' ';
        continue;
      }
      const parent = node.parentElement;
      if (!parent || SKIPPED_TEXT_PARENTS.has(parent.localName) || parent.closest('svg')) continue;
      if (excluded.some(part => part && part.contains(node))) continue;
      if (!node.nodeValue || node.nodeValue.trim() === '') {
        if (pieces.length && node.nodeValue) pieces[pieces.length - 1].text += ' ';
        continue;
      }
      const hidden = isHidden(parent, hiddenRoot);
      const struck = Boolean(parent.closest('del, s, strike'));
      const block = blockOf(parent, root);
      const key = `${hidden}|${struck}`;
      if (!current || block !== current.block || key !== current.key) {
        current = { block, key, text: node.nodeValue, hidden, struck };
        pieces.push(current);
      } else {
        current.text += node.nodeValue;
      }
    }
    const join = filter => pieces.filter(filter).map(piece => squeeze(piece.text)).filter(Boolean).join(separator);
    return { text: join(piece => !piece.hidden && !piece.struck), hidden: join(piece => piece.hidden), struck: join(piece => !piece.hidden && piece.struck) };
  };
  // text blocks next to a card in the document: forwards (`after`) or backwards (`before`), until a picture, the end
  // of the landmark or the limit; `after` stops at a heading, `before` takes one heading and stops
  const neighbourText = (card, direction, limit, sharedHeadings = new Set()) => {
    const boundary = landmarkOf(card);
    const walker = document.createTreeWalker(boundary, NodeFilter.SHOW_TEXT | NodeFilter.SHOW_ELEMENT);
    walker.currentNode = card;
    const step = () => (direction === 'after' ? walker.nextNode() : walker.previousNode());
    if (direction === 'after') {
      let node = walker.nextSibling();
      for (let current = card; !node && parentOf(current) && parentOf(current) !== boundary; current = parentOf(current)) {
        walker.currentNode = parentOf(current);
        node = walker.nextSibling();
      }
      if (!node) return { text: '', box: null };
      walker.currentNode = node;
    }
    const pieces = [];
    let length = 0;
    let lastBlock = null;
    let firstBlock = null;
    for (let node = direction === 'after' ? walker.currentNode : step(); node && length < limit; node = step()) {
      if (node === boundary) break;
      if (node.nodeType === 1) {
        if (contains(node, card) || contains(card, node)) continue;
        if (stackOfElement.has(node) || LANDMARKS.has(node.localName)) break;
        if (direction === 'after' && isHeading(node)) break;
        continue;
      }
      const parent = node.parentElement;
      if (!parent || SKIPPED_TEXT_PARENTS.has(parent.localName) || parent.closest('svg') || isHidden(parent, boundary)) continue;
      // the heading of a section with several pictures names the section, not this picture
      const headingOfText = parent.closest(headingSelector);
      if (direction === 'before' && headingOfText && sharedHeadings.has(headingOfText)) break;
      if (direction === 'before' && headingOfText) {
        // a heading before the picture: taken whole (also when its letters are single elements), then the walk ends
        pieces.push(squeeze(headingOfText.textContent));
        firstBlock = headingOfText;
        break;
      }
      const piece = squeeze(node.nodeValue);
      if (!piece) continue;
      const block = blockOf(parent, boundary);
      firstBlock ??= block;
      if (block === lastBlock && pieces.length) pieces[pieces.length - 1] = direction === 'after' ? `${pieces[pieces.length - 1]} ${piece}` : `${piece} ${pieces[pieces.length - 1]}`;
      else pieces.push(piece);
      lastBlock = block;
      length += piece.length;
      if (direction === 'before' && parent.closest(headingSelector)) break;
    }
    if (direction === 'before') pieces.reverse();
    return { text: pieces.join(' · '), box: firstBlock ? firstBlock.getBoundingClientRect() : null };
  };
  // a legend entry: the marker as its own text further down (a table or list of markers), and the text after it
  const legendText = (card, marker, limit) => {
    const part = partOf(card);
    const walker = document.createTreeWalker(part, NodeFilter.SHOW_TEXT);
    walker.currentNode = card;
    let scanned = 0;
    for (let node = walker.nextNode(); node && scanned < 20_000; node = walker.nextNode()) {
      const value = squeeze(node.nodeValue);
      scanned += value.length;
      if (!value || inAnyCard(node)) continue;
      if (value !== marker && !value.startsWith(`${marker} `)) continue;
      const pieces = [value.slice(marker.length).trim()].filter(Boolean);
      // the legend ends with its table or list (or the marker's block)
      const container = node.parentElement?.closest('table, ul, ol, dl') ?? node.parentElement?.parentElement ?? part;
      let length = pieces.join(' ').length;
      for (let next = walker.nextNode(); next && length < limit && container.contains(next); next = walker.nextNode()) {
        const text = squeeze(next.nodeValue);
        if (!text) continue;
        if (MARKER.test(text) || /^[\u2460-\u2473\u2776-\u2793]/.test(text)) break;
        pieces.push(text);
        length += text.length;
      }
      return pieces.join(' ');
    }
    return '';
  };
  const takeOut = (text, pattern) => {
    const found = [];
    let rest = text;
    for (let match = pattern.exec(rest); match && found.length < 3; match = pattern.exec(rest)) {
      found.push(match[0].trim());
      rest = `${rest.slice(0, match.index)} ${rest.slice(match.index + match[0].length)}`;
    }
    return { rest: squeeze(rest.replace(/(\s*·\s*)+/g, ' · ').replace(/^\s*·\s*|\s*·\s*$/g, '')), found };
  };

  const pictures = [];
  for (const leader of leaders) {
    const { card, element, candidate } = leader;
    hiddenCache.clear();
    const figure = element.closest?.('figure') ?? null;
    const caption = card.querySelector('figcaption') ?? figure?.querySelector('figcaption') ?? null;
    const heading = card.querySelector(headingSelector);
    const captionRead = caption ? blockText(caption, [], contains(card, caption) ? card : caption) : { text: '', hidden: '', struck: '' };
    // a heading reads as one line (words or letters as elements of their own)
    const headingRead = heading ? blockText(heading, [], card, ' ') : { text: '', hidden: '', struck: '' };
    const own = card !== element ? blockText(card, [caption, heading]) : { text: '', hidden: '', struck: '' };
    const context = {};
    // price, mail and phone as fields of their own; struck prices are `was`
    let text = own.text;
    const prices = takeOut(text, new RegExp(PRICE.source, 'u'));
    text = prices.rest;
    if (prices.found.length) context.price = clip(prices.found[prices.found.length - 1], limits.price);
    const wasPrice = new RegExp(PRICE.source, 'u').exec(own.struck);
    if (wasPrice) context.was = clip(wasPrice[0], limits.price);
    const mailLink = card.querySelector('a[href^="mailto:"]');
    const phoneLink = card.querySelector('a[href^="tel:"]');
    const mails = takeOut(text, new RegExp(MAIL.source));
    text = mails.rest;
    const phones = takeOut(text, new RegExp(PHONE.source));
    text = phones.rest;
    const mail = mailLink ? decodeURIComponent(mailLink.getAttribute('href').slice(7).split('?')[0]) : mails.found[0];
    const phone = phoneLink ? phoneLink.getAttribute('href').slice(4) : phones.found[0];
    if (mail) context.mail = clip(mail, limits.mail);
    if (phone) context.phone = clip(phone, limits.phone);
    const headingText = clip(headingRead.text, limits.heading);
    // what the heading says is not repeated by the caption
    let captionRest = takeOut(takeOut(captionRead.text, new RegExp(MAIL.source)).rest, new RegExp(PHONE.source)).rest;
    if (headingText && contains(caption ?? document.createElement('i'), heading ?? document.createElement('i'))) captionRest = blockText(caption, [heading], card).text;
    else if (headingText && captionRest.startsWith(headingText)) captionRest = captionRest.slice(headingText.length).replace(/^\s*·\s*/, '');
    const captionText = clip(takeOut(takeOut(captionRest, new RegExp(MAIL.source)).rest, new RegExp(PHONE.source)).rest, limits.caption);
    const textValue = clip(text, limits.text);
    const hiddenText = card !== element ? clip([headingRead.hidden, captionRead.hidden, own.hidden].filter(Boolean).join(' · '), limits.hidden) : '';
    let section = '';
    const part = partOf(card);
    for (const freeHeading of freeHeadings) {
      if (!(freeHeading.compareDocumentPosition(card) & Node.DOCUMENT_POSITION_FOLLOWING)) break;
      if (part.contains(freeHeading)) section = freeHeading;
    }
    if (section) context.section = clip(section.textContent, limits.section);
    if (headingText) context.heading = headingText;
    if (captionText) context.caption = captionText;
    if (textValue) context.text = textValue;
    if (hiddenText) context.hidden = hiddenText;
    // a short marker (①) instead of a text: its legend
    const markerText = [captionText, textValue, headingText].find(value => value && MARKER.test(value)) ?? (MARKER.test(squeeze(element.closest?.('a')?.getAttribute('title') ?? '')) ? squeeze(element.closest('a').getAttribute('title')) : null);
    let via = captionText && !MARKER.test(captionText) ? 'caption' : (headingText && !MARKER.test(headingText)) || (textValue && !MARKER.test(textValue)) ? 'card' : null;
    if (!via && markerText) {
      const legend = clip(legendText(card, markerText, limits.legend), limits.legend);
      if (legend) {
        context.legend = legend;
        via = 'legend';
        for (const field of ['text', 'caption', 'heading']) if (context[field] === markerText) delete context[field];
      }
    }
    leader.sectionHeading = section || null;
    if (!via && hiddenText) via = 'hidden';
    const anchor = element.closest?.('a[href]') ?? card.querySelector('a[href]');
    const link = anchor ? absolute(anchor.getAttribute('href')) : null;
    if (link && /^https?:/i.test(link)) context.link = link.slice(0, limits.link);
    const linkLabel = anchor ? clip(anchor.getAttribute('aria-label') || anchor.getAttribute('title') || '', limits.linkLabel) : '';
    if (linkLabel && linkLabel !== markerText) context.linkLabel = linkLabel;
    const attributes = {};
    if (element.id) attributes.id = clip(element.id, limits.attribute);
    if (typeof element.className === 'string' && element.className.trim()) attributes.class = clip(element.className, limits.attribute);
    if (element.getAttribute('title')) attributes.title = clip(element.getAttribute('title'), limits.attribute);
    if (card !== element && typeof card.className === 'string' && card.className.trim()) attributes.cardClass = clip(card.className, limits.attribute);
    leader.result = {
      index: leader.index, box: leader.box, cardBox: pageBox(card), context, via, attributes,
      layers: leader.layers.length, layerIndexes: leader.layers.filter(layer => layer !== leader).map(layer => layer.index),
      offScreen: leader.place === 'offScreen', cardAborted: leader.cardAborted,
    };
  }

  // without text: group rows first (k bare pictures in a row, then a row of k text blocks), then before / after by
  // geometry; one choice per row of siblings
  const bare = leaders.filter(leader => !leader.result.via);
  const picturesPerHeading = new Map();
  for (const leader of leaders) if (leader.sectionHeading) picturesPerHeading.set(leader.sectionHeading, (picturesPerHeading.get(leader.sectionHeading) ?? 0) + 1);
  const sharedHeadings = new Set([...picturesPerHeading].filter(([, count]) => count > 1).map(([heading]) => heading));
  for (const leader of bare) {
    leader.neighbours = { before: neighbourText(leader.card, 'before', limits.before + 40, sharedHeadings), after: neighbourText(leader.card, 'after', limits.after + 40) };
  }
  const rows = new Map();
  for (const leader of bare) {
    const row = parentOf(leader.card);
    if (!rows.has(row)) rows.set(row, []);
    rows.get(row).push(leader);
  }
  for (const [row, members] of rows) {
    const rowCards = row ? [...row.children].filter(child => stacksInside.has(child)) : [];
    const textRow = row?.nextElementSibling ?? null;
    const textBlocks = textRow && !stacksInside.has(textRow) ? [...textRow.children].filter(child => squeeze(child.textContent) !== '') : [];
    if (members.length >= 2 && rowCards.length === members.length && textBlocks.length === members.length) {
      for (const leader of members) {
        const position = rowCards.findIndex(child => contains(child, leader.element));
        if (position < 0) continue;
        leader.result.context.text = clip(blockText(textBlocks[position], []).text, limits.text);
        leader.result.via = 'order';
      }
      continue;
    }
    const sideOf = leader => {
      const { before, after } = leader.neighbours;
      const rect = leader.element.getBoundingClientRect();
      const column = box => box && Math.min(rect.right, box.right) - Math.max(rect.left, box.left) > 0.3 * Math.min(rect.width, box.width || 1);
      const gapAfter = after.text && column(after.box) ? Math.abs(after.box.top - rect.bottom) : Infinity;
      const gapBefore = before.text && column(before.box) ? Math.abs(rect.top - before.box.bottom) : Infinity;
      if (gapAfter === Infinity && gapBefore === Infinity) return after.text ? 'after' : before.text ? 'before' : null;
      return gapAfter <= gapBefore ? 'after' : 'before';
    };
    // a row of siblings reads the same way: the first picture without text before it, or the last without text after
    let rowSide = null;
    if (members.length >= 2) {
      if (!members[0].neighbours.before.text && members[0].neighbours.after.text) rowSide = 'after';
      else if (!members[members.length - 1].neighbours.after.text && members[members.length - 1].neighbours.before.text) rowSide = 'before';
    }
    for (const leader of members) {
      const side = rowSide && leader.neighbours[rowSide].text ? rowSide : sideOf(leader);
      if (side) {
        leader.result.context[side] = clip(leader.neighbours[side].text, limits[side]);
        leader.result.via = side;
        // a heading of this picture alone that stands before it is its name, not a section
        if (side === 'before' && leader.sectionHeading && !sharedHeadings.has(leader.sectionHeading) && leader.result.context.section && leader.result.context.before.includes(leader.result.context.section)) {
          delete leader.result.context.section;
        }
      }
    }
  }
  for (const leader of leaders) {
    if (leader.result.via) continue;
    leader.result.via = squeeze(leader.candidate.alt) ? 'alt' : 'file';
  }
  for (const leader of leaders) {
    const result = leader.result;
    result.weak = ['before', 'after', 'order', 'file'].includes(result.via) || (result.layers > 1 && result.via !== 'caption')
      || (leader.cardAborted && !['caption', 'legend'].includes(result.via));
    pictures.push(result);
  }

  // cards beside the pictured ones that have no picture (a team member without a photo)
  const noPictureCards = [];
  const seenCards = new Set();
  for (const leader of leaders) {
    const { card } = leader;
    const row = parentOf(card);
    if (!row || card === leader.element || seenCards.has(row)) continue;
    seenCards.add(row);
    const signature = element => `${element.localName}.${typeof element.className === 'string' ? element.className.trim() : ''}`;
    for (const sibling of row.children) {
      if (noPictureCards.length >= limits.noPictureCards) break;
      if (sibling === card || signature(sibling) !== signature(card) || stacksInside.has(sibling) || sibling.querySelector('img, svg, picture, video')) continue;
      const read = blockText(sibling, []);
      const siblingHeading = sibling.querySelector(headingSelector);
      if (!read.text) continue;
      noPictureCards.push({
        box: pageBox(sibling),
        context: { ...(siblingHeading ? { heading: clip(siblingHeading.textContent, limits.heading) } : {}), text: clip(siblingHeading ? blockText(sibling, [siblingHeading]).text : read.text, limits.text) },
      });
    }
  }
  const iframes = [...document.querySelectorAll('iframe')].filter(frame => {
    const rect = frame.getBoundingClientRect();
    return rect.width >= 48 && rect.height >= 48;
  }).length;
  return { pictures, noPictureCards, collapsed, iframes };
}

/**
 * The candidates of a picture list among the asset list: the asked kinds whose shorter side (the larger of shown and
 * natural size) reaches `minSize`. Returns the candidates and how many pictures were too small.
 *
 * @param {object[]} pageAssets What collectAssetsInPage() (and collectShadowPicturesInPage()) returned
 * @param {{kinds: string[], minSize: number}} options
 * @returns {{candidates: object[], belowMinSize: number}}
 */
export const selectPictureCandidates = (pageAssets, { kinds, minSize }) => {
  const candidates = [];
  let belowMinSize = 0;
  for (const asset of pageAssets) {
    if (!kinds.includes(asset.kind) || (asset.kind === 'image' && !asset.url)) continue;
    const side = Math.min(Math.max(asset.width ?? 0, asset.naturalWidth ?? 0), Math.max(asset.height ?? 0, asset.naturalHeight ?? 0));
    if (side >= minSize) candidates.push(asset);
    else belowMinSize++;
  }
  return { candidates, belowMinSize };
};

/**
 * One entry per place of a picture: the candidate's asset facts (id from the registry, type and buffer state from the
 * tab's responses) with its context. Copies (the same file with the same context, a carousel's clones) are one entry
 * with `uses`; an on-screen copy gives the box. The same file with another context is another place: the first keeps
 * the asset id (`a5`), the next ones get `a5#2`, `a5#3` in page order. A stack names its other layers' ids.
 *
 * @param {object[]} candidates selectPictureCandidates().candidates
 * @param {object[]} pictures readPictureContextInPage().pictures
 * @param {Map<string, object>} responses The tab's responses by URL
 * @param {import('./asset-list.mjs').AssetRegistry} registry
 * @returns {object[]} In page order (top to bottom, left to right)
 */
export const buildPictureEntries = (candidates, pictures, responses, registry) => {
  const entries = [];
  const byCloneKey = new Map();
  const idOf = asset => registry.idFor(assetKeyOf(asset), { kind: asset.kind, url: asset.url ?? null, selector: asset.selector ?? null, pseudo: asset.pseudo ?? null });
  for (const picture of pictures) {
    const asset = candidates[picture.index];
    if (!asset) continue;
    const key = assetKeyOf(asset);
    const cloneKey = `${key}\n${JSON.stringify(picture.context)}`;
    const known = byCloneKey.get(cloneKey);
    if (known) {
      known.uses++;
      if (known.offScreen && !picture.offScreen) Object.assign(known, { box: picture.box, cardBox: picture.cardBox, offScreen: false, selector: asset.selector });
      continue;
    }
    const response = asset.url ? responses.get(asset.url) : null;
    const largestUrl = asset.kind === 'image' ? pickLargestCandidate((asset.srcsets ?? []).join(', '), null) : null;
    const assetId = idOf(asset);
    // the other files of its stack (a layer of the same file, a hover copy, is no other picture)
    const layerIds = [...new Set((picture.layerIndexes ?? []).map(index => candidates[index]).filter(Boolean).map(idOf))].filter(layerId => layerId !== assetId);
    const entry = {
      assetId,
      kind: asset.kind, region: asset.region ?? null, url: asset.url ?? null,
      mime: response?.mimeType ?? (asset.kind === 'svg' ? 'image/svg+xml' : null), size: response?.size ?? asset.bytes ?? null,
      status: response?.status ?? null, width: asset.width ?? null, height: asset.height ?? null,
      naturalWidth: asset.naturalWidth ?? null, naturalHeight: asset.naturalHeight ?? null, alt: asset.alt ?? null,
      ref: registry.refByKey.get(key) ?? null, buffered: asset.kind === 'svg' ? true : Boolean(response), uses: 1,
      ...(largestUrl && largestUrl !== asset.url ? { largestUrl } : {}),
      selector: asset.selector, pseudo: asset.pseudo ?? null, box: picture.box, cardBox: picture.cardBox, context: picture.context,
      via: picture.via, weak: picture.weak, attributes: picture.attributes, layers: picture.layers,
      ...(layerIds.length ? { layerIds } : {}), offScreen: picture.offScreen,
    };
    byCloneKey.set(cloneKey, entry);
    entries.push(entry);
  }
  entries.sort((first, second) => first.box.y - second.box.y || first.box.x - second.box.x);
  const places = new Map();
  for (const entry of entries) {
    const place = (places.get(entry.assetId) ?? 0) + 1;
    places.set(entry.assetId, place);
    entry.id = place === 1 ? entry.assetId : `${entry.assetId}#${place}`;
  }
  return entries;
};

/**
 * The page area that marks the asked entries (in the asked order): each entry's card, cut CARD_BELOW_PICTURE below
 * the picture, joined until the area would pass `maxAreaHeight`. Off-screen entries (a carousel's hidden slides) are
 * never in a page picture; a sheet takes MAX_SHEET_TILES, a crop MAX_CROP_TILES (off-screen ones as well). Marks
 * `inPicture`.
 *
 * @param {object[]} entries
 * @param {{picture: string, maxAreaHeight?: number}} options
 * @returns {{marked: object[], area: {fromY: number, toY: number}|null}}
 */
export const selectMarkArea = (entries, { picture, maxAreaHeight = MAX_PICTURE_AREA_HEIGHT }) => {
  const marked = [];
  let fromY = null;
  let toY = null;
  let full = false;
  let tiles = 0;
  for (const source of entries) {
    const entry = { ...source, inPicture: false };
    if (picture === 'sheet' || picture === 'crop') {
      const allowed = picture === 'sheet' ? MAX_SHEET_TILES : MAX_CROP_TILES;
      if (tiles < allowed && (picture === 'sheet' || !entry.offScreen)) {
        entry.inPicture = true;
        tiles++;
      }
    } else if (!full && !entry.offScreen && entry.box.width > 0 && entry.box.height > 0) {
      const top = Math.max(0, Math.min(entry.box.y, entry.cardBox.y) - AREA_MARGIN);
      const pictureBottom = entry.box.y + entry.box.height;
      const cardBottom = entry.cardBox.y + entry.cardBox.height;
      const bottom = Math.max(pictureBottom, Math.min(cardBottom, pictureBottom + CARD_BELOW_PICTURE)) + AREA_MARGIN;
      const nextFrom = fromY === null ? top : Math.min(fromY, top);
      const nextTo = Math.max(toY ?? 0, bottom);
      if (fromY !== null && nextTo - nextFrom > maxAreaHeight) {
        full = true;
      } else {
        fromY = nextFrom;
        toY = nextTo;
        entry.inPicture = true;
      }
    }
    marked.push(entry);
  }
  const area = fromY === null ? null : { fromY, toY: Math.min(toY, fromY + maxAreaHeight) };
  return { marked, area };
};

/**
 * Runs in the page: for pictures that still show a placeholder (a data: URL), the address a lazy loader keeps in a
 * data attribute (`data-src`, `data-lazy-src`, `data-original`, the first of `data-srcset`). Self-contained.
 *
 * @param {{selectors: string[]}} input selectors of the asset list (no shadow paths)
 * @returns {Record<string, string>} selector → absolute address
 */
export function readLazyAddressesInPage({ selectors }) {
  const found = {};
  for (const selector of selectors) {
    let element = null;
    try { element = document.querySelector(selector); } catch { element = null; }
    if (!element) continue;
    const value = element.getAttribute('data-src') ?? element.getAttribute('data-lazy-src') ?? element.getAttribute('data-original')
      ?? (element.getAttribute('data-srcset') ?? element.getAttribute('data-lazy-srcset') ?? '').split(',')[0].trim().split(/\s+/)[0];
    if (!value) continue;
    try {
      const url = new URL(value, document.baseURI);
      if (url.protocol === 'http:' || url.protocol === 'https:') found[selector] = url.href.split('#')[0];
    } catch {
      // no address
    }
  }
  return found;
}

/** The locator of a picture-list selector (`>>>` into shadow roots) for Playwright: `css=a >> css=b` */
export const locatorSelectorOf = selector => selector.split(' >>> ').map(part => `css=${part}`).join(' >> ');
