// Sessions over several pods without a browser: the session key, the route decision, forwarding against local HTTP
// servers, the peer table, placement, and the real server.mjs as a child process with stand-in sessions
// (RENDER_TEST_FAKE_SESSIONS=1). Only localhost, ports picked by the system, no DNS beyond `localhost`. `npm test`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import http from 'node:http';
import net from 'node:net';
import { spawn } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { createIncarnation, createSessionKey, incarnationOf, parseSessionKey, SESSION_KEY_PATTERN } from '../lib/peer/session-key.mjs';
import { decideRoute, placeOnPeers, rankCandidates } from '../lib/peer/router.mjs';
import { callerGoneSignal, CLOSING_HEADER, isAnswerOfAClosingPod, relayResponse, sendToPeer } from '../lib/peer/forward.mjs';
import { createPeers, ENDED_DRAINING_ROUNDS, fetchPeerState, normalizeAddress } from '../lib/peer/peers.mjs';
import { sessionLimitsFromEnv } from '../lib/session/manager.mjs';

const SERVER_PATH = fileURLToPath(new URL('../server.mjs', import.meta.url));
const sleep = milliseconds => new Promise(resolve => setTimeout(resolve, milliseconds));
const OWN = 'aaaaaaaaaaaaaaaa';
const OTHER = 'bbbbbbbbbbbbbbbb';
const THIRD = 'cccccccccccccccc';
const silentLog = () => {};

/** @returns {Promise<{server: http.Server, port: number}>} */
const listenLocal = handler => new Promise(resolve => {
  const server = http.createServer(handler);
  server.listen(0, '127.0.0.1', () => resolve({ server, port: server.address().port }));
});
const closeServer = server => new Promise(resolve => { server.closeAllConnections?.(); server.close(() => resolve()); });
/** A port nobody listens on (taken by the system, then released). */
const freePort = async () => {
  const { server, port } = await listenLocal(() => {});
  await closeServer(server);
  return port;
};
const waitFor = async (check, { timeoutMs = 10_000, everyMs = 50, what = 'condition' } = {}) => {
  const deadline = Date.now() + timeoutMs;
  for (;;) {
    const value = await check();
    if (value) return value;
    if (Date.now() > deadline) throw new Error(`timed out waiting for ${what}`);
    await sleep(everyMs);
  }
};

// ---- session key

test('session key: <incarnation>.<secret>, parsed without trusting the caller', () => {
  const incarnation = createIncarnation();
  assert.match(incarnation, /^[0-9a-f]{16}$/);
  assert.notEqual(createIncarnation(), incarnation);
  const key = createSessionKey(incarnation);
  assert.match(key, SESSION_KEY_PATTERN);
  assert.equal(key.length, 49);
  assert.equal(incarnationOf(key), incarnation);
  assert.notEqual(createSessionKey(incarnation), key);
  assert.deepEqual(parseSessionKey({}), { sessionKey: null, incarnation: null });
  assert.deepEqual(parseSessionKey({ sessionKey: '' }), { sessionKey: null, incarnation: null });
  assert.deepEqual(parseSessionKey({ sessionKey: key }), { sessionKey: key, incarnation });
  // the old form, upper case and a key too short are just unknown keys (SESSION_GONE), not malformed requests
  for (const value of ['a'.repeat(32), key.toUpperCase(), `${incarnation}.abc`, `${incarnation}-${'a'.repeat(32)}`, 'x'.repeat(64)]) {
    assert.deepEqual(parseSessionKey({ sessionKey: value }), { sessionKey: value, incarnation: null }, value);
  }
  for (const body of [{ sessionKey: 'x'.repeat(65) }, { sessionKey: 42 }, { sessionKey: ['a'] }, [], null]) {
    assert.throws(() => parseSessionKey(body), error => error.statusCode === 400, JSON.stringify(body));
  }
});

// ---- route decision

test('decideRoute: every row of the table', () => {
  const base = { sessionKey: `${OTHER}.${'1'.repeat(32)}`, incarnation: OTHER, ownIncarnation: OWN, peerMode: true, peerKnown: false, rediscovered: false, hasLocalRoom: true, draining: false };
  assert.deepEqual(decideRoute({ ...base, action: 'snapshot', incarnation: null }), { route: 'gone', cause: 'unknown' });
  assert.deepEqual(decideRoute({ ...base, action: 'act', incarnation: OWN }), { route: 'local' });
  assert.deepEqual(decideRoute({ ...base, action: 'act', peerKnown: true }), { route: 'forward' });
  assert.deepEqual(decideRoute({ ...base, action: 'navigate', peerKnown: true }), { route: 'forward' }, 'navigate with a key is bound');
  assert.deepEqual(decideRoute({ ...base, action: 'act' }), { route: 'rediscover' });
  assert.deepEqual(decideRoute({ ...base, action: 'act', rediscovered: true }), { route: 'gone', cause: 'podGone' });
  assert.deepEqual(decideRoute({ ...base, action: 'act', peerMode: false }), { route: 'gone', cause: 'podGone' });
  const create = { ...base, sessionKey: null, incarnation: null };
  for (const action of ['open', 'navigate']) {
    assert.deepEqual(decideRoute({ ...create, action }), { route: 'local' });
    assert.deepEqual(decideRoute({ ...create, action, hasLocalRoom: false }), { route: 'place' });
    assert.deepEqual(decideRoute({ ...create, action, draining: true }), { route: 'place' });
    assert.deepEqual(decideRoute({ ...create, action, hasLocalRoom: false, peerMode: false }), { route: 'local' }, 'the manager answers 429 as before');
  }
  assert.deepEqual(decideRoute({ ...create, action: 'snapshot' }), { route: 'local' }, 'a missing key is the local 400');
});

// ---- placement

test('placement: ready, not draining, room left; most room first, ties random; each candidate once, 429 and 503 move on', async () => {
  const entry = (incarnation, state) => ({ incarnation, address: `10.0.0.${incarnation.charCodeAt(0)}`, state });
  const entries = [
    entry('1111111111111111', { ready: true, draining: false, open: { prod: 1 }, cap: { prod: 4 } }),
    entry('2222222222222222', { ready: true, draining: false, open: { prod: 3 }, cap: { prod: 4 } }),
    entry('3333333333333333', { ready: true, draining: true, open: { prod: 0 }, cap: { prod: 4 } }),
    entry('4444444444444444', { ready: false, draining: false, open: {}, cap: { prod: 4 } }),
    entry('5555555555555555', { ready: true, draining: false, open: { prod: 4 }, cap: { prod: 4 } }),
    entry('6666666666666666', { ready: true, draining: false, open: {}, cap: { dev: 4 } }),
    entry('7777777777777777', null),
    entry('8888888888888888', { ready: true, draining: false, open: { prod: 1 }, cap: { prod: 4 } }),
  ];
  const ranked = rankCandidates(entries, 'prod', () => 0.5);
  assert.deepEqual(ranked.map(candidate => candidate.incarnation), ['1111111111111111', '8888888888888888', '2222222222222222']);
  assert.deepEqual(ranked.map(candidate => candidate.free), [3, 3, 1]);
  const ties = new Set();
  for (let round = 0; round < 40; round++) ties.add(rankCandidates(entries, 'prod')[0].incarnation);
  assert.deepEqual([...ties].sort(), ['1111111111111111', '8888888888888888'], 'equal room in random order');

  let rounds = 0;
  const place = (tryCandidate, signal = new AbortController().signal) =>
    placeOnPeers({ round: async () => { rounds++; }, entries: () => entries, callerClass: 'prod', signal, tryCandidate, random: () => 0.5 });
  const tried = [];
  const answers = { '1111111111111111': 'next', '8888888888888888': 'placed', '2222222222222222': 'placed' };
  const placed = await place(async candidate => { tried.push(candidate.incarnation); return answers[candidate.incarnation]; });
  assert.deepEqual([placed.result, placed.placed.incarnation, placed.candidates], ['placed', '8888888888888888', 3]);
  assert.deepEqual(tried, ['1111111111111111', '8888888888888888']);
  const allFull = [];
  assert.deepEqual(await place(async candidate => { allFull.push(candidate.incarnation); return 'next'; }), { result: 'full', placed: null, candidates: 3 });
  assert.equal(allFull.length, 3, 'one round, each candidate once');
  assert.equal(rounds, 2, 'one fresh round per placement');
  const silent = await place(async () => 'timeout');
  assert.deepEqual([silent.result, silent.placed], ['timeout', null], 'a 504 is not counted as placed');
});

