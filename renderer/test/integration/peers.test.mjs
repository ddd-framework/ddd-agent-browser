// Integration test of the session renderer over several pods: three containers of the real image in one Docker network
// share the network alias `renderer-peers` (the headless Service of a cluster), each with a cap of one session. A
// session lives in the container that opened it; every container forwards a request for it there, a create goes to a
// container with room, `docker kill` makes the sessions of that container `SESSION_GONE (podGone)`, `docker stop`
// drains (the container keeps serving its session, takes no new one, exits once it is empty).
//
//   docker build -t ddd-agent-browser-renderer:wip-peers .
//   RENDER_IMAGE=ddd-agent-browser-renderer:wip-peers node --test --test-concurrency=1 test/integration/peers.test.mjs
import { test, before, after } from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import crypto from 'node:crypto';
import { startFixtureServer } from './fixtures.mjs';

const IMAGE = process.env.RENDER_IMAGE ?? 'ddd-agent-browser-renderer:wip-peers';
const TOKEN = 'peers-prod-token';
const PEER_TOKEN = 'peers-peer-token';
const ALIAS = 'renderer-peers';
const SESSION_KEY_PATTERN = /^[0-9a-f]{16}\.[0-9a-f]{32}$/;
const PNG_SIGNATURE = '89504e470d0a1a0a';
const NETWORK = `renderer-peers-${crypto.randomBytes(4).toString('hex')}`;

/** @type {{name: string, id: string, endpoint: string, peerEndpoint: string, incarnation: string|null, alive: boolean}[]} */
const pods = [];
let fixtures;
let site;

const docker = (...args) => execFileSync('docker', args, { encoding: 'utf8' }).trim();
const sleep = milliseconds => new Promise(resolve => setTimeout(resolve, milliseconds));

const post = async (endpoint, path, body, headers = { 'X-Render-Token': TOKEN }) => {
  const response = await fetch(endpoint + path, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', ...headers },
    body: JSON.stringify(body),
    signal: AbortSignal.timeout(120_000),
  });
  return { status: response.status, retryAfter: response.headers.get('retry-after'), json: await response.json() };
};
const session = async (pod, action, body) => {
  const { status, json } = await post(pod.endpoint, `/browser/session/${action}`, body);
  assert.equal(status, 200, `${action} through ${pod.name}: HTTP ${status} ${JSON.stringify(json)}`);
  return json.data;
};
const health = async pod => (await fetch(`${pod.endpoint}/healthz`, { signal: AbortSignal.timeout(5000) })).json();
const podOfIncarnation = incarnation => pods.find(pod => pod.incarnation === incarnation);

const waitFor = async (description, check, timeoutMs = 90_000) => {
  const deadline = Date.now() + timeoutMs;
  let last = null;
  while (Date.now() < deadline) {
    last = await check().catch(error => ({ error: String(error.message ?? error) }));
    if (last === true) return;
    await sleep(500);
  }
  const logsOf = pod => {
    try {
      return execFileSync('docker', ['logs', '--tail', '40', pod.id], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] });
    } catch {
      return '(container gone)';
    }
  };
  throw new Error(`${description} did not happen: ${JSON.stringify(last)}\n${pods.map(pod => `--- ${pod.name}\n${logsOf(pod)}`).join('\n')}`);
};

before(async () => {
  fixtures = await startFixtureServer();
  site = `http://fixtures.test:${fixtures.port}`;
  docker('network', 'create', NETWORK);
  for (const index of [0, 1, 2]) {
    const name = `${NETWORK}-${index}`;
    const id = docker('run', '-d', '--rm', '--name', name, '--network', NETWORK, '--network-alias', ALIAS,
      '-p', '127.0.0.1::8080', '-p', '127.0.0.1::8081', '--shm-size=1g', '--add-host', 'fixtures.test:host-gateway',
      '-e', 'RENDER_ROLE=session', '-e', `RENDER_PEER_SERVICE=${ALIAS}`, '-e', `RENDER_PEER_TOKEN=${PEER_TOKEN}`,
      '-e', `RENDER_TOKENS_PROD=${TOKEN}`, '-e', 'RENDER_MAX_SESSIONS_PROD=1', '-e', 'RENDER_DRAIN_TIMEOUT_SECONDS=40',
      '-e', 'RENDER_TEST_FIXTURE_HOSTS=fixtures.test', '-e', 'RENDER_CAMOUFOX=0', IMAGE);
    pods.push({
      name,
      id,
      endpoint: `http://${docker('port', id, '8080/tcp').split('\n')[0]}`,
      peerEndpoint: `http://${docker('port', id, '8081/tcp').split('\n')[0]}`,
      incarnation: null,
      alive: true,
    });
  }
  // ready and every pod sees the two others (rounds run every 10 s; a new pod announces itself on its first round)
  await waitFor('three ready pods that see each other', async () => {
    const answers = await Promise.all(pods.map(health));
    answers.forEach((answer, index) => { pods[index].incarnation = answer.pod?.incarnation ?? null; });
    return answers.every(answer => answer.status === 'ok' && answer.peers?.seen === 2 && answer.peers?.reachable === 2) || answers;
  });
});

