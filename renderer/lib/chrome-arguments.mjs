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

const MIB = 1024 * 1024;
/** A WebAssembly memory page (`--wasm-max-mem-pages` counts them). */
export const WASM_PAGE_BYTES = 64 * 1024;
export const DEFAULT_RENDERER_HEAP_BYTES = 2048 * MIB;
export const DEFAULT_RENDERER_WASM_BYTES = 1024 * MIB;
const MINIMUM_RENDERER_HEAP_BYTES = 256 * MIB;
const MINIMUM_RENDERER_WASM_BYTES = 16 * MIB;

const bytesFromEnv = (env, name, fallback, minimum) => {
  const raw = String(env[name] ?? '').trim();
  if (raw === '') return fallback;
  if (!/^\d+$/.test(raw)) throw new Error(`${name} must be a number of bytes, not ${JSON.stringify(raw)}`);
  const value = Number(raw);
  if (!Number.isSafeInteger(value) || value < minimum) throw new Error(`${name} must be at least ${minimum} bytes, not ${raw}`);
  return value;
};

/**
 * The pod-wide caps of every renderer (one value for every page, session and caller): the V8 old-space heap of one
 * isolate (`RENDER_RENDERER_HEAP_BYTES`, default 2 GiB, at least 256 MiB) and the size of one WebAssembly memory
 * (`RENDER_RENDERER_WASM_BYTES`, default 1 GiB, at least 16 MiB). A page above the heap cap crashes its own renderer
 * (out of memory), a Wasm memory above its cap fails to grow. They bound one isolate, not a renderer's native memory
 * (canvas, ArrayBuffer backing stores, Blink) nor the sum over a page's workers (each worker is an isolate of its own).
 * An invalid value stops the start.
 *
 * @param {Record<string, string|undefined>} env
 * @returns {{heapBytes: number, wasmBytes: number}}
 */
export const rendererCapsFromEnv = (env = process.env) => ({
  heapBytes: bytesFromEnv(env, 'RENDER_RENDERER_HEAP_BYTES', DEFAULT_RENDERER_HEAP_BYTES, MINIMUM_RENDERER_HEAP_BYTES),
  wasmBytes: bytesFromEnv(env, 'RENDER_RENDERER_WASM_BYTES', DEFAULT_RENDERER_WASM_BYTES, MINIMUM_RENDERER_WASM_BYTES),
});

/**
 * The one `--js-flags` switch of the renderer caps (a second `--js-flags` would replace the first).
 *
 * @param {{heapBytes: number, wasmBytes: number}} caps
 * @returns {string}
 */
export const rendererCapsJsFlags = ({ heapBytes, wasmBytes }) =>
  `--js-flags=--max-old-space-size=${Math.floor(heapBytes / MIB)} --wasm-max-mem-pages=${Math.floor(wasmBytes / WASM_PAGE_BYTES)}`;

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
 * The renderer caps (rendererCapsFromEnv()) are one `--js-flags`.
 *
 * `insecureOriginsTreatedAsSecure`: the http origins of the own pages (ownPageSecureOriginsOf() in own-page.mjs), one
 * `--unsafely-treat-insecure-origin-as-secure`. Chrome's Local Network Access check refuses every subresource of a
 * page that is no secure context when the resource lies in a more private address space; under the renderer's request
 * interception the main document of an own page on a private host counts as public, so its own stylesheets, scripts,
 * fonts and pictures failed (measured, Chrome 159). Only these origins are treated as secure; the check stays on for
 * every other page. Empty: no switch.
 *
 * @param {{sandbox: boolean, rendererCaps?: {heapBytes: number, wasmBytes: number}|null, insecureOriginsTreatedAsSecure?: string[]}} options
 * @returns {string[]}
 */
export const chromeArguments = ({ sandbox, rendererCaps = null, insecureOriginsTreatedAsSecure = [] }) => {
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
  if (rendererCaps) args.push(rendererCapsJsFlags(rendererCaps));
  if (insecureOriginsTreatedAsSecure.length > 0) {
    args.push(`--unsafely-treat-insecure-origin-as-secure=${insecureOriginsTreatedAsSecure.join(',')}`);
  }
  if (!sandbox) args.push('--no-sandbox');
  return args;
};
