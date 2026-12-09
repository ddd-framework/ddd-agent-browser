// A layer a click put over the whole page: an ad interstitial (a vignette in a full-viewport iframe), a modal, a
// cover. The `act` answer of a click names it as `overlay {kind, tag, id}` when the click made it appear, so the caller
// can say that a click meant to start a download only opened an overlay. Read only: nothing is closed or clicked here.

/** A layer counts when it covers at least this share of the viewport's width and of its height */
export const OVERLAY_COVERED_SHARE = 0.85;

/**
 * Runs in the page: the outermost layer at the viewport's centre that covers the viewport (an iframe, a fixed element,
 * an open dialog or an `aria-modal` element), or null.
 *
 * @param {number} coveredShare
 * @returns {{kind: 'iframe'|'layer', tag: string, id: string}|null}
 */
export const findCoveringLayerInPage = coveredShare => {
  const viewportWidth = window.innerWidth;
  const viewportHeight = window.innerHeight;
  if (!viewportWidth || !viewportHeight) return null;
  let found = null;
  for (let element = document.elementFromPoint(viewportWidth / 2, viewportHeight / 2); element && element !== document.body && element !== document.documentElement; element = element.parentElement) {
    const style = getComputedStyle(element);
    if (style.visibility === 'hidden' || style.display === 'none' || Number(style.opacity) === 0) continue;
    const rect = element.getBoundingClientRect();
    if (rect.width < viewportWidth * coveredShare || rect.height < viewportHeight * coveredShare) continue;
    const isFrame = element.localName === 'iframe';
    if (isFrame || style.position === 'fixed' || (element.localName === 'dialog' && element.open) || element.getAttribute('aria-modal') === 'true') {
      found = { kind: isFrame ? 'iframe' : 'layer', tag: element.localName, id: String(element.id ?? '').slice(0, 60) };
    }
  }
  return found;
};

/**
 * The overlay a click made appear: the covering layer after it, unless the same layer covered the page before.
 *
 * @param {{kind: string, tag: string, id: string}|null} layerBefore
 * @param {{kind: string, tag: string, id: string}|null} layerAfter
 * @returns {{kind: string, tag: string, id: string}|null}
 */
export const findNewOverlay = (layerBefore, layerAfter) => {
  if (!layerAfter) return null;
  if (layerBefore && layerBefore.tag === layerAfter.tag && layerBefore.id === layerAfter.id && layerBefore.kind === layerAfter.kind) return null;
  return { kind: layerAfter.kind === 'iframe' ? 'iframe' : 'layer', tag: String(layerAfter.tag).slice(0, 30), id: String(layerAfter.id ?? '').slice(0, 60) };
};

/**
 * Reads the covering layer of a page; null when the page cannot answer (closed, navigating).
 *
 * @param {import('patchright').Page} page
 */
export const readCoveringLayer = page => page.evaluate(findCoveringLayerInPage, OVERLAY_COVERED_SHARE).catch(() => null);
