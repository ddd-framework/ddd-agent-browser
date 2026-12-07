// A stand-in for BrowserSession that needs no Chrome: server.mjs loads it only with RENDER_TEST_FAKE_SESSIONS=1, so the
// unit tests can run the real server (routing, peer port, drain) as a child process in the image build.
//
// navigate to a URL with `?sleepMs=<n>` waits that long (a slow action for drain and abort tests); a screenshot answers
// `height` × 1000 bytes of content. RENDER_TEST_FAKE_CHROME_START_MS delays the stand-in's readiness (a signal during the
// start), RENDER_TEST_FAKE_CLOSE_MS each session's close (the shutdown phase).
const sleep = milliseconds => new Promise(resolve => setTimeout(resolve, milliseconds));

/**
 * The stand-in for the Chrome launch: ready after RENDER_TEST_FAKE_CHROME_START_MS (default 0), so a test can signal the
 * server while it is still starting.
 */
export const startFakeChrome = () => sleep(Number.parseInt(process.env.RENDER_TEST_FAKE_CHROME_START_MS ?? '0', 10) || 0);

/**
 * @param {{key: string, callerClass: string, limits: object}} setup The setup SessionManager hands its factory
 */
export const createFakeSession = ({ key, callerClass, limits }) => {
  let url = 'about:blank';
  const outcome = (reason, fields = {}) => ({ reason, ...fields });
  const session = {
    key,
    callerClass,
    limits,
    createdAt: Date.now(),
    lastActivity: Date.now(),
    queued: 0,
    consentPending: false,
    closed: null,
    get isClosed() {
      return session.closed !== null;
    },
    async start() {},
    async close(cause) {
      session.closed ??= { cause };
      // RENDER_TEST_FAKE_CLOSE_MS: a slow close, so a test can watch the shutdown phase
      const closeMs = Number.parseInt(process.env.RENDER_TEST_FAKE_CLOSE_MS ?? '0', 10) || 0;
      if (closeMs > 0) await sleep(closeMs);
    },
    async run(work) {
      session.queued++;
      try {
        return await work();
      } finally {
        session.queued--;
        session.lastActivity = Date.now();
      }
    },
    limitsView: () => ({ maxTabs: limits.maxTabs, idleSeconds: limits.idleMs / 1000, idleWithConsentSeconds: limits.idleWithConsentMs / 1000, maxSeconds: limits.maxAgeMs / 1000 }),
    tabList: async () => [{ tab: 't1', url, title: 'fake', active: true }],
    async navigateAction(body) {
      const sleepMs = Number(new URL(body.url).searchParams.get('sleepMs') ?? 0);
      if (sleepMs > 0) await sleep(sleepMs);
      url = body.url;
      return outcome('OK', { tab: 't1', finalUrl: url, statusCode: 200, title: 'fake', snapshot: { mode: 'outline', text: `fake page ${url}`, nextCursor: null } });
    },
    snapshotAction: async body => outcome('OK', { mode: body.mode, text: `fake page ${url}`, nextCursor: null }),
    act: async () => outcome('OK', { url, navigated: false, changed: '' }),
    screenshotAction: async body => outcome('OK', { content: Buffer.alloc(body.height * 1000, 1).toString('base64'), format: body.format, width: 1280, height: body.height }),
    tabsAction: async () => outcome('OK', { tabs: [{ tab: 't1', url, title: 'fake', active: true }] }),
    analyseAction: async body => outcome('OK', { name: body.name }),
    filesAction: () => outcome('CAPTURE_GONE', {}),
    logAction: () => outcome('OK', { events: [], nextSeq: 0, open: true }),
  };
  return session;
};
