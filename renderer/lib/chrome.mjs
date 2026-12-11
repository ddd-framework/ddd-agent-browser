// One Google Chrome per process (channel "chrome", headed in Xvfb, driven by Patchright), shared by the stateless
// renders and the sessions of the same process. Contexts isolate the jobs from each other.
import { chromium } from 'patchright';

import { chromeArguments, chromeSandboxFromEnv, LOCALE, TIMEZONE } from './chrome-arguments.mjs';
import { inspectChromeSandbox, readSandboxViolations, SANDBOX_MISMATCH, SANDBOX_ON, SANDBOX_RECHECK_INTERVAL_MS, SANDBOX_UNKNOWN } from './chrome-sandbox-state.mjs';
import { DOWNLOADS } from './session/downloads.mjs';

export { chromeArguments, chromeSandboxFromEnv, LOCALE, TIMEZONE };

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
 * @param {{sandbox: boolean, headless: boolean}} options
 * @returns {object}
 */
export const chromeLaunchOptions = ({ sandbox, headless }) => ({
  channel: 'chrome',
  headless,
  chromiumSandbox: sandbox,
  ...(DOWNLOADS.directory ? { downloadsPath: DOWNLOADS.directory } : {}),
  args: chromeArguments({ sandbox }),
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
 * @param {{sandbox: boolean, headless?: boolean, launch?: Function, inspectSandbox?: Function}} options headless only
 *   for local runs without a display; launch: the browser launch, inspectSandbox: the process check (tests stub both)
 * @returns {Promise<import('playwright-core').Browser>}
 */
export const launchChrome = async ({
  sandbox,
  headless = process.env.RENDER_HEADLESS === '1',
  launch = options => chromium.launch(options),
  inspectSandbox = browser => inspectChromeSandbox(browser),
}) => {
  let browser;
  try {
    browser = await launch(chromeLaunchOptions({ sandbox, headless }));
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
 * the state becomes `mismatch` with the reasons (health and metric report it at once) and `onViolation` is called once;
 * the server ends the process when the setting asks for the sandbox. Nothing is watched for a Chrome not judged `on`.
 *
 * @param {object} browser
 * @param {{onViolation: Function, intervalMs?: number, procRoot?: string}} options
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
    onViolation(read.violations);
  }, intervalMs);
  timer.unref?.();
  return () => clearInterval(timer);
};
