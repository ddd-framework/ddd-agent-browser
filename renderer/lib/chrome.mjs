// One Google Chrome per process (channel "chrome", headed in Xvfb, driven by Patchright), shared by the stateless
// renders and the sessions of the same process. Contexts isolate the jobs from each other.
import fs from 'node:fs';
import path from 'node:path';
import { chromium } from 'patchright';

import { chromeArguments, chromeSandboxFromEnv, LOCALE, rendererCapsFromEnv, TIMEZONE } from './chrome-arguments.mjs';
import { PROXY_BYPASS } from './egress-proxy.mjs';
import { inspectChromeSandbox, readChromeProcessTree, readSandboxViolations, SANDBOX_MISMATCH, SANDBOX_ON, SANDBOX_RECHECK_INTERVAL_MS, SANDBOX_UNKNOWN } from './chrome-sandbox-state.mjs';
import { DOWNLOADS } from './session/downloads.mjs';

export { chromeArguments, chromeSandboxFromEnv, LOCALE, rendererCapsFromEnv, TIMEZONE };

/** The only variables Chrome's processes get (B-B6): no token, key or setting of the renderer reaches them. */
export const CHROME_ENVIRONMENT_VARIABLES = ['PATH', 'HOME', 'DISPLAY', 'XAUTHORITY', 'LANG', 'TZ'];

/**
 * Chrome's own environment: the variables of CHROME_ENVIRONMENT_VARIABLES that are set, nothing else (Playwright
 * otherwise hands Chrome the whole environment of the renderer).
 *
 * @param {Record<string, string|undefined>} env
 * @returns {Record<string, string>}
 */
export const chromeEnvironment = (env = process.env) => Object.fromEntries(CHROME_ENVIRONMENT_VARIABLES
  .filter(name => typeof env[name] === 'string' && env[name] !== '').map(name => [name, env[name]]));

/** The sandbox state read from the processes of each launched Chrome (chromeSandboxStateOf()). */
const sandboxStates = new WeakMap();

/**
 * The sandbox state Chrome really runs with, read from its processes right after its launch (lib/chrome-sandbox-state.mjs).
 *
 * @param {object|null} browser
 * @returns {{state: string, reasons: string[]}|null} null before a launch
 */
export const chromeSandboxStateOf = browser => (browser ? sandboxStates.get(browser) ?? null : null);

/**
 * The options of the one Chrome launch. `chromiumSandbox` follows the setting: Playwright adds `--no-sandbox` to its
 * own default switches unless it is `true`, so leaving `--no-sandbox` out of `args` alone keeps no sandbox. No
 * `ignoreDefaultArgs`: the default switches stay as the library computes them from `chromiumSandbox`.
 *
 * `env`: Chrome's own minimal environment (chromeEnvironment()). `rendererCaps`: the pod-wide heap and Wasm caps of
 * every renderer. `proxyServer`: with the egress proxy, the proxy of every request outside a context with a proxy of
 * its own (no credential: the proxy answers 407, so such a request fails), loopback and link-local not bypassed.
 * `insecureOriginsTreatedAsSecure`: the http origins of the own pages (chromeArguments()).
 *
 * @param {{sandbox: boolean, headless: boolean, rendererCaps?: {heapBytes: number, wasmBytes: number}|null, proxyServer?: string|null, insecureOriginsTreatedAsSecure?: string[], env?: Record<string, string>}} options
 * @returns {object}
 */
export const chromeLaunchOptions = ({ sandbox, headless, rendererCaps = null, proxyServer = null, insecureOriginsTreatedAsSecure = [], env = chromeEnvironment() }) => ({
  channel: 'chrome',
  headless,
  chromiumSandbox: sandbox,
  env,
  ...(DOWNLOADS.directory ? { downloadsPath: DOWNLOADS.directory } : {}),
  ...(proxyServer ? { proxy: { server: proxyServer, bypass: PROXY_BYPASS } } : {}),
  args: chromeArguments({ sandbox, rendererCaps, insecureOriginsTreatedAsSecure }),
  handleSIGINT: false,
  handleSIGTERM: false,
  handleSIGHUP: false,
});

/**
 * The signals stay with the server (server.mjs): Patchright would otherwise close Chrome on SIGTERM itself, and a
 * draining pod would lose its open sessions at once. Downloads go to the renderer's own downloads directory, where the
 * size watch of a click download finds them (lib/session/downloads.mjs).
 *
 * With the sandbox on, a Chrome that cannot start sandboxed (no user namespaces, a seccomp profile that refuses them)
 * fails the launch with a clear error: there is no second attempt with `--no-sandbox`. After every launch the state is
 * read from Chrome's processes (no `--no-sandbox` on any of them, the renderers under seccomp-bpf); with the setting on
 * and any other state than `on` the launch fails as well, and Chrome is closed: the renderer never runs a Chrome it
 * would report as sandboxed while it is not.
 *
 * @param {{sandbox: boolean, headless?: boolean, rendererCaps?: object|null, proxyServer?: string|null, insecureOriginsTreatedAsSecure?: string[], launch?: Function, inspectSandbox?: Function}} options
 *   headless only for local runs without a display; rendererCaps, proxyServer, insecureOriginsTreatedAsSecure: chromeLaunchOptions(); launch: the
 *   browser launch, inspectSandbox: the process check (tests stub both)
 * @returns {Promise<import('playwright-core').Browser>}
 */