test('placement: a caller that hung up during the round gets no create on any pod', async () => {
  const controller = new AbortController();
  let tries = 0;
  const outcome = await placeOnPeers({
    round: async () => { controller.abort(); },
    entries: () => [{ incarnation: OTHER, address: '10.0.0.2', state: { ready: true, draining: false, open: {}, cap: { prod: 2 } } }],
    callerClass: 'prod',
    signal: controller.signal,
    tryCandidate: async () => { tries++; return 'placed'; },
  });
  assert.deepEqual(outcome, { result: 'aborted', placed: null, candidates: 0 });
  assert.equal(tries, 0);
});

// ---- forwarding

/**
 * A stand-in for the public port: forwards every request to the target the way server.mjs does.
 *
 * @param {{port: number}} target
 */
const startRelay = async (target, options = {}) => {
  const results = [];
  const relay = await listenLocal(async (request, response) => {
    const chunks = [];
    for await (const chunk of request) chunks.push(chunk);
    const signal = callerGoneSignal(response);
    const outcome = await sendToPeer({ address: '127.0.0.1', port: target.port, path: request.url, headers: { 'Content-Type': 'application/json', ...(request.headers['x-render-token'] ? { 'X-Render-Token': request.headers['x-render-token'] } : {}) }, body: Buffer.concat(chunks), signal, ...options });
    if (outcome.kind !== 'response') {
      results.push(outcome.kind);
      if (outcome.kind === 'aborted') return;
      const status = { unreachable: 200, timeout: 504, broken: 502 }[outcome.kind];
      response.writeHead(status, { 'Content-Type': 'application/json' });
      return void response.end(JSON.stringify({ kind: outcome.kind }));
    }
    results.push(await relayResponse(outcome.upstream, outcome.request, response));
  });
  return { ...relay, results };
};

test('forward: a 20 MB answer streams through unbuffered; status, Content-Type and Retry-After stay, other headers do not', async () => {
  const total = 20 * 1024 * 1024;
  let releaseRest;
  const restReleased = new Promise(resolve => { releaseRest = resolve; });
  let receivedHeaders = null;
  const owner = await listenLocal(async (request, response) => {
    receivedHeaders = request.headers;
    for await (const chunk of request) void chunk;
    if (request.url === '/busy') {
      response.writeHead(429, { 'Content-Type': 'application/json', 'Retry-After': '60', 'X-Internal': 'secret' });
      return void response.end('{"status":429}');
    }
    response.writeHead(200, { 'Content-Type': 'application/octet-stream', 'Content-Length': String(total), 'X-Internal': 'secret' });
    response.write(Buffer.alloc(1024 * 1024, 7));
    await restReleased;
    for (let sent = 1024 * 1024; sent < total; sent += 1024 * 1024) {
      if (!response.write(Buffer.alloc(1024 * 1024, 7))) await new Promise(resolve => response.once('drain', resolve));
    }
    response.end();
  });
  const relay = await startRelay(owner);
  try {
    const answer = await new Promise(resolve => http.request({ host: '127.0.0.1', port: relay.port, path: '/big', method: 'POST', headers: { 'X-Render-Token': 't1', Host: 'evil.example', 'X-Forwarded-For': '1.2.3.4' } }, resolve).end('{}'));
    assert.equal(answer.statusCode, 200);
    assert.equal(answer.headers['content-length'], String(total));
    assert.equal(answer.headers['x-internal'], undefined);
    let received = 0;
    let firstChunkBeforeRest = false;
    await new Promise((resolve, reject) => {
      answer.on('data', chunk => {
        if (received === 0) { firstChunkBeforeRest = true; releaseRest(); }
        received += chunk.length;
      });
      answer.on('end', resolve);
      answer.on('error', reject);
    });
    assert.ok(firstChunkBeforeRest, 'the first megabyte arrived while the owner still held the rest');
    assert.equal(received, total);
    assert.equal(receivedHeaders['x-render-token'], 't1');
    assert.equal(receivedHeaders['x-forwarded-for'], undefined, 'no gateway header of the caller');
    assert.notEqual(receivedHeaders.host, 'evil.example', 'the caller\'s Host never reaches the owner');

    const busy = await fetch(`http://127.0.0.1:${relay.port}/busy`, { method: 'POST', body: '{}' });
    assert.equal(busy.status, 429);
    assert.equal(busy.headers.get('retry-after'), '60');
    assert.equal(busy.headers.get('content-type'), 'application/json');
    assert.equal(busy.headers.get('x-internal'), null);
    await busy.text();
  } finally {
    await closeServer(relay.server);
    await closeServer(owner.server);
  }
});

test('forward: a caller that goes away ends the upstream request, before and after the answer headers', async () => {
  const upstreamClosed = [];
  const owner = await listenLocal(async (request, response) => {
    for await (const chunk of request) void chunk;
    response.on('close', () => upstreamClosed.push(request.url));
    if (request.url === '/streaming') {
      response.writeHead(200, { 'Content-Type': 'application/octet-stream' });
      response.write('first');
    }
    // otherwise silent: the caller leaves while the owner works
  });
  const relay = await startRelay(owner);
  try {
    for (const path of ['/silent', '/streaming']) {
      const controller = new AbortController();
      const pending = fetch(`http://127.0.0.1:${relay.port}${path}`, { method: 'POST', body: '{}', signal: controller.signal })
        .then(response => response.body.getReader().read());
      await sleep(150);
      controller.abort();
      await pending.catch(() => {});
      await waitFor(() => upstreamClosed.includes(path), { timeoutMs: 3000, what: `the upstream of ${path} to close` });
    }
    assert.deepEqual(relay.results.sort(), ['aborted', 'aborted']);
  } finally {
    await closeServer(relay.server);
    await closeServer(owner.server);
  }
});

