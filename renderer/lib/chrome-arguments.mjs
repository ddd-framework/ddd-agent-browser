// Chrome's locale and flags, without the browser library, so the unit tests can check them.
export const LOCALE = 'de-DE';
export const TIMEZONE = 'Europe/Berlin';

/**
 * Chrome's flags. Site isolation is switched off on purpose: the address guard and the submission rule intercept
 * requests per page target (CDP Fetch), and with site isolation a cross-site iframe runs in its own renderer process
 * whose subresources and redirect hops that interceptor never sees. In one process per page every request of every
 * frame, worker and redirect hop passes the guard. The browser holds no data, logins or secrets, so the isolation
 * between sites inside one context protects nothing here.
 *
 * @param {{noSandbox: boolean}} options
 * @returns {string[]}
 */
export const chromeArguments = ({ noSandbox }) => {
  const args = [
    `--lang=${LOCALE}`,
    '--window-size=1920,1080',
    '--force-webrtc-ip-handling-policy=disable_non_proxied_udp',
    '--webrtc-ip-handling-policy=disable_non_proxied_udp',
    '--disable-quic',
    '--disable-site-isolation-trials',
    // one --disable-features only (a second one replaces the first). BackForwardCache: without site isolation every
    // navigation of a tab stays in one renderer process, and the cache kept the pages left behind alive in it — the
    // page process grew by about 110 MB per navigation (398 → 751 MB after 5, ~1.2 GB after 20; measured 2026-11-29,
    // 60 captures of one site in one tab). Nothing goes back in history, so the cache only costs memory.
    '--disable-features=IsolateOrigins,site-per-process,BackForwardCache',
  ];
  if (noSandbox) args.push('--no-sandbox');
  return args;
};