after(() => {
  for (const pod of pods) {
    try { docker('rm', '-f', pod.id); } catch { /* already gone */ }
  }
  try { docker('network', 'rm', NETWORK); } catch { /* not created */ }
  fixtures?.server.close();
});

test('healthz names the pod, the cap, the peer service and the peers', async () => {
  const answers = await Promise.all(pods.map(health));
  assert.equal(new Set(answers.map(answer => answer.pod.incarnation)).size, 3, 'one incarnation per pod');
  for (const answer of answers) {
    assert.match(answer.pod.incarnation, /^[0-9a-f]{16}$/);
    assert.equal(answer.draining, false);
    assert.equal(answer.peerService, ALIAS);
    assert.equal(answer.caps.prod, 1);
    assert.deepEqual({ seen: answer.peers.seen, reachable: answer.peers.reachable }, { seen: 2, reachable: 2 });
    assert.ok(!Number.isNaN(Date.parse(answer.peers.checkedAt)));
  }
});

test('the peer port: /peer/state needs the peer token, /metrics does not, and the session routes stay local', async () => {
  const [pod] = pods;
  assert.equal((await fetch(`${pod.peerEndpoint}/peer/state`)).status, 401);
  assert.equal((await fetch(`${pod.peerEndpoint}/peer/state`, { headers: { 'X-Render-Peer-Token': 'wrong' } })).status, 401);
  const state = await (await fetch(`${pod.peerEndpoint}/peer/state`, { headers: { 'X-Render-Peer-Token': PEER_TOKEN } })).json();
  assert.equal(state.incarnation, pod.incarnation);
  assert.equal(state.ready, true);
  assert.equal(state.draining, false);
  assert.equal(state.cap.prod, 1);
  assert.equal(state.peers.length, 2);
  for (const peer of state.peers) assert.match(peer.incarnation, /^[0-9a-f]{16}$/);
  const metrics = await fetch(`${pod.peerEndpoint}/metrics`);
  assert.equal(metrics.status, 200);
  const page = await metrics.text();
  for (const name of ['renderer_sessions_open', 'renderer_sessions_cap', 'renderer_peers_seen', 'renderer_peers_reachable', 'renderer_draining']) {
    assert.match(page, new RegExp(`^# TYPE ${name} gauge$`, 'm'), name);
  }
  assert.doesNotMatch(page, /[0-9a-f]{16}\.[0-9a-f]{32}/, 'no session key in the metrics');
  // a session request with a foreign incarnation on the internal port is answered by this pod itself: podGone
  const foreign = await post(pod.peerEndpoint, '/browser/session/snapshot', { sessionKey: `${'0'.repeat(16)}.${'a'.repeat(32)}` }, { 'X-Render-Token': TOKEN, 'X-Render-Peer-Token': PEER_TOKEN });
  assert.equal(foreign.status, 200);
  assert.equal(foreign.json.data.reason, 'SESSION_GONE');
  assert.equal(foreign.json.data.cause, 'podGone');
});

/** sessionKey by incarnation of the pod that holds it */
const sessionsByIncarnation = new Map();

test('creates through one pod are placed on every pod; the fourth answers 429', async () => {
  const [entry] = pods;
  for (let index = 0; index < 3; index++) {
    const opened = await session(entry, 'navigate', { url: `${site}/` });
    assert.equal(opened.reason, 'OK');
    assert.match(opened.sessionKey, SESSION_KEY_PATTERN);
    assert.match(opened.snapshot.text, /heading 1 "Willkommen"/);
    sessionsByIncarnation.set(opened.sessionKey.slice(0, 16), opened.sessionKey);
  }
  assert.deepEqual([...sessionsByIncarnation.keys()].sort(), pods.map(pod => pod.incarnation).sort(), 'one session on each pod');
  const fourth = await post(entry.endpoint, '/browser/session/open', {});
  assert.equal(fourth.status, 429);
  assert.equal(fourth.retryAfter, '60');
  assert.match(fourth.json.error, /open on every pod/);
});

test('an action and a screenshot of a session work through every other pod', async () => {
  const [holder, firstOther, secondOther] = pods;
  const sessionKey = sessionsByIncarnation.get(holder.incarnation);
  const navigated = await session(firstOther, 'navigate', { sessionKey, url: `${site}/impressum` });
  assert.equal(navigated.reason, 'OK');
  assert.equal(navigated.sessionKey, sessionKey);
  assert.match(navigated.snapshot.text, /Impressum/);
  const screenshot = await session(secondOther, 'screenshot', { sessionKey });
  assert.equal(screenshot.reason, 'OK');
  assert.equal(Buffer.from(screenshot.content, 'base64').subarray(0, 8).toString('hex'), PNG_SIGNATURE);
  const snapshot = await session(holder, 'snapshot', { sessionKey, mode: 'text' });
  assert.match(snapshot.text, /Fixture GmbH/);
});