test('forward: a closed port is podGone within 5 s (one retry); accepting and staying silent is a timeout; a break before the headers is broken; a break mid-body cuts the answer', async () => {
  const closedPort = await freePort();
  const started = Date.now();
  const gone = await sendToPeer({ address: '127.0.0.1', port: closedPort, path: '/browser/session/act', headers: {}, body: Buffer.from('{}') });
  assert.equal(gone.kind, 'unreachable');
  assert.equal(gone.code, 'ECONNREFUSED');
  assert.ok(Date.now() - started < 5000);

  const sockets = new Set();
  const owner = await listenLocal(async (request, response) => {
    for await (const chunk of request) void chunk;
    if (request.url === '/break-before') return void request.socket.destroy();
    if (request.url === '/break-mid') {
      response.writeHead(200, { 'Content-Type': 'application/octet-stream', 'Content-Length': '100000' });
      response.write(Buffer.alloc(1000));
      setTimeout(() => request.socket.destroy(), 50);
    }
    // /silent: never answers
  });
  owner.server.on('connection', socket => sockets.add(socket));
  const target = { address: '127.0.0.1', port: owner.port, headers: {}, body: Buffer.from('{}') };
  try {
    assert.deepEqual(await sendToPeer({ ...target, path: '/silent', idleTimeoutMs: 200 }), { kind: 'timeout' });
    assert.equal((await sendToPeer({ ...target, path: '/break-before' })).kind, 'broken');
    const relay = await startRelay(owner);
    try {
      const answer = await fetch(`http://127.0.0.1:${relay.port}/break-mid`, { method: 'POST', body: '{}' });
      assert.equal(answer.status, 200);
      await assert.rejects(answer.arrayBuffer());
      await waitFor(() => relay.results.length === 1, { what: 'the relay result' });
      assert.deepEqual(relay.results, ['brokenBody']);
      const timeoutRelay = await startRelay(owner, { idleTimeoutMs: 200 });
      try {
        const silent = await fetch(`http://127.0.0.1:${timeoutRelay.port}/silent`, { method: 'POST', body: '{}' });
        assert.equal(silent.status, 504);
        await silent.text();
      } finally {
        await closeServer(timeoutRelay.server);
      }
    } finally {
      await closeServer(relay.server);
    }
  } finally {
    for (const socket of sockets) socket.destroy();
    await closeServer(owner.server);
  }
});

// ---- peer table

/** A peer table whose DNS and /peer/state answers the test sets. */
const buildPeers = ({ dnsAnswer = [], states = {}, own = ['10.0.0.1'], clock = { now: 0 }, ...setup } = {}) => {
  const asked = [];
  let lookups = 0;
  const peers = createPeers({
    serviceName: 'renderer-peers',
    port: 8081,
    incarnation: OWN,
    log: silentLog,
    lookup: async () => { lookups++; return typeof dnsAnswer === 'function' ? dnsAnswer() : dnsAnswer; },
    ownAddresses: () => new Set(own),
    fetchState: async address => {
      asked.push(address);
      const answer = typeof states[address] === 'function' ? await states[address]() : states[address];
      return answer ?? { ok: false, kind: 'connect', code: 'ECONNREFUSED' };
    },
    now: () => clock.now,
    ...setup,
  });
  return { peers, asked, lookups: () => lookups, clock };
};
const stateOf = (incarnation, extra = {}) => ({ ok: true, state: { incarnation, ready: true, draining: false, open: {}, cap: { prod: 2 }, peers: [], ...extra } });

test('peer table: a round enters what each address names, never itself; a connect error or another incarnation drops the entry, a timeout does not', async () => {
  const states = { '10.0.0.2': stateOf(OTHER), '10.0.0.3': stateOf(OWN), '10.0.0.4': { ok: false, kind: 'invalid', code: 'INVALID_STATE' } };
  const { peers, asked } = buildPeers({ dnsAnswer: ['10.0.0.1', '10.0.0.2', '10.0.0.3', '10.0.0.4'], states });
  await peers.round();
  assert.deepEqual(asked.sort(), ['10.0.0.2', '10.0.0.3', '10.0.0.4'], 'the own address is not asked');
  assert.deepEqual(peers.told(), [{ incarnation: OTHER, address: '10.0.0.2' }]);
  assert.equal(peers.find(OTHER).state.cap.prod, 2);
  assert.deepEqual({ seen: peers.stats().seen, reachable: peers.stats().reachable }, { seen: 3, reachable: 1 });

  states['10.0.0.2'] = { ok: false, kind: 'timeout', code: 'ETIMEDOUT' };
  await peers.round();
  assert.ok(peers.find(OTHER), 'a slow peer stays');
  states['10.0.0.2'] = stateOf(THIRD);
  await peers.round();
  assert.equal(peers.find(OTHER), null, 'the address now names another incarnation');
  assert.equal(peers.find(THIRD).address, '10.0.0.2');
  states['10.0.0.2'] = { ok: false, kind: 'connect', code: 'EHOSTUNREACH' };
  await peers.round();
  assert.equal(peers.find(THIRD), null);
});

test('peer table: a draining or closing peer is named draining, never unreachable; once it stops answering it counts as ended, not unreachable', async () => {
  const states = {
    '10.0.0.2': stateOf(OTHER),
    '10.0.0.3': stateOf(THIRD, { draining: true }),
    '10.0.0.4': { ok: false, kind: 'timeout', code: 'ETIMEDOUT' },
  };
  const { peers } = buildPeers({ dnsAnswer: ['10.0.0.2', '10.0.0.3', '10.0.0.4'], states });
  await peers.round();
  let stats = peers.stats();
  assert.deepEqual({ seen: stats.seen, reachable: stats.reachable }, { seen: 3, reachable: 2 });
  assert.deepEqual(stats.drainingPeers, [{ incarnation: THIRD, address: '10.0.0.3', ended: false }]);
  assert.deepEqual(stats.unreachablePeers, [{ incarnation: null, address: '10.0.0.4', code: 'ETIMEDOUT' }]);

  // the draining pod ended (nobody listens), the slow one is gone too, the known one stopped answering in time
  states['10.0.0.3'] = { ok: false, kind: 'connect', code: 'ECONNREFUSED' };
  states['10.0.0.2'] = { ok: false, kind: 'timeout', code: 'ETIMEDOUT' };
  delete states['10.0.0.4'];
  await peers.round();
  stats = peers.stats();
  assert.deepEqual(stats.drainingPeers, [{ incarnation: THIRD, address: '10.0.0.3', ended: true }]);
  assert.deepEqual(stats.unreachablePeers.sort((left, right) => left.address.localeCompare(right.address)), [
    { incarnation: OTHER, address: '10.0.0.2', code: 'ETIMEDOUT' },
    { incarnation: null, address: '10.0.0.4', code: 'ECONNREFUSED' },
  ], 'a peer that never said draining stays unreachable, named by its incarnation when known');

  // a pod in its shutdown phase says closing; the address leaves the service: the memory of it goes too
  states['10.0.0.2'] = stateOf(OTHER, { closing: true, ready: false });
  await peers.round();
  assert.deepEqual(peers.stats().drainingPeers.find(peer => peer.address === '10.0.0.2'), { incarnation: OTHER, address: '10.0.0.2', ended: false });
  peers.drop(OTHER, 'test');
  const { peers: fresh } = buildPeers({ dnsAnswer: ['10.0.0.3'], states });
  await fresh.round();
  assert.deepEqual(fresh.stats().unreachablePeers, [{ incarnation: null, address: '10.0.0.3', code: 'ECONNREFUSED' }], 'a table that never saw it draining cannot tell: unreachable');
});

test('peer table: the ended state of a drained address holds only while it refuses connections, for at most a few rounds; a new pod there that fails otherwise is unreachable', async () => {
  const states = { '10.0.0.3': stateOf(THIRD, { draining: true }) };
  const { peers } = buildPeers({ dnsAnswer: ['10.0.0.3'], states });
  await peers.round();
  states['10.0.0.3'] = { ok: false, kind: 'connect', code: 'ECONNREFUSED' };
  for (let round = 0; round < ENDED_DRAINING_ROUNDS; round++) {
    await peers.round();
    assert.deepEqual([peers.stats().drainingPeers.length, peers.stats().unreachablePeers.length], [1, 0], `refused round ${round + 1}`);
  }
  await peers.round();
  assert.deepEqual(peers.stats().drainingPeers, []);
  assert.deepEqual(peers.stats().unreachablePeers, [{ incarnation: null, address: '10.0.0.3', code: 'ECONNREFUSED' }], 'after the last ended round');

  // a new pod on the reused address that refuses the peer token
  states['10.0.0.3'] = stateOf(THIRD, { draining: true });
  await peers.round();
  states['10.0.0.3'] = { ok: false, kind: 'status', code: 'HTTP_401' };
  await peers.round();
  assert.deepEqual(peers.stats().drainingPeers, []);
  assert.deepEqual(peers.stats().unreachablePeers, [{ incarnation: THIRD, address: '10.0.0.3', code: 'HTTP_401' }]);
  states['10.0.0.3'] = { ok: false, kind: 'connect', code: 'ECONNREFUSED' };
  await peers.round();
  assert.equal(peers.stats().unreachablePeers.length, 1, 'forgotten: a later refusal is no ended drain either');
});

