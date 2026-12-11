// A browser session in this process with the local Google Chrome (headless), for the local browser tests and
// measurements: the same BrowserSession the server runs, without the server, the image or Xvfb. The fixture host names
// map to the fixture server (RENDER_TEST_FIXTURE_HOSTS must be set before the guard module loads: import this file
// dynamically after setting it).
import crypto from 'node:crypto';
import { chromium } from 'patchright';
import { chromeArguments } from '../../lib/chrome-arguments.mjs';
import { BrowserSession } from '../../lib/session/session.mjs';
import { validateSessionRequest } from '../../lib/session/requests.mjs';

/**
 * @param {{fixturePort?: number|null, viewportWidth?: number, viewportHeight?: number}} options
 * @returns {Promise<{session: BrowserSession, close: () => Promise<void>}>}
 */
export const openLocalSession = async ({ fixturePort = null, viewportWidth = 1280, viewportHeight = 800 } = {}) => {
  // the production flags (no site isolation, see chrome-arguments.mjs) with the local Chrome's own sandbox:
  // chromiumSandbox true, else Playwright adds --no-sandbox to its default switches by itself
  const args = chromeArguments({ sandbox: true });
  if (fixturePort) args.push('--host-resolver-rules=MAP fixtures.test 127.0.0.1,MAP other.test 127.0.0.1');
  const browser = await chromium.launch({ channel: 'chrome', headless: true, chromiumSandbox: true, args });
  const options = validateSessionRequest('open', { viewportWidth, viewportHeight });
  const key = `${crypto.randomBytes(8).toString('hex')}.${crypto.randomBytes(16).toString('hex')}`;
  const session = new BrowserSession({ key, callerClass: 'dev', browser, options, log: () => {} });
  await session.start();
  return { session, close: async () => { await session.close('closed'); await browser.close(); } };
};
