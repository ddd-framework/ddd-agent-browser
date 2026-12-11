// B-B19: tabs and contexts are reserved synchronously, before the first await. A page that opens 20 popups in one task
// and the session API opening tabs at the same time never hold more tabs than the limit; refused pages are closed and
// their slots come back. Sessions (one browser context each) of one caller class are reserved the same way. No browser:
// the page setup is a stand-in that takes a moment, as the CDP setup of a real tab does. `npm test`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { BrowserSession, SESSION_LIMITS } from '../lib/session/session.mjs';
import { SessionManager } from '../lib/session/manager.mjs';

const sleep = milliseconds => new Promise(resolve => setTimeout(resolve, milliseconds));

/** A page stand-in: closing it fires its close listeners, as a real page does. */
const createFakePage = () => {
  const listeners = [];
  const page = {
    closed: false,
    url: () => 'about:blank',
    on: (event, listener) => { if (event === 'close') listeners.push(listener); },
    close: async () => {
      if (page.closed) return;
      page.closed = true;
      for (const listener of listeners) listener();
    },
  };
  return page;
};

/**
 * A session whose tab setup is a stand-in (a few awaits, then the tab is filed, as setupTab() does), with a sampler of
 * the most tabs ever held at once.
 */
class SampledSession extends BrowserSession {
  constructor(maxTabs) {
    super({ key: 'k', callerClass: 'dev', browser: null, options: {}, log: () => {}, limits: { ...SESSION_LIMITS, maxTabs } });
    this.mostTabs = 0;
    this.context = { newPage: async () => { await sleep(1); const page = createFakePage(); queueMicrotask(() => void this.adoptPage(page)); return page; } };
  }

  async setupTab(page) {
    await sleep(5 + Math.floor(Math.random() * 5));
    const id = `t${++this.tabCounter}`;
    const tab = { id, page };
    page.on('close', () => this.tabs.delete(id));
    this.tabs.set(id, tab);
    this.mostTabs = Math.max(this.mostTabs, this.tabs.size);
    return tab;
  }
}

const popupStorm = async (session, popups = 20, opens = 5) => {
  const pages = Array.from({ length: popups }, () => createFakePage());
  // one task: every popup's adoption starts before any of them awaited (the context's `page` events)
  const adoptions = pages.map(page => session.adoptPage(page));
  const openings = Array.from({ length: opens }, () => session.openTab().catch(() => null));
  const results = await Promise.all([...adoptions, ...openings]);
  return { pages, results };
};

test('B-B19: 20 popups in one task and 5 concurrent opens never hold more than maxTabs 1; the refused pages are closed and the slot comes back', async () => {
  const session = new SampledSession(1);
  const { pages, results } = await popupStorm(session);
  assert.equal(session.mostTabs, 1, 'never two tabs at once');
  assert.equal(session.tabs.size, 1);
  assert.equal(results.filter(Boolean).length, 1, 'exactly one page became a tab');
  assert.equal(pages.filter(page => page.closed).length + (results.slice(0, 20).some(Boolean) ? 1 : 0), 20, 'every refused popup is closed');
  assert.equal(session.tabReservations, 0, 'no reservation left behind');
  assert.equal(session.tabHandovers, 0);
  // the one tab closes: a later open gets the slot again
  await [...session.tabs.values()][0].page.close();
  assert.equal(session.tabs.size, 0);
  const reopened = await session.openTab();
  assert.ok(reopened, 'a later open succeeds once the tab is closed');
  assert.equal(session.tabs.size, 1);
});

test('B-B19: with maxTabs 3 the storm ends with exactly 3 tabs and nothing reserved', async () => {
  const session = new SampledSession(3);
  await popupStorm(session, 20, 5);
  assert.equal(session.mostTabs, 3);
  assert.equal(session.tabs.size, 3);
  assert.equal(session.tabReservations, 0);
});

test('B-B19: a failed tab setup gives its slot back', async () => {
  const session = new SampledSession(1);
  session.setupTab = async () => { await sleep(1); throw new Error('target closed'); };
  assert.equal(await session.adoptPage(createFakePage()), null);
  assert.equal(session.tabReservations, 0);
  delete session.setupTab;
  assert.ok(await session.adoptPage(createFakePage()), 'the slot is free again');
});

test('B-B19 mutation: check-then-await without a reservation lets simultaneous popups pass the limit (this suite would fail)', async () => {
  const session = new SampledSession(1);
  // the 1.0.x check: the count of filed tabs only, the tab filed after the awaits of its setup
  session.takeTabSlot = () => session.tabs.size < session.limits.maxTabs;
  session.releaseTabSlot = () => {};
  await popupStorm(session, 20, 0);
  assert.ok(session.mostTabs > 1, `without the reservation ${session.mostTabs} tabs were held at once`);
});

test('B-B19 contexts: concurrent session creates of one caller class with a cap of 1 open exactly one context', async () => {
  let contextsOpen = 0;
  let mostContexts = 0;
  const manager = new SessionManager({
    incarnation: 'abcdef0123456789',
    getBrowser: () => null,
    maxSessionsFor: () => 1,
    log: () => {},
    createSession: ({ key, callerClass }) => ({
      key,
      callerClass,
      isClosed: false,
      async start() {
        await sleep(5);
        contextsOpen++;
        mostContexts = Math.max(mostContexts, contextsOpen);
      },
      async close() { contextsOpen = Math.max(0, contextsOpen - 1); this.isClosed = true; },
    }),
  });
  try {
    const outcomes = await Promise.allSettled(Array.from({ length: 10 }, () => manager.open('dev', {})));
    assert.equal(outcomes.filter(outcome => outcome.status === 'fulfilled').length, 1);
    assert.ok(outcomes.filter(outcome => outcome.status === 'rejected').every(outcome => outcome.reason.statusCode === 429));
    assert.equal(mostContexts, 1);
  } finally {
    await manager.closeAll('shutdown');
  }
});