test('forward: the podGone answer of a closing pod is told by its header', () => {
  assert.equal(isAnswerOfAClosingPod({ headers: { [CLOSING_HEADER]: '1' } }), true);
  assert.equal(isAnswerOfAClosingPod({ headers: {} }), false);
  assert.equal(isAnswerOfAClosingPod(null), false);
});

test('peer table: stats() hands out copies', async () => {
  const { peers } = buildPeers({ dnsAnswer: ['10.0.0.3'], states: { '10.0.0.3': stateOf(THIRD, { draining: true }) } });
  await peers.round();
  peers.stats().drainingPeers.length = 0;
  assert.equal(peers.stats().drainingPeers.length, 1);
});

test('peer table: self-registration enters the socket address, never over a live entry, never the own incarnation', async () => {
  const { peers } = buildPeers();
  assert.equal(peers.register(OTHER, '::ffff:10.0.0.7'), true);
  assert.equal(peers.find(OTHER).address, '10.0.0.7');
  assert.equal(peers.register(OTHER, '10.0.0.66'), false, 'a live entry is never replaced by a registration');
  assert.equal(peers.find(OTHER).address, '10.0.0.7');
  assert.equal(peers.register(OWN, '10.0.0.8'), false);
  for (const header of [undefined, '', 'BBBBBBBBBBBBBBBB', 'b'.repeat(17), ['bbbbbbbbbbbbbbbb']]) assert.equal(peers.register(header, '10.0.0.9'), false, String(header));
  assert.equal(normalizeAddress('::ffff:10.1.2.3'), '10.1.2.3');
  assert.equal(normalizeAddress('fd00::5'), 'fd00::5');
});

test('peer table: told peers are asked by this pod itself and entered only when the address names that incarnation', async () => {
  const states = {
    '10.0.0.2': stateOf(OTHER, { peers: [{ incarnation: THIRD, address: '10.0.0.3' }, { incarnation: 'dddddddddddddddd', address: '10.0.0.4' }, { incarnation: 'eeeeeeeeeeeeeeee', address: 'x'.repeat(100) }] }),
    '10.0.0.3': stateOf(THIRD),
    '10.0.0.4': stateOf('ffffffffffffffff'),
  };
  const { peers, asked } = buildPeers({ dnsAnswer: ['10.0.0.2'], states });
  await peers.round();
  assert.deepEqual(asked.sort(), ['10.0.0.2', '10.0.0.3', '10.0.0.4']);
  assert.deepEqual(peers.told().map(entry => entry.incarnation).sort(), [OTHER, THIRD]);
  assert.equal(peers.find('dddddddddddddddd'), null, 'a told pair the address denies is not entered');
  assert.equal(peers.find('ffffffffffffffff'), null);
});

test('peer table: concurrent misses share one rediscovery, at most one per second (a miss within the gap waits for its end); then unknown', async () => {
  let releaseLookup;
  const lookupGate = new Promise(resolve => { releaseLookup = resolve; });
  const clock = { now: 10_000 };
  const timers = [];
  const states = { '10.0.0.2': stateOf(OTHER) };
  const dns = ['10.0.0.2'];
  const { peers, lookups } = buildPeers({ clock, dnsAnswer: async () => { await lookupGate; return dns; }, states, setTimer: (callback, delayMs) => { timers.push({ callback, delayMs }); } });
  const misses = [peers.resolve(OTHER), peers.resolve(OTHER), peers.resolve(THIRD)];
  releaseLookup();
  const [first, second, third] = await Promise.all(misses);
  assert.equal(lookups(), 1);
  assert.equal(first.address, '10.0.0.2');
  assert.equal(second, first);
  assert.equal(third, null);
  // a pod that started a moment ago: within the gap the miss waits for the gap's end, then a round finds it
  clock.now += 400;
  dns.push('10.0.0.3');
  states['10.0.0.3'] = stateOf(THIRD);
  const waiting = [peers.resolve(THIRD), peers.resolve(THIRD)];
  await sleep(10);
  assert.equal(lookups(), 1, 'no round before the gap ended');
  assert.deepEqual(timers.map(timer => timer.delayMs), [600], 'concurrent misses share one wait for the rest of the gap');
  clock.now += 600;
  timers.shift().callback();
  const [found, foundToo] = await Promise.all(waiting);
  assert.equal(found.address, '10.0.0.3');
  assert.equal(foundToo, found);
  assert.equal(lookups(), 2);
  clock.now += 1500;
  assert.equal(await peers.resolve('dddddddddddddddd'), null);
  assert.equal(lookups(), 3, 'after the gap a miss rounds at once');
  assert.equal(timers.length, 0);
});

test('peer table: a peer that did not answer the latest round keeps its entry but is no candidate; told addresses must be IP addresses', async () => {
  const states = { '10.0.0.2': stateOf(OTHER, { peers: [{ incarnation: THIRD, address: 'evil.example' }, { incarnation: 'dddddddddddddddd', address: '10.0.0.4\nX-Injected: 1' }, { incarnation: 'eeeeeeeeeeeeeeee', address: '::ffff:10.0.0.5' }] }) };
  states['10.0.0.5'] = stateOf('eeeeeeeeeeeeeeee');
  const { peers, asked } = buildPeers({ dnsAnswer: ['10.0.0.2'], states });
  await peers.round();
  assert.deepEqual(asked.sort(), ['10.0.0.2', '10.0.0.5'], 'a host name and an address with a line break are never asked');
  assert.equal(peers.find('eeeeeeeeeeeeeeee').address, '10.0.0.5');
  assert.equal(rankCandidates(peers.entries(), 'prod').length, 2);
  states['10.0.0.2'] = { ok: false, kind: 'timeout', code: 'ETIMEDOUT' };
  await peers.round();
  assert.ok(peers.find(OTHER), 'a slow peer keeps its entry');
  assert.equal(peers.find(OTHER).state, null);
  assert.deepEqual(rankCandidates(peers.entries(), 'prod').map(candidate => candidate.incarnation), ['eeeeeeeeeeeeeeee']);
});

test('peer table: a round that throws is logged and does not stop the next one', async () => {
  const logged = [];
  let calls = 0;
  const peers = createPeers({
    serviceName: 'renderer-peers', port: 8081, incarnation: OWN, log: (level, message) => logged.push(message),
    lookup: async () => ['10.0.0.2'], ownAddresses: () => new Set(),
    fetchState: async () => { calls++; if (calls === 1) throw new Error('boom'); return stateOf(OTHER); },
  });
  await peers.round();
  assert.ok(logged.includes('peer round failed'));
  await peers.round();
  assert.ok(peers.find(OTHER));
});

test('peer table: at most 64 entries', async () => {
  const { peers } = buildPeers();
  for (let index = 0; index < 70; index++) peers.register(index.toString(16).padStart(16, '0'), `10.1.0.${index}`);
  assert.equal(peers.entries().length, 64);
});

