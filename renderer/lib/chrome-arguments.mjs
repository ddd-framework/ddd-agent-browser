// Chrome's locale, flags and sandbox setting, without the browser library, so the unit tests can check them.
export const LOCALE = 'de-DE';
export const TIMEZONE = 'Europe/Berlin';

/**
 * Whether Chrome runs with its sandbox: `RENDER_CHROME_SANDBOX` `1` (on) or `0` (off, the default). Off is what most
 * clusters can run (runc with the RuntimeDefault seccomp profile, or AppArmor restricting unprivileged user namespaces:
 * Chrome's sandbox cannot start there). Without the sandbox one renderer exploit reaches every session of the pod; the
 * way to switch it on is a sandboxing runtime (gVisor) plus `RENDER_CHROME_SANDBOX=1`, tried on a dev deployment first.
 * The older `RENDER_CHROME_NO_SANDBOX=0` still means on when `RENDER_CHROME_SANDBOX` is not set. Any other value stops
 * the start.
 *
 * @param {Record<string, string|undefined>} env
 * @returns {boolean}
 */
export const chromeSandboxFromEnv = (env = process.env) => {
  const raw = String(env.RENDER_CHROME_SANDBOX ?? '').trim();
  if (raw === '1') return true;
  if (raw === '0') return false;
  if (raw !== '') throw new Error(`RENDER_CHROME_SANDBOX must be 1 or 0, not ${JSON.stringify(raw)}`);
  return String(env.RENDER_CHROME_NO_SANDBOX ?? '').trim() === '0';
};

/**
 * Chrome's flags.
 *
 * Site isolation is off on purpose, with and without the sandbox: the address guard and the submission rule intercept
 * requests per page target (CDP Fetch), and with site isolation a cross-site iframe runs in its own renderer process
 * whose subresources and redirect hops that interceptor does not see (measured: with site isolation on, a cross-site
 * frame's picture redirected to a loopback address was fetched before any per-frame interceptor could attach). In one
 * process per page every request of every frame, worker and redirect hop passes the guard. Isolation between the
 * sessions and renders does not depend on it: each is its own browser context, and Chrome never shares a renderer
 * process between contexts; with the sandbox on, a compromised page process stays inside its sandbox.
 *
 * Sandbox off (the default): `--no-sandbox`. On: without it — a Chrome that cannot start sandboxed fails the launch
 * (launchChrome() in chrome.mjs), never a silent fallback. Leaving the switch out here is not enough: Playwright adds
 * `--no-sandbox` to its own default switches unless the launch passes `chromiumSandbox: true` (chromeLaunchOptions()
 * in chrome.mjs), and the state reported is read from the processes (chrome-sandbox-state.mjs).
 *
 * @param {{sandbox: boolean}} options
 * @returns {string[]}
 */
export const chromeArguments = ({ sandbox }) => {
  const args = [
    `--lang=${LOCALE}`,
    '--window-size=1920,1080',
    '--force-webrtc-ip-handling-policy=disable_non_proxied_udp',
    '--webrtc-ip-handling-policy=disable_non_proxied_udp',
    '--disable-quic',
    '--disable-site-isolation-trials',
    // no SharedWorker: a shared worker is its own target, so neither the tab's CDP Fetch layer nor the context route
    // sees its requests — a fetch() from one reached loopback on any port (measured, Chrome 158). Pages see
    // `typeof SharedWorker === 'undefined'`, as on older mobile Chrome; a site that needs one falls back or fails.
    '--disable-shared-workers',
    // one --disable-features only (a second one replaces the first). BackForwardCache: without site isolation every
    // navigation of a tab stays in one renderer process, and the cache kept the pages left behind alive in it — the
    // page process grew by about 110 MB per navigation (398 → 751 MB after 5, ~1.2 GB after 20; measured 2026-11-29,
    // 60 captures of one site in one tab). Nothing goes back in history, so the cache only costs memory.
    '--disable-features=IsolateOrigins,site-per-process,BackForwardCache',
  ];
  if (!sandbox) args.push('--no-sandbox');
  return args;
};
