// One Google Chrome per process (channel "chrome", headed in Xvfb, driven by Patchright), shared by the stateless
// renders and the sessions of the same process. Contexts isolate the jobs from each other.
import { chromium } from 'patchright';

import { chromeArguments, chromeSandboxFromEnv, LOCALE, TIMEZONE } from './chrome-arguments.mjs';
import { DOWNLOADS } from './session/downloads.mjs';

export { chromeArguments, chromeSandboxFromEnv, LOCALE, TIMEZONE };

/**
 * The signals stay with the server (server.mjs): Patchright would otherwise close Chrome on SIGTERM itself, and a
 * draining pod would lose its open sessions at once. Downloads go to the renderer's own downloads directory, where the
 * size watch of a click download finds them (lib/session/downloads.mjs).
 *
 * With the sandbox on, a Chrome that cannot start sandboxed (no user namespaces, a seccomp profile that refuses them)
 * fails the launch with a clear error: there is no second attempt with `--no-sandbox`.
 *
 * @param {{sandbox: boolean, headless?: boolean, launch?: Function}} options headless only for local runs without a
 *   display; launch: the browser launch (tests stub it)
 * @returns {Promise<import('playwright-core').Browser>}
 */
export const launchChrome = async ({ sandbox, headless = process.env.RENDER_HEADLESS === '1', launch = options => chromium.launch(options) }) => {
  const args = chromeArguments({ sandbox });
  try {
    return await launch({ channel: 'chrome', headless, ...(DOWNLOADS.directory ? { downloadsPath: DOWNLOADS.directory } : {}), args, handleSIGINT: false, handleSIGTERM: false, handleSIGHUP: false });
  } catch (error) {
    if (!sandbox) throw error;
    throw new Error(`Chrome did not start with its sandbox (RENDER_CHROME_SANDBOX=1); the renderer never falls back to --no-sandbox. Run the pod under a runtime that allows Chrome's sandbox (gVisor) or set RENDER_CHROME_SANDBOX=0. Cause: ${String(error?.message ?? error).split('\n')[0]}`);
  }
};