test('peer table: the first round ends readiness waiting even when the service does not resolve or hangs; lost peers later change nothing but the counts', async () => {
  const failing = buildPeers({ dnsAnswer: () => { throw Object.assign(new Error('not found'), { code: 'ENOTFOUND' }); } });
  assert.equal(failing.peers.hasRun, false);
  await failing.peers.start();
  failing.peers.stop();
  assert.equal(failing.peers.hasRun, true);
  assert.deepEqual({ seen: failing.peers.stats().seen, reachable: failing.peers.stats().reachable }, { seen: 0, reachable: 0 });

  const hanging = buildPeers({ dnsAnswer: () => new Promise(() => {}), lookupTimeoutMs: 5000, firstRoundLimitMs: 50 });
  const started = Date.now();
  await hanging.peers.start();
  hanging.peers.stop();
  assert.equal(hanging.peers.hasRun, true);
  assert.ok(Date.now() - started < 1000);

  const states = { '10.0.0.2': stateOf(OTHER) };
  const later = buildPeers({ dnsAnswer: ['10.0.0.2'], states });
  await later.peers.start();
  later.peers.stop();
  assert.equal(later.peers.stats().reachable, 1);
  states['10.0.0.2'] = { ok: false, kind: 'connect', code: 'ECONNREFUSED' };
  await later.peers.round();
  assert.equal(later.peers.hasRun, true);
  assert.deepEqual({ seen: later.peers.stats().seen, reachable: later.peers.stats().reachable }, { seen: 1, reachable: 0 });
});

test('peer state request: names the own incarnation and the peer token; refused, silent and closed peers are told apart', async () => {
  let seen = null;
  const peer = await listenLocal((request, response) => {
    seen = request.headers;
    if (request.headers['x-render-peer-token'] !== 'right') {
      response.writeHead(401);
      return void response.end();
    }
    if (request.url !== '/peer/state') return;
    response.writeHead(200, { 'Content-Type': 'application/json' });
    response.end(JSON.stringify({ incarnation: OTHER, ready: true, draining: false, open: {}, cap: {}, peers: [] }));
  });
  try {
    const answer = await fetchPeerState({ address: '127.0.0.1', port: peer.port, incarnation: OWN, peerToken: 'right' });
    assert.equal(answer.ok, true);
    assert.equal(answer.state.incarnation, OTHER);
    assert.equal(seen['x-render-peer'], OWN);
    assert.deepEqual(await fetchPeerState({ address: '127.0.0.1', port: peer.port, incarnation: OWN, peerToken: 'wrong' }), { ok: false, kind: 'status', code: 'HTTP_401' });
    assert.deepEqual(await fetchPeerState({ address: '127.0.0.1', port: peer.port, incarnation: OWN, peerToken: '' }), { ok: false, kind: 'status', code: 'HTTP_401' });
    assert.equal(seen['x-render-peer-token'], undefined, 'no token header without a token');
  } finally {
    await closeServer(peer.server);
  }
  assert.equal((await fetchPeerState({ address: '127.0.0.1', port: await freePort(), incarnation: OWN, peerToken: '' })).kind, 'connect');
});

test('peer state request: ends when the connection breaks mid-body or the body never comes, so the next round runs', async () => {
  const peer = await listenLocal((request, response) => {
    response.writeHead(200, { 'Content-Type': 'application/json', 'Content-Length': '200' });
    response.write('{"incarnation":"bbbb');
    if (request.url === '/peer/state' && request.headers['x-render-peer'] === OWN) setTimeout(() => request.socket.destroy(), 20);
    // otherwise: headers and half a body, then silence
  });
  try {
    assert.deepEqual(await fetchPeerState({ address: '127.0.0.1', port: peer.port, incarnation: OWN, peerToken: '' }), { ok: false, kind: 'status', code: 'EABORTED' });
    const started = Date.now();
    assert.deepEqual(await fetchPeerState({ address: '127.0.0.1', port: peer.port, incarnation: OTHER, peerToken: '', timeoutMs: 150 }), { ok: false, kind: 'timeout', code: 'ETIMEDOUT' });
    assert.ok(Date.now() - started < 1000);
    // a table on the real request: both rounds end
    const peers = createPeers({ serviceName: 'renderer-peers', port: peer.port, incarnation: OWN, log: silentLog, lookup: async () => ['127.0.0.1'], ownAddresses: () => new Set() });
    await peers.round();
    await peers.round();
    assert.deepEqual({ seen: peers.stats().seen, reachable: peers.stats().reachable }, { seen: 1, reachable: 0 });
  } finally {
    await closeServer(peer.server);
  }
});

// ---- session times

test('session times from the environment: defaults, limits, a start error instead of a silent correction', () => {
  const defaults = sessionLimitsFromEnv({});
  assert.deepEqual([defaults.idleMs, defaults.idleWithConsentMs, defaults.maxAgeMs], [300_000, 900_000, 1_800_000]);
  const short = sessionLimitsFromEnv({ RENDER_SESSION_IDLE_SECONDS: '30', RENDER_SESSION_MAX_SECONDS: '30' });
  assert.deepEqual([short.idleMs, short.idleWithConsentMs, short.maxAgeMs], [30_000, 900_000, 30_000]);
  const long = sessionLimitsFromEnv({ RENDER_SESSION_IDLE_SECONDS: '1200', RENDER_SESSION_MAX_SECONDS: '3600' });
  assert.equal(long.idleWithConsentMs, 1_200_000, 'the idle time with a pending release is max(idle, 900 s)');
  assert.throws(() => sessionLimitsFromEnv({ RENDER_SESSION_IDLE_SECONDS: '29' }), /at least 30/);
  assert.throws(() => sessionLimitsFromEnv({ RENDER_SESSION_IDLE_SECONDS: '600', RENDER_SESSION_MAX_SECONDS: '599' }), /at least RENDER_SESSION_IDLE_SECONDS/);
  assert.throws(() => sessionLimitsFromEnv({ RENDER_SESSION_MAX_SECONDS: '1.5' }), /whole number/);
  assert.throws(() => sessionLimitsFromEnv({ RENDER_SESSION_IDLE_SECONDS: 'five' }), /whole number/);
});

// ---- the real server.mjs as a child process (stand-in sessions, no Chrome)

/**
 * Starts server.mjs on system-picked ports.
 *
 * @param {Record<string, string>} env
 * @returns {Promise<{child, port: number, peerPort: number, logs: string[], url: string, peerUrl: string, exited: Promise<number|null>}>}
 */
const startServer = async (env = {}, { waitReady = true } = {}) => {
  const child = spawn(process.execPath, [SERVER_PATH], {
    env: { PATH: process.env.PATH, PORT: '0', RENDER_PEER_PORT: '0', RENDER_ROLE: 'session', RENDER_TEST_FAKE_SESSIONS: '1', ...env },
    stdio: ['ignore', 'pipe', 'pipe'],
  });
  const logs = [];
  let buffered = '';
  child.stdout.on('data', chunk => {
    buffered += chunk;
    const lines = buffered.split('\n');
    buffered = lines.pop();
    logs.push(...lines);
  });
  child.stderr.on('data', chunk => logs.push(String(chunk)));
  const exited = new Promise(resolve => child.once('exit', code => resolve(code)));
  const listening = await Promise.race([
    waitFor(() => logs.map(line => { try { return JSON.parse(line); } catch { return null; } }).find(entry => entry?.message === 'listening'), { what: 'the listening line' }),
    exited.then(code => { throw new Error(`server exited with ${code}:\n${logs.join('\n')}`); }),
  ]);
  const server = { child, port: listening.port, peerPort: listening.peerPort, logs, exited, url: `http://127.0.0.1:${listening.port}`, peerUrl: `http://127.0.0.1:${listening.peerPort}` };
  if (waitReady) await waitFor(async () => (await fetch(`${server.url}/healthz`).catch(() => null))?.status === 200, { what: 'healthz 200' });
  return server;
};
const stopServer = async server => {
  if (server.child.exitCode === null && server.child.signalCode === null) server.child.kill('SIGKILL');
  await server.exited;
};
const post = async (base, action, body, headers = {}) => {
  const response = await fetch(`${base}/browser/session/${action}`, { method: 'POST', headers: { 'Content-Type': 'application/json', ...headers }, body: JSON.stringify(body) });
  const text = await response.text();
  let json = null;
  try { json = JSON.parse(text); } catch { /* not JSON */ }
  return { status: response.status, headers: response.headers, json };
};
const getJson = async (url, headers = {}) => {
  const response = await fetch(url, { headers });
  return { status: response.status, json: await response.json() };
};
const assertNoKeyInLogs = (server, keys) => {
  const text = server.logs.join('\n');
  for (const key of keys) assert.ok(!text.includes(key.split('.')[1]), 'a session key reached the log');
};

