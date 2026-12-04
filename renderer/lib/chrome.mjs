// One Google Chrome per process (channel "chrome", headed in Xvfb, driven by Patchright), shared by the stateless
// renders and the sessions of the same process. Contexts isolate the jobs from each other.
import { chromium } from 'patchright';

import { chromeArguments, LOCALE, TIMEZONE } from './chrome-arguments.mjs';

export { chromeArguments, LOCALE, TIMEZONE };

/**
 * The signals stay with the server (server.mjs): Patchright would otherwise close Chrome on SIGTERM itself, and a
 * draining pod would lose its open sessions at once.
 *
 * @param {{noSandbox: boolean, headless?: boolean}} options headless only for local runs without a display
 * @returns {Promise<import('playwright-core').Browser>}
 */
export const launchChrome = ({ noSandbox, headless = process.env.RENDER_HEADLESS === '1' }) =>
  chromium.launch({ channel: 'chrome', headless, args: chromeArguments({ noSandbox }), handleSIGINT: false, handleSIGTERM: false, handleSIGHUP: false });
