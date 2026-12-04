// Signals during the start: lib/early-signals.mjs remembers a signal that arrives before the server took over, and the
// real server.mjs (stand-in sessions, no Chrome) ends with 0 on a signal before it is ready, without taking a session.
// Child processes on localhost only, ports picked by the system.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { spawn, spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const SERVER_PATH = fileURLToPath(new URL('../server.mjs', import.meta.url));
const EARLY_SIGNALS_URL = new URL('../lib/early-signals.mjs', import.meta.url).href;
const SIGNAL_BEFORE_TAKEOVER_PATH = fileURLToPath(new URL('./fixtures/signal-before-takeover.mjs', import.meta.url));
const PEERED = { RENDER_PEER_SERVICE: 'localhost', RENDER_PEER_TOKEN: 'peer-secret', RENDER_DRAIN_TIMEOUT_SECONDS: '600' };

const sleep = milliseconds => new Promise(resolve => setTimeout(resolve, milliseconds));
const waitFor = async (check, { timeoutMs = 10_000, everyMs = 50, what = 'condition' } = {}) => {
  const deadline = Date.now() + timeoutMs;
  for (;;) {
    const value = await check();
    if (value) return value;
    if (Date.now() > deadline) throw new Error(`timed out waiting for ${what}`);
    await sleep(everyMs);
  }
};

// ---- lib/early-signals.mjs (in a child: the module installs process-wide listeners)

test('early signals: a signal before the takeover is kept and handed over in order; later ones go straight to the handler', () => {
  const script = `
    const { takeOverSignals } = await import(${JSON.stringify(EARLY_SIGNALS_URL)});
    // signal listeners do not keep the event loop alive
    const keepAlive = setInterval(() => {}, 1000);
    let seen = 0;
    const both = new Promise(resolve => { const count = () => { if (++seen === 2) resolve(); }; process.on('SIGTERM', count); process.on('SIGINT', count); });
    process.kill(process.pid, 'SIGTERM');
    await new Promise(resolve => setTimeout(resolve, 20));
    process.kill(process.pid, 'SIGINT');
    await both;
    const handled = [];
    takeOverSignals(signal => handled.push(signal));
    const atTakeover = [...handled];
    const later = new Promise(resolve => process.once('SIGTERM', () => setImmediate(resolve)));
    process.kill(process.pid, 'SIGTERM');
    await later;
    let again = null;
    try { takeOverSignals(() => {}); } catch (error) { again = error.message; }
    clearInterval(keepAlive);
    process.stdout.write(JSON.stringify({ atTakeover, handled, again }));
  `;
  const result = spawnSync(process.execPath, ['--input-type=module', '-e', script], { encoding: 'utf8', timeout: 10_000 });
  assert.equal(result.status, 0, `the signals did not end the process: ${result.stderr}`);
  assert.deepEqual(JSON.parse(result.stdout), {
    atTakeover: ['SIGTERM', 'SIGINT'],
    handled: ['SIGTERM', 'SIGINT', 'SIGTERM'],
    again: 'the signals were already taken over',
  });
});

// ---- server.mjs

/**
 * Starts server.mjs without waiting for anything.
 *
 * @param {Record<string, string>} env
 * @param {string[]} nodeArguments
 */
const spawnServer = (env, nodeArguments = []) => {
  const child = spawn(process.execPath, [...nodeArguments, SERVER_PATH], {
    env: { PATH: process.env.PATH, PORT: '0', RENDER_PEER_PORT: '0', RENDER_ROLE: 'session', RENDER_TEST_FAKE_SESSIONS: '1', ...env },
    stdio: ['ignore', 'pipe', 'pipe'],
  });
  const logs = [];
  let buffered = '';
  child.stdout.on('data', chunk => {
    buffered += chunk;
    const lines = buffered.split('\n');
    buffered = lines.pop();
    for (const line of lines) {
      try { logs.push(JSON.parse(line)); } catch { logs.push({ message: line }); }
    }
  });
  child.stderr.on('data', chunk => logs.push({ message: String(chunk) }));
  const exited = new Promise(resolve => child.once('exit', (code, signalCode) => resolve({ code, signalCode, at: Date.now() })));
  return { child, logs, exited };
};

const endWithin = (exited, milliseconds) => Promise.race([exited, sleep(milliseconds).then(() => 'still running')]);
const logged = (server, message) => server.logs.find(entry => entry.message === message) ?? null;

for (const [mode, env] of [['single pod', {}], ['peer mode', PEERED]]) {
  test(`server, ${mode}: a signal while the modules load is handled after the takeover — exit 0 at once, no listener opens`, async () => {
    const server = spawnServer(env, ['--import', SIGNAL_BEFORE_TAKEOVER_PATH]);
    try {
      const outcome = await endWithin(server.exited, 5000);
      assert.notEqual(outcome, 'still running', 'the early signal was lost');
      assert.deepEqual([outcome.code, outcome.signalCode], [0, null], JSON.stringify(server.logs));
      const shutdown = logged(server, 'shutting down');
      assert.equal(shutdown?.signal, 'SIGTERM');
      assert.equal(shutdown?.starting, true);
      if (mode === 'peer mode') assert.equal(shutdown?.drain, 'empty', 'the drain finds nothing and ends at once');
      assert.equal(logged(server, 'listening'), null, 'no listener opened after the signal');
    } finally {
      if (server.child.exitCode === null && server.child.signalCode === null) server.child.kill('SIGKILL');
    }
  });

  test(`server, ${mode}: a signal while Chrome starts — never ready, a create is refused, exit 0 within 2 s`, async () => {
    const server = spawnServer({ ...env, RENDER_TEST_FAKE_CHROME_START_MS: '20000' });
    try {
      const listening = await waitFor(() => logged(server, 'listening'), { what: 'the listening line' });
      const url = `http://127.0.0.1:${listening.port}`;
      if (mode === 'peer mode') await waitFor(() => logged(server, 'first peer round'), { what: 'the first peer round' });
      const health = await fetch(`${url}/healthz`);
      assert.equal(health.status, 503, 'not ready while Chrome starts');
      assert.equal((await health.json()).status, 'starting');
      const create = await fetch(`${url}/browser/session/open`, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: '{}' });
      assert.equal(create.status, 503, 'no session before Chrome runs');
      await create.text();

      const signalledAt = Date.now();
      server.child.kill('SIGTERM');
      const outcome = await endWithin(server.exited, 2000);
      assert.notEqual(outcome, 'still running', 'the server waited for its start or for the grace period');
      assert.deepEqual([outcome.code, outcome.signalCode], [0, null], JSON.stringify(server.logs));
      assert.ok(outcome.at - signalledAt < 2000);
      const shutdown = logged(server, 'shutting down');
      assert.equal(shutdown?.starting, true);
      if (mode === 'peer mode') assert.equal(shutdown?.drain, 'empty');
      assert.equal(logged(server, 'test sessions without Chrome (RENDER_TEST_FAKE_SESSIONS)'), null, 'the start was not finished after the signal');
      assert.equal(logged(server, 'startup failed'), null);
      await assert.rejects(fetch(`${url}/healthz`), 'nothing listens any more');
    } finally {
      if (server.child.exitCode === null && server.child.signalCode === null) server.child.kill('SIGKILL');
    }
  });
}