test('server, one pod without tokens: keys name the pod, healthz and /peer/state, gone causes, 429 when full, metrics', async () => {
  const server = await startServer();
  try {
    const { json: health } = await getJson(`${server.url}/healthz`);
    assert.equal(health.status, 'ok');
    assert.match(health.pod.incarnation, /^[0-9a-f]{16}$/);
    assert.deepEqual(health.caps, { dev: 1 });
    assert.equal(health.draining, false);
    assert.equal(health.peerService, null);
    assert.equal('peers' in health, false, 'no peer counts without peers');
    const incarnation = health.pod.incarnation;

    const opened = await post(server.url, 'navigate', { url: 'https://example.com/' });
    assert.equal(opened.status, 200);
    const key = opened.json.data.sessionKey;
    assert.match(key, SESSION_KEY_PATTERN);
    assert.equal(incarnationOf(key), incarnation);
    assert.equal(opened.json.data.limits.idleSeconds, 300);
    assert.equal((await post(server.url, 'snapshot', { sessionKey: key })).json.data.reason, 'OK');

    const full = await post(server.url, 'open', {});
    assert.equal(full.status, 429);
    assert.equal(full.headers.get('retry-after'), '60');

    const unknown = await post(server.url, 'snapshot', { sessionKey: 'a'.repeat(32) });
    assert.deepEqual([unknown.status, unknown.json.data.reason, unknown.json.data.cause], [200, 'SESSION_GONE', 'unknown']);
    const foreign = await post(server.url, 'act', { sessionKey: `${OTHER}.${'1'.repeat(32)}`, action: 'press', key: 'Enter' });
    assert.deepEqual([foreign.json.data.reason, foreign.json.data.cause], ['SESSION_GONE', 'podGone']);
    assert.match(foreign.json.data.message, /pod that held the session is gone/);
    assert.equal((await post(server.url, 'snapshot', { sessionKey: 'x'.repeat(65) })).status, 400);
    assert.equal((await post(server.url, 'snapshot', { sessionKey: 7 })).status, 400);

    const { json: state } = await getJson(`${server.peerUrl}/peer/state`);
    assert.deepEqual(state, { incarnation, ready: true, draining: false, closing: false, open: { dev: 1 }, cap: { dev: 1 }, peers: [] });

    const metricsPage = await (await fetch(`${server.peerUrl}/metrics`)).text();
    assert.match(metricsPage, /^renderer_sessions_open\{class="dev"\} 1$/m);
    assert.match(metricsPage, /^renderer_sessions_cap\{class="dev"\} 1$/m);
    assert.match(metricsPage, /^renderer_session_refusals_total\{code="429"\} 1$/m);
    assert.match(metricsPage, /^renderer_draining 0$/m);
    for (const series of ['renderer_session_placements_total{result="timeout"} 0', 'renderer_session_forwards_total{result="podGone"} 0', 'renderer_session_refusals_total{code="503"} 0']) {
      assert.ok(metricsPage.split('\n').includes(series), `${series} from the start`);
    }
    assert.doesNotMatch(metricsPage, new RegExp(key.split('.')[1]));
    assert.equal((await fetch(`${server.url}/metrics`)).status, 404, 'metrics only on the peer port');

    const closed = await post(server.url, 'close', { sessionKey: key });
    assert.equal(closed.json.data.reason, 'CLOSED');
    assertNoKeyInLogs(server, [key]);
  } finally {
    await stopServer(server);
  }
});

test('server, peer port: answers only its own sessions (never forwards), refuses creates when full, checks caller and peer token', async () => {
  const server = await startServer({ RENDER_TOKENS_DEV: 'dev-token', RENDER_PEER_TOKEN: 'peer-secret', RENDER_MAX_SESSIONS_DEV: '1' });
  const both = { 'X-Render-Token': 'dev-token', 'X-Render-Peer-Token': 'peer-secret' };
  try {
    assert.equal((await fetch(`${server.peerUrl}/peer/state`)).status, 401);
    assert.equal((await fetch(`${server.peerUrl}/peer/state`, { headers: { 'X-Render-Peer-Token': 'wrong' } })).status, 401);
    const state = await fetch(`${server.peerUrl}/peer/state`, { headers: { 'X-Render-Peer-Token': 'peer-secret' } });
    assert.equal(state.status, 200);
    const { incarnation } = await state.json();
    assert.equal(state.headers.get('x-render-incarnation'), incarnation);
    assert.equal((await fetch(`${server.peerUrl}/metrics`)).status, 200, 'metrics need no peer token');

    assert.equal((await post(server.peerUrl, 'open', {}, { 'X-Render-Token': 'dev-token' })).status, 401, 'no peer token');
    assert.equal((await post(server.peerUrl, 'open', {}, { 'X-Render-Peer-Token': 'peer-secret' })).status, 401, 'no caller token');
    const opened = await post(server.peerUrl, 'open', {}, both);
    assert.equal(opened.status, 200);
    const key = opened.json.data.sessionKey;
    assert.equal(incarnationOf(key), incarnation);
    assert.equal((await post(server.peerUrl, 'snapshot', { sessionKey: key }, both)).json.data.reason, 'OK');
    assert.equal((await post(server.url, 'snapshot', { sessionKey: key }, { 'X-Render-Token': 'dev-token' })).json.data.reason, 'OK', 'the public port reaches it too');
    assert.equal((await post(server.url, 'snapshot', { sessionKey: key })).status, 401);

    const full = await post(server.peerUrl, 'navigate', { url: 'https://example.com/' }, both);
    assert.equal(full.status, 429, 'a create on the peer port is never passed on');
    const foreign = await post(server.peerUrl, 'snapshot', { sessionKey: `${OTHER}.${'2'.repeat(32)}` }, both);
    assert.deepEqual([foreign.status, foreign.json.data.reason, foreign.json.data.cause], [200, 'SESSION_GONE', 'podGone']);
    assert.equal(foreign.headers.get('x-render-incarnation'), incarnation);
    assertNoKeyInLogs(server, [key]);
  } finally {
    await stopServer(server);
  }
});