export const launchChrome = async ({
  sandbox,
  headless = process.env.RENDER_HEADLESS === '1',
  rendererCaps = null,
  proxyServer = null,
  insecureOriginsTreatedAsSecure = [],
  launch = options => chromium.launch(options),
  inspectSandbox = browser => inspectChromeSandbox(browser),
}) => {
  let browser;
  try {
    browser = await launch(chromeLaunchOptions({ sandbox, headless, rendererCaps, proxyServer, insecureOriginsTreatedAsSecure }));
  } catch (error) {
    if (!sandbox) throw error;
    throw new Error(`Chrome did not start with its sandbox (RENDER_CHROME_SANDBOX=1); the renderer never falls back to --no-sandbox. Run the pod under a runtime that allows Chrome's sandbox (gVisor) or set RENDER_CHROME_SANDBOX=0. Cause: ${String(error?.message ?? error).split('\n')[0]}`);
  }
  let sandboxState;
  try {
    const { state, reasons, rootPids = [] } = await inspectSandbox(browser);
    sandboxState = { state, reasons, rootPids };
  } catch (error) {
    sandboxState = { state: SANDBOX_UNKNOWN, reasons: [`the Chrome processes could not be read: ${String(error?.message ?? error).split('\n')[0]}`], rootPids: [] };
  }
  sandboxStates.set(browser, sandboxState);
  if (sandbox && sandboxState.state !== SANDBOX_ON) {
    await Promise.resolve(browser.close?.()).catch(() => {});
    throw new Error(`Chrome started without its sandbox although RENDER_CHROME_SANDBOX=1 (state read from its processes: ${sandboxState.state}; ${sandboxState.reasons.join('; ')}); the renderer never reports a sandbox it does not have. Run the pod under a runtime that allows Chrome's sandbox (gVisor) or set RENDER_CHROME_SANDBOX=0.`);
  }
  return browser;
};

/**
 * Reads a Chrome judged `on` again on a timer (readSandboxViolations()): the processes it starts later (new renderers
 * for new pages, utility processes) are judged too, not only the probe page's renderer of the launch. On a violation
 * the state becomes `mismatch` with the reasons (health and metric report it at once) and `onViolation(reasons,
 * offenders)` is called once with the process ids that broke it; the server kills them, turns not ready and ends the
 * process when the setting asks for the sandbox. Nothing is watched for a Chrome not judged `on`.
 *
 * @param {object} browser
 * @param {{onViolation: (reasons: string[], offenders: number[]) => void, intervalMs?: number, procRoot?: string}} options
 * @returns {() => void} stops the watch
 */
export const watchChromeSandbox = (browser, { onViolation, intervalMs = SANDBOX_RECHECK_INTERVAL_MS, procRoot = '/proc' }) => {
  const sandboxState = sandboxStates.get(browser);
  if (sandboxState?.state !== SANDBOX_ON || !(sandboxState.rootPids?.length > 0)) return () => {};
  let suspects = new Set();
  const timer = setInterval(() => {
    const read = readSandboxViolations({ rootPids: sandboxState.rootPids, procRoot, suspects });
    suspects = read.suspects;
    if (read.violations.length === 0) return;
    clearInterval(timer);
    sandboxStates.set(browser, { state: SANDBOX_MISMATCH, reasons: read.violations, rootPids: sandboxState.rootPids });
    onViolation(read.violations, read.offenders ?? []);
  }, intervalMs);
  timer.unref?.();
  return () => clearInterval(timer);
};

/** What every renderer process gets as `oom_score_adj` (the browser process, node and Xvfb keep theirs). */
export const RENDERER_OOM_SCORE_ADJ = 1000;
/** How often new renderers get it (a renderer starts with Chrome's own value, 300 for a page in front). */
export const RENDERER_OOM_INTERVAL_MS = 5000;

/** Error codes of a process that has exited (its /proc directory is gone). */
const PROCESS_GONE_CODES = ['ENOENT', 'ESRCH'];
/** Error codes of a write refused by the kernel: also what an exiting renderer answers (see isRendererGone()). */
const PROCESS_REFUSED_CODES = ['EACCES', 'EPERM'];

/**
 * Whether a renderer whose `oom_score_adj` write was refused (EACCES / EPERM) has in fact gone: its `status` is
 * missing, its `State:` is `Z` (zombie) or `X` (dead), or it is no longer a renderer of the tree. An exiting renderer
 * (no memory map left, or a zombie) shows its /proc files as owned by root, so a non-root writer gets EACCES although
 * the process is merely ending, e.g. the probe page's renderer of the start check. A status that cannot be read for
 * another reason is no proof of an exit.
 *
 * @param {{pid: number, rootPids: number[], procRoot: string}} options
 * @returns {boolean}
 */
