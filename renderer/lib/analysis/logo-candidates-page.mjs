// The fixed logo reader that runs inside the page (isolated world, read-only): the FACTS of every element that may show
// the logo, nothing scored here (lib/analysis/logo-select.mjs ranks them in Node, unit-tested). An element counts as a
// place of the logo when it sits in a link to the start page, in a `nav` / `[role=navigation]`, in the top 200 px of
// the page or in the footer. Its picture is what the browser paints: an `<img>` (the source it shows), an inline
// `<svg>`, or a CSS `background-image` from any stylesheet (computed, so a class rule counts as much as an inline
// style), also on `::before` / `::after`. The function must stay self-contained (it is serialized into the page).

/**
 * @param {{scopePath?: string|null, maxElements?: number}} options scopePath: CSS path of a subtree to search instead of the page
 */
export function collectLogoFactsInPage({ scopePath = null, maxElements = 8000 }) {
  const scope = scopePath ? document.querySelector(scopePath) : document.body;
  if (!scope) return { error: 'SCOPE_NOT_FOUND' };
  const viewportWidth = window.innerWidth;
  const viewportHeight = window.innerHeight;
  const absoluteUrl = value => {
    if (!value || typeof value !== 'string') return null;
    try { return new URL(value, document.baseURI).href; } catch { return null; }
  };
  const fileNameOf = url => {
    try { return decodeURIComponent(new URL(url, location.href).pathname.split('/').pop() ?? '').toLowerCase(); } catch { return ''; }
  };
  const cssPath = element => {
    const parts = [];
    let current = element;
    while (current && current.nodeType === 1 && current !== document.documentElement) {
      const parent = current.parentElement;
      if (!parent) break;
      parts.unshift(`${current.localName}:nth-child(${Array.prototype.indexOf.call(parent.children, current) + 1})`);
      current = parent;
    }
    parts.unshift('html');
    return parts.join(' > ');
  };
  const isHidden = style => style.display === 'none' || style.visibility === 'hidden' || parseFloat(style.opacity) === 0;
  const isStartLink = anchor => {
    if (!anchor || !anchor.href) return false;
    try {
      const target = new URL(anchor.href, location.href);
      return target.origin === location.origin && /^\/([a-z]{2}([-_][a-z]{2})?\/?)?(index\.[a-z]+)?$/i.test(target.pathname);
    } catch {
      return false;
    }
  };
  const wordsOf = element => (element ? [element.id, element.getAttribute('class'), element.getAttribute('alt'), element.getAttribute('aria-label'), element.getAttribute('title'), element.localName === 'svg' ? element.querySelector('title')?.textContent : null] : [])
    .filter(value => typeof value === 'string' && value).join(' ').toLowerCase();
  const backgroundUrls = value => (!value || value === 'none') ? [] : Array.from(value.matchAll(/url\(\s*(['"]?)(.*?)\1\s*\)/g)).map(match => absoluteUrl(match[2])).filter(Boolean);

  // the pictures the site declares as its logo, and its icons
  let jsonLdLogo = null;
  const findLogo = value => {
    if (!value || typeof value !== 'object' || jsonLdLogo) return;
    if (Array.isArray(value)) { value.forEach(findLogo); return; }
    const types = [].concat(value['@type'] ?? []);
    if (value.logo && types.some(type => /Organization|Corporation|InsuranceAgency|LocalBusiness/i.test(type))) {
      jsonLdLogo = typeof value.logo === 'string' ? value.logo : (value.logo.url ?? value.logo.contentUrl ?? null);
      return;
    }
    Object.values(value).forEach(findLogo);
  };
  for (const script of document.querySelectorAll('script[type="application/ld+json"]')) {
    try { findLogo(JSON.parse(script.textContent)); } catch { /* invalid JSON-LD */ }
  }
  const icons = Array.from(document.querySelectorAll('link[rel~="icon"], link[rel="apple-touch-icon"], link[rel="apple-touch-icon-precomposed"], link[rel="mask-icon"]'))
    .slice(0, 12).map(link => ({ rel: (link.getAttribute('rel') ?? '').toLowerCase(), url: absoluteUrl(link.getAttribute('href')), sizes: link.getAttribute('sizes'), type: link.getAttribute('type') }))
    .filter(icon => icon.url);

  const elements = [];
  let visited = 0;
  for (const element of [scope, ...scope.querySelectorAll('*')]) {
    if (++visited > maxElements || elements.length >= 80) break;
    const tag = element.localName;
    if (['script', 'style', 'link', 'meta', 'noscript', 'template', 'source', 'picture', 'head', 'title', 'br'].includes(tag)) continue;
    if (element.closest('svg') && tag !== 'svg') continue;
    if (tag === 'svg' && element.parentElement?.closest('svg')) continue;
    const anchor = element.closest('a');
    const inNav = Boolean(element.closest('nav, [role="navigation"]'));
    const inFooter = Boolean(element.closest('footer, [role="contentinfo"]'));
    const inHomeLink = isStartLink(anchor);
    const rect = element.getBoundingClientRect();
    const top = Math.round(rect.top + window.scrollY);
    if (!inHomeLink && !inNav && !inFooter && top >= 200) continue;
    const pictures = [];
    if (tag === 'img') {
      const url = element.currentSrc || absoluteUrl(element.getAttribute('src'));
      if (url) pictures.push({ type: 'img', url });
    } else if (tag === 'svg') {
      pictures.push({ type: 'svg', url: null, svgChars: element.outerHTML.length });
    } else if (tag !== 'html' && tag !== 'body') {
      const hasOwnPictures = Boolean(element.querySelector('img, svg, picture'));
      const style = getComputedStyle(element);
      // a wrapper whose background holds pictures of its own yields to them
      if (!hasOwnPictures) for (const url of backgroundUrls(style.backgroundImage).slice(0, 1)) pictures.push({ type: 'background', url });
      for (const pseudo of ['::before', '::after']) {
        const pseudoStyle = getComputedStyle(element, pseudo);
        if (!pseudoStyle.content || pseudoStyle.content === 'none' || pseudoStyle.content === 'normal' || isHidden(pseudoStyle)) continue;
        for (const url of backgroundUrls(pseudoStyle.backgroundImage).slice(0, 1)) pictures.push({ type: 'background', pseudo, url });
      }
    }
    if (pictures.length === 0) continue;
    const style = getComputedStyle(element);
    if (isHidden(style) || rect.width < 16 || rect.height < 10) continue;
    const anchorRect = anchor ? anchor.getBoundingClientRect() : null;
    for (const picture of pictures) {
      elements.push({
        ...picture, path: cssPath(element), tag, width: Math.round(rect.width), height: Math.round(rect.height), left: Math.round(rect.left + window.scrollX), top,
        inHomeLink, inNav, inFooter, anchorTop: anchorRect ? Math.round(anchorRect.top + window.scrollY) : null,
        ownWords: `${wordsOf(element)} ${picture.url ? fileNameOf(picture.url) : ''}`.trim(),
        nearWords: [element.parentElement, element.parentElement?.parentElement, anchor].map(wordsOf).filter(Boolean).join(' '),
        alt: element.getAttribute('alt') ?? element.getAttribute('aria-label') ?? (anchor ? anchor.getAttribute('aria-label') : null),
      });
    }
  }
  return {
    pageUrl: location.href, viewportWidth, viewportHeight, elements, icons, jsonLdLogo: absoluteUrl(jsonLdLogo),
    ogLogo: absoluteUrl(document.querySelector('meta[property="og:logo"], meta[name="og:logo"]')?.getAttribute('content') ?? null),
  };
}