test('server, /metrics with RENDER_METRICS_TOKEN: only its Bearer, also from loopback; /healthz names no caller class without a token', async () => {
  const server = await startServer({ RENDER_TOKENS_ACME_PROD: 'caller-token', RENDER_METRICS_TOKEN: 'scrape-secret' });
  try {
    assert.equal((await fetch(`${server.peerUrl}/metrics`)).status, 401, 'no token, even from inside the pod');
    assert.equal((await fetch(`${server.peerUrl}/metrics`, { headers: { Authorization: 'Bearer wrong' } })).status, 401);
    assert.equal((await fetch(`${server.peerUrl}/metrics`, { headers: { 'X-Render-Token': 'caller-token' } })).status, 401, 'a caller token is no metrics token');
    const scraped = await fetch(`${server.peerUrl}/metrics`, { headers: { Authorization: 'Bearer scrape-secret' } });
    assert.equal(scraped.status, 200);
    const page = await scraped.text();
    assert.match(page, /^renderer_sessions_cap\{class="acme-prod"\} 3$/m);
    assert.match(page, /^renderer_chrome_sandbox 0$/m);

    const anonymous = await getJson(`${server.url}/healthz`);
    assert.equal(anonymous.status, 200);
    assert.ok(!JSON.stringify(anonymous.json).includes('acme-prod'), JSON.stringify(anonymous.json));
    assert.equal('sessions' in anonymous.json || 'caps' in anonymous.json || 'chromeSandbox' in anonymous.json, false);
    assert.ok(Array.isArray(anonymous.json.features) && anonymous.json.contractVersion, 'what the deploy check reads stays public');
    const wrongToken = await getJson(`${server.url}/healthz`, { 'X-Render-Token': 'wrong' });
    assert.ok(!JSON.stringify(wrongToken.json).includes('acme-prod'));
    const authenticated = await getJson(`${server.url}/healthz`, { 'X-Render-Token': 'caller-token' });
    assert.deepEqual(authenticated.json.caps, { 'acme-prod': 3 });
    assert.equal(authenticated.json.chromeSandbox, false);
    assert.equal(authenticated.json.chromeSandboxState, null, 'no Chrome in this test: no state read, never the setting');
    assert.equal(authenticated.json.chromeSandboxRequired, false);
    assert.equal('chromeSandboxState' in anonymous.json || 'chromeSandboxRequired' in anonymous.json, false);

    const listening = server.logs.map(line => { try { return JSON.parse(line); } catch { return null; } }).find(entry => entry?.message === 'listening');
    assert.equal(listening.chromeSandboxRequired, false);
    assert.equal(listening.metricsToken, 'on');
  } finally {
    await stopServer(server);
  }
});

/**
 * Sends a WebSocket upgrade request and reads what comes back before the connection ends.
 *
 * @param {number} port
 * @returns {Promise<string>} the bytes the server sent ('' when it cut the connection without an answer)
 */
const upgradeAnswer = port => new Promise((resolve, reject) => {
  const socket = net.connect(port, '127.0.0.1');
  let received = '';
  socket.setTimeout(5000, () => { socket.destroy(); reject(new Error('the upgrade was neither answered nor cut')); });
  socket.on('connect', () => socket.write('GET /metrics HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: Upgrade\r\nUpgrade: websocket\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n\r\n'));
  socket.on('data', chunk => { received += chunk; });
  socket.on('error', () => {});
  socket.on('close', () => resolve(received));
});

test('server, both ports cut a WebSocket upgrade (a page in the pod\'s Chrome reaches loopback over a WebSocket unguarded)', async () => {
  const server = await startServer();
  try {
    assert.equal(await upgradeAnswer(server.port), '', 'the public port answers no upgrade');
    assert.equal(await upgradeAnswer(server.peerPort), '', 'the peer port answers no upgrade, not even /metrics from loopback');
    assert.equal((await fetch(`${server.peerUrl}/metrics`)).status, 200, 'a plain request from loopback still reads the metrics without a token');
  } finally {
    await stopServer(server);
  }
});

test('server, RENDER_CHROME_SANDBOX=1 alone is never reported as a sandbox: health and metric follow the processes read', async () => {
  const server = await startServer({ RENDER_CHROME_SANDBOX: '1', RENDER_METRICS_TOKEN: 'scrape-secret' });
  try {
    const page = await (await fetch(`${server.peerUrl}/metrics`, { headers: { Authorization: 'Bearer scrape-secret' } })).text();
    assert.match(page, /^renderer_chrome_sandbox 0$/m, 'no Chrome process read (test stand-in): 0, not the setting');
    const health = await getJson(`${server.url}/healthz`);
    assert.equal(health.json.chromeSandbox, false);
    assert.equal(health.json.chromeSandboxState, null);
    assert.equal(health.json.chromeSandboxRequired, true);
  } finally {
    await stopServer(server);
  }
});

test('server, a bad sandbox or Camoufox switch stops the start with its message', async () => {
  await assert.rejects(startServer({ RENDER_CHROME_SANDBOX: 'true' }), /RENDER_CHROME_SANDBOX must be 1 or 0/);
  await assert.rejects(startServer({ RENDER_ROLE: 'all', RENDER_CAMOUFOX: 'yes' }), /RENDER_CAMOUFOX must be 1 or 0/);
});

test('server, a bad session time stops the start with its message', async () => {
  await assert.rejects(startServer({ RENDER_SESSION_IDLE_SECONDS: '10' }), /RENDER_SESSION_IDLE_SECONDS must be at least 30/);
  await assert.rejects(startServer({ RENDER_PEER_SERVICE: 'localhost', RENDER_PEER_TOKEN: 'peer-secret', RENDER_DRAIN_TIMEOUT_SECONDS: 'soon' }), /RENDER_DRAIN_TIMEOUT_SECONDS must be a whole number/);
  await assert.rejects(startServer({ RENDER_PEER_SERVICE: 'localhost' }), /RENDER_PEER_TOKEN is required with RENDER_PEER_SERVICE/);
  await assert.rejects(startServer({ RENDER_PEER_SERVICE: 'localhost', RENDER_PEER_TOKEN: ' \n' }), /RENDER_PEER_TOKEN is required/);
  const server = await startServer({ RENDER_SESSION_IDLE_SECONDS: '60', RENDER_SESSION_MAX_SECONDS: '120' });
  try {
    const opened = await post(server.url, 'open', {});
    assert.deepEqual([opened.json.data.limits.idleSeconds, opened.json.data.limits.maxSeconds], [60, 120]);
  } finally {
    await stopServer(server);
  }
});