const isRendererGone = ({ pid, rootPids, procRoot }) => {
  let status;
  try {
    status = fs.readFileSync(path.join(procRoot, String(pid), 'status'), 'utf8');
  } catch (error) {
    return PROCESS_GONE_CODES.includes(error?.code);
  }
  const state = /^State:\s*(\S)/m.exec(status)?.[1];
  if (state === 'Z' || state === 'X') return true;
  const processes = readChromeProcessTree({ rootPids, procRoot });
  if (processes === null) return false;
  return !processes.some(entry => entry.pid === pid && entry.type === 'renderer');
};

/**
 * Sets `oom_score_adj` of every renderer of the tree to RENDERER_OOM_SCORE_ADJ, so under memory pressure the kernel
 * kills page processes before the browser process, node or Xvfb. Chrome may lower a renderer's value again when its
 * page comes to the front; the next round raises it again. Raising the value needs no capability for a process of the
 * same user. A renderer that exited during the round is no error: ENOENT / ESRCH, and EACCES / EPERM when the process
 * then proves gone (isRendererGone()).
 *
 * @param {{rootPids: number[], procRoot?: string, writeOomScoreAdj?: (file: string, value: string) => void}} options
 *   writeOomScoreAdj: the write (tests replace it)
 * @returns {{renderers: number, applied: number, gone: number, failed: number, failedPids: number[], errors: string[]}}
 */
export const applyRendererOomScores = ({ rootPids, procRoot = '/proc', writeOomScoreAdj = (file, value) => fs.writeFileSync(file, value) }) => {
  const processes = readChromeProcessTree({ rootPids, procRoot }) ?? [];
  const renderers = processes.filter(entry => entry.type === 'renderer');
  const errors = [];
  const failedPids = [];
  let applied = 0;
  let gone = 0;
  for (const { pid } of renderers) {
    const file = path.join(procRoot, String(pid), 'oom_score_adj');
    try {
      if (Number.parseInt(fs.readFileSync(file, 'utf8'), 10) !== RENDERER_OOM_SCORE_ADJ) writeOomScoreAdj(file, String(RENDERER_OOM_SCORE_ADJ));
      applied++;
    } catch (error) {
      if (PROCESS_GONE_CODES.includes(error?.code) || (PROCESS_REFUSED_CODES.includes(error?.code) && isRendererGone({ pid, rootPids, procRoot }))) {
        gone++;
        continue;
      }
      errors.push(`renderer ${pid}: ${error?.code ?? error?.message}`);
      failedPids.push(pid);
    }
  }
  return { renderers: renderers.length, applied, gone, failed: errors.length, failedPids, errors };
};

/**
 * Applies the renderer OOM policy now and every RENDERER_OOM_INTERVAL_MS. The state is reported by `/healthz`
 * (`rendererOomScore`): `applied` after a round in which every live renderer got it, `failing` once the same live
 * renderer failed in two rounds in a row, `unknown` without /proc. A single failed round keeps the previous state;
 * `errors` carries what that round saw. The change to `failing` is logged at `warn`, the way back at `info`.
 *
 * @param {object} browser
 * @param {{log: Function, intervalMs?: number, procRoot?: string, rootPids?: number[],
 *   writeOomScoreAdj?: (file: string, value: string) => void}} options rootPids: the browser processes (default: those
 *   the launch found); writeOomScoreAdj: the write (tests replace it)
 * @returns {{state: () => object, stop: () => void}}
 */
export const watchRendererOomScores = (browser, { log, intervalMs = RENDERER_OOM_INTERVAL_MS, procRoot = '/proc', rootPids = sandboxStates.get(browser)?.rootPids ?? [], writeOomScoreAdj } = {}) => {
  let current = { policy: RENDERER_OOM_SCORE_ADJ, state: rootPids.length ? 'applied' : 'unknown', renderers: 0, errors: [] };
  let previouslyFailedPids = new Set();
  const round = () => {
    if (!rootPids.length) return;
    const outcome = applyRendererOomScores({ rootPids, procRoot, ...(writeOomScoreAdj ? { writeOomScoreAdj } : {}) });
    const failedTwice = outcome.failedPids.filter(pid => previouslyFailedPids.has(pid));
    previouslyFailedPids = new Set(outcome.failedPids);
    const state = outcome.failed === 0 ? 'applied' : (failedTwice.length > 0 ? 'failing' : current.state);
    if (state !== current.state) {
      if (state === 'failing') log('warn', 'renderer OOM score not applied: under memory pressure the kernel may kill the browser process before the pages', { errors: outcome.errors.slice(0, 5) });
      else log('info', 'renderer OOM score applied again', { renderers: outcome.renderers });
    }
    current = { policy: RENDERER_OOM_SCORE_ADJ, state, renderers: outcome.renderers, errors: outcome.errors.slice(0, 5) };
  };
  round();
  const timer = setInterval(round, intervalMs);
  timer.unref?.();
  return { state: () => current, stop: () => clearInterval(timer) };
};