test('keys of no pod: a malformed key is gone (unknown), an unknown incarnation is gone (podGone), a long key is 400', async () => {
  const [pod] = pods;
  const malformed = await session(pod, 'snapshot', { sessionKey: 'a'.repeat(32) });
  assert.equal(malformed.reason, 'SESSION_GONE');
  assert.equal(malformed.cause, 'unknown');
  const unknownPod = await session(pod, 'snapshot', { sessionKey: `${crypto.randomBytes(8).toString('hex')}.${crypto.randomBytes(16).toString('hex')}` });
  assert.equal(unknownPod.reason, 'SESSION_GONE');
  assert.equal(unknownPod.cause, 'podGone');
  assert.equal((await post(pod.endpoint, '/browser/session/snapshot', { sessionKey: 'a'.repeat(65) })).status, 400);
  assert.equal((await post(pod.endpoint, '/browser/session/snapshot', { sessionKey: 'a'.repeat(32) }, { 'X-Render-Token': 'wrong' })).status, 401);
});

test('docker kill: the sessions of the killed pod answer SESSION_GONE (podGone) quickly, the others keep working', async () => {
  const [entry, killed, survivor] = pods;
  docker('kill', killed.id);
  killed.alive = false;
  const startedAt = Date.now();
  const gone = await session(entry, 'snapshot', { sessionKey: sessionsByIncarnation.get(killed.incarnation) });
  assert.equal(gone.reason, 'SESSION_GONE');
  assert.equal(gone.cause, 'podGone');
  assert.ok(Date.now() - startedAt < 10_000, `answered in ${Date.now() - startedAt} ms`);
  sessionsByIncarnation.delete(killed.incarnation);
  assert.equal((await session(entry, 'snapshot', { sessionKey: sessionsByIncarnation.get(survivor.incarnation) })).reason, 'OK');
  assert.equal((await session(survivor, 'snapshot', { sessionKey: sessionsByIncarnation.get(entry.incarnation) })).reason, 'OK');
});

test('docker stop drains: the session of the stopping pod keeps working, new sessions go elsewhere, the pod exits once empty', async () => {
  const [entry, , draining] = pods;
  // room on the entry pod for the create during the drain
  assert.equal((await session(entry, 'close', { sessionKey: sessionsByIncarnation.get(entry.incarnation) })).reason, 'CLOSED');
  sessionsByIncarnation.delete(entry.incarnation);
  // the exit code before --rm removes the container: a drained pod ends with 0 (Chrome closed by the server itself)
  const waiting = spawn('docker', ['wait', draining.id], { stdio: ['ignore', 'pipe', 'ignore'] });
  let waitOutput = '';
  waiting.stdout.on('data', chunk => { waitOutput += chunk; });
  const exitCode = new Promise(resolve => waiting.on('exit', () => resolve(waitOutput.trim())));
  const stopping = spawn('docker', ['stop', '-t', '60', draining.id], { stdio: 'ignore' });
  const stopped = new Promise(resolve => stopping.on('exit', resolve));
  await waitFor('the stopping pod reports draining', async () => (await health(draining)).draining === true || 'not draining yet', 20_000);
  const healthWhileDraining = await fetch(`${draining.endpoint}/healthz`);
  assert.equal(healthWhileDraining.status, 200, 'healthz stays 200 while draining');
  const drainingSessionKey = sessionsByIncarnation.get(draining.incarnation);
  assert.equal((await session(entry, 'snapshot', { sessionKey: drainingSessionKey })).reason, 'OK', 'forwarded to the draining pod');
  assert.equal((await session(draining, 'snapshot', { sessionKey: drainingSessionKey })).reason, 'OK', 'served by the draining pod itself');
  const created = await session(draining, 'open', {});
  assert.equal(created.reason, 'OK');
  assert.equal(created.sessionKey.slice(0, 16), entry.incarnation, 'a create on the draining pod is placed on another pod');
  assert.equal((await session(entry, 'close', { sessionKey: created.sessionKey })).reason, 'CLOSED');
  const closedAt = Date.now();
  assert.equal((await session(entry, 'close', { sessionKey: drainingSessionKey })).reason, 'CLOSED');
  await stopped;
  draining.alive = false;
  assert.equal(await exitCode, '0', 'a drained pod exits with 0');
  assert.ok(Date.now() - closedAt < 20_000, `the empty pod exited ${Date.now() - closedAt} ms after its last session closed (drain timeout 40 s)`);
});