for (const withTokens of [false, true]) {
  test(`server, peer mode ${withTokens ? 'with' : 'without'} caller tokens: ready after the first round, a registered peer is forwarded to and dropped when its address names another pod, a full pod places and refuses`, async () => {
    const tokenEnv = withTokens ? { RENDER_TOKENS_DEV: 'dev-token' } : {};
    const caller = withTokens ? { 'X-Render-Token': 'dev-token' } : {};
    // `localhost` names only this host's own addresses: the first round finds no peer and still ends
    const server = await startServer({ RENDER_PEER_SERVICE: 'localhost', RENDER_PEER_TOKEN: ' peer-secret\n', ...tokenEnv });
    try {
      const { json: health } = await getJson(`${server.url}/healthz`);
      assert.equal(health.peerService, 'localhost');
      assert.equal(health.peers.seen, 0);
      assert.match(health.peers.checkedAt, /^\d{4}-\d\d-\d\dT/);
      assert.deepEqual([health.peers.drainingPeers, health.peers.unreachablePeers], [[], []]);
      const incarnation = health.pod.incarnation;

      // a peer registers itself by asking /peer/state; its socket address is this host
      assert.equal((await fetch(`${server.peerUrl}/peer/state`, { headers: { 'X-Render-Peer': OTHER } })).status, 401, 'no registration without the peer token');
      assert.equal((await fetch(`${server.peerUrl}/metrics`)).status, 200, 'metrics need no peer token');
      const registering = await fetch(`${server.peerUrl}/peer/state`, { headers: { 'X-Render-Peer': OTHER, 'X-Render-Peer-Token': 'peer-secret' } });
      assert.equal(registering.status, 200);
      const { json: state } = await getJson(`${server.peerUrl}/peer/state`, { 'X-Render-Peer-Token': 'peer-secret' });
      assert.deepEqual(state.peers, [{ incarnation: OTHER, address: '127.0.0.1' }]);

      // the entry leads to this pod's own peer port, which never forwards: it answers podGone for the foreign key, and
      // the forwarding side drops the entry because another incarnation answered (with the caller token forwarded)
      const forwarded = await post(server.url, 'snapshot', { sessionKey: `${OTHER}.${'3'.repeat(32)}` }, caller);
      assert.deepEqual([forwarded.status, forwarded.json.data.reason, forwarded.json.data.cause], [200, 'SESSION_GONE', 'podGone']);
      assert.deepEqual((await getJson(`${server.peerUrl}/peer/state`, { 'X-Render-Peer-Token': 'peer-secret' })).json.peers, []);
      const forwardLine = server.logs.map(line => JSON.parse(line)).find(entry => entry.forwardedTo === OTHER);
      assert.equal(forwardLine.forward, 'ok');

      const opened = await post(server.url, 'open', {}, caller);
      assert.equal(incarnationOf(opened.json.data.sessionKey), incarnation);
      const placed = await post(server.url, 'open', {}, caller);
      assert.equal(placed.status, 429);
      assert.equal(placed.json.error, 'all sessions of this caller are open on every pod; close one or retry later');
      assert.equal(placed.headers.get('retry-after'), '60');

      // the lost peer never changes readiness
      assert.equal((await fetch(`${server.url}/healthz`)).status, 200);
      const metricsPage = await (await fetch(`${server.peerUrl}/metrics`)).text();
      assert.match(metricsPage, /^renderer_session_forwards_total\{result="ok"\} 1$/m);
      assert.match(metricsPage, /^renderer_session_placements_total\{result="full"\} 1$/m);
      assertNoKeyInLogs(server, [opened.json.data.sessionKey]);
    } finally {
      await stopServer(server);
    }
  });
}

test('server, pod loss: a forward to an owner killed with kill -9 is podGone within 5 s', async () => {
  const owner = await startServer({ RENDER_TOKENS_DEV: 'dev-token' });
  try {
    const opened = await post(owner.url, 'open', {}, { 'X-Render-Token': 'dev-token' });
    const key = opened.json.data.sessionKey;
    const target = { address: '127.0.0.1', port: owner.peerPort, path: '/browser/session/snapshot', headers: { 'Content-Type': 'application/json', 'X-Render-Token': 'dev-token' }, body: Buffer.from(JSON.stringify({ sessionKey: key })) };
    const alive = await sendToPeer(target);
    assert.equal(alive.kind, 'response');
    assert.equal(alive.upstream.statusCode, 200);
    alive.upstream.resume();
    owner.child.kill('SIGKILL');
    await owner.exited;
    const started = Date.now();
    const lost = await sendToPeer(target);
    assert.equal(lost.kind, 'unreachable');
    assert.ok(Date.now() - started < 5000);
  } finally {
    await stopServer(owner);
  }
});

test('server, drain: SIGTERM keeps serving open sessions, refuses creates on the peer port, stays healthy, exits once the last session closed', async () => {
  const server = await startServer({ RENDER_PEER_SERVICE: 'localhost', RENDER_PEER_TOKEN: 'peer-secret', RENDER_DRAIN_TIMEOUT_SECONDS: '60', RENDER_MAX_SESSIONS_DEV: '2' });
  try {
    const key = (await post(server.url, 'open', {})).json.data.sessionKey;
    server.child.kill('SIGTERM');
    await waitFor(async () => (await getJson(`${server.url}/healthz`)).json.draining === true, { what: 'draining' });
    const health = await fetch(`${server.url}/healthz`);
    assert.equal(health.status, 200, 'a draining pod stays live');
    await health.text();
    assert.equal((await getJson(`${server.peerUrl}/peer/state`, { 'X-Render-Peer-Token': 'peer-secret' })).json.draining, true);
    assert.equal((await post(server.url, 'snapshot', { sessionKey: key })).json.data.reason, 'OK');
    const internalCreate = await post(server.peerUrl, 'open', {}, { 'X-Render-Peer-Token': 'peer-secret' });
    assert.deepEqual([internalCreate.status, internalCreate.json.error], [429, 'this pod is draining']);
    assert.equal((await post(server.url, 'open', {})).status, 429, 'a public create is placed elsewhere (no peer here)');
    assert.match(await (await fetch(`${server.peerUrl}/metrics`)).text(), /^renderer_draining 1$/m);
    assert.equal(server.child.exitCode, null);
    await post(server.url, 'close', { sessionKey: key });
    assert.equal(await server.exited, 0);
    assert.ok(server.logs.some(line => line.includes('"drain":"empty"')));
  } finally {
    await stopServer(server);
  }
});

test('server, shutdown phase: the peer port answers session routes SESSION_GONE (podGone) with the closing header, creates 429, /peer/state closing, until the exit', async () => {
  const server = await startServer({ RENDER_PEER_SERVICE: 'localhost', RENDER_PEER_TOKEN: 'peer-secret', RENDER_DRAIN_TIMEOUT_SECONDS: '600', RENDER_TEST_FAKE_CLOSE_MS: '3000' });
  const peerHeaders = { 'X-Render-Peer-Token': 'peer-secret' };
  try {
    const key = (await post(server.url, 'open', {})).json.data.sessionKey;
    server.child.kill('SIGTERM');
    await waitFor(async () => (await getJson(`${server.url}/healthz`)).json.draining === true, { what: 'draining' });
    server.child.kill('SIGTERM');
    await waitFor(() => server.logs.some(line => line.includes('"shutting down"')), { what: 'the shutdown phase' });

    const state = (await getJson(`${server.peerUrl}/peer/state`, peerHeaders)).json;
    assert.deepEqual([state.closing, state.draining, state.ready], [true, true, false]);
    const response = await fetch(`${server.peerUrl}/browser/session/snapshot`, { method: 'POST', headers: { 'Content-Type': 'application/json', ...peerHeaders }, body: JSON.stringify({ sessionKey: key }) });
    assert.equal(response.status, 200);
    assert.equal(response.headers.get(CLOSING_HEADER), '1');
    const gone = await response.json();
    assert.deepEqual([gone.data.reason, gone.data.cause, gone.data.sessionKey], ['SESSION_GONE', 'podGone', key]);
    const create = await post(server.peerUrl, 'open', {}, peerHeaders);
    assert.deepEqual([create.status, create.json.error], [429, 'this pod is draining']);
    assert.equal((await fetch(`${server.peerUrl}/metrics`)).status, 200);
    assert.equal(await server.exited, 0);
  } finally {
    await stopServer(server);
  }
});

test('server, drain: a second signal closes at once; a single pod closes at the first', async () => {
  const peered = await startServer({ RENDER_PEER_SERVICE: 'localhost', RENDER_PEER_TOKEN: 'peer-secret', RENDER_DRAIN_TIMEOUT_SECONDS: '600' });
  const single = await startServer();
  try {
    await post(peered.url, 'open', {});
    await post(single.url, 'open', {});
    peered.child.kill('SIGTERM');
    await waitFor(async () => (await getJson(`${peered.url}/healthz`)).json.draining === true, { what: 'draining' });
    peered.child.kill('SIGTERM');
    assert.equal(await peered.exited, 0);
    assert.ok(peered.logs.some(line => line.includes('"drain":"forced"')));
    single.child.kill('SIGTERM');
    assert.equal(await single.exited, 0);
  } finally {
    await stopServer(peered);
    await stopServer(single);
  }
});
