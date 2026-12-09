// The Referer the renderer sends when it fetches a file a page showed or linked (a click-navigated file, a picture
// of the page, a file the PHP side streams by address): what Chrome itself sends under its default policy
// `strict-origin-when-cross-origin`, so a site's hotlink check that lets a real visitor through lets the fetch through
// too, and no more of the page's address leaves than Chrome would let leave:
//   same origin                  the page's address without its fragment (path and query included)
//   another origin               the page's origin with a trailing slash (`https://www.example.com/`)
//   https page, http target      none (a downgrade)
// Only http(s) pages give a Referer; never cookies, never credentials of the page's address.

/**
 * @param {string|null|undefined} pageUrl the page that showed or linked the file
 * @param {string} targetUrl the file's address
 * @returns {string|null} the Referer value, or null when none is sent
 */
export const refererFor = (pageUrl, targetUrl) => {
  let page;
  let target;
  try {
    page = new URL(String(pageUrl ?? ''));
    target = new URL(String(targetUrl ?? ''));
  } catch {
    return null;
  }
  if ((page.protocol !== 'http:' && page.protocol !== 'https:') || (target.protocol !== 'http:' && target.protocol !== 'https:')) return null;
  if (page.protocol === 'https:' && target.protocol === 'http:') return null;
  page.hash = '';
  page.username = '';
  page.password = '';
  if (page.origin === target.origin) return page.href.slice(0, 2048);
  return `${page.origin}/`;
};

/**
 * The Referer as a header object to spread into a request's headers: `{Referer: …}`, or `{}` when none is sent.
 *
 * @param {string|null|undefined} pageUrl
 * @param {string} targetUrl
 * @returns {Record<string, string>}
 */
export const refererHeader = (pageUrl, targetUrl) => {
  const referer = refererFor(pageUrl, targetUrl);
  return referer ? { Referer: referer } : {};
};
