// The peer table of a session pod: incarnation → address of every other renderer pod behind the same headless service.
// Kept in memory only. An entry is made only from an address that itself names the incarnation under /peer/state, or
// from the socket address of a peer that asks this pod (self-registration). What a peer reports about others is used to
// find addresses, never taken over unchecked. A live entry is never replaced by a registration; it falls when its
// address no longer connects or names another incarnation.
import dns from 'node:dns/promises';
import http from 'node:http';
import net from 'node:net';
import os from 'node:os';
import { INCARNATION_PATTERN } from './session-key.mjs';

export const ROUND_INTERVAL_MS = 10_000;
export const STATE_TIMEOUT_MS = 1000;
export const REDISCOVERY_GAP_MS = 1000;
export const MAX_PEERS = 64;
/**
 * How many rounds an address that said `draining` and then refuses connections still counts as a pod that ended after
 * its drain (DNS may name it a little longer); afterwards, or on any other failure, it is unreachable.
 */
export const ENDED_DRAINING_ROUNDS = 3;
export const LOOKUP_TIMEOUT_MS = 1000;
/** The first round decides readiness (and /healthz is the liveness probe too): it ends after this, found or not. */
export const FIRST_ROUND_LIMIT_MS = 2000;
export const PEER_STATE_PATH = '/peer/state';
export const PEER_HEADER = 'x-render-peer';
export const PEER_TOKEN_HEADER = 'x-render-peer-token';

const CONNECT_ERRORS = new Set(['ECONNREFUSED', 'EHOSTUNREACH', 'ENETUNREACH', 'EHOSTDOWN', 'EADDRNOTAVAIL', 'ECONNECT_TIMEOUT']);

/**
 * @param {string} address A socket address
 * @returns {string} IPv4-mapped IPv6 addresses as plain IPv4
 */
export const normalizeAddress = address => (typeof address === 'string' && address.startsWith('::ffff:') && address.includes('.') ? address.slice(7) : address);

/** @returns {Set<string>} Every address of this host's interfaces */
export const localAddresses = () => {
  const addresses = new Set();
  for (const entries of Object.values(os.networkInterfaces())) for (const entry of entries ?? []) addresses.add(normalizeAddress(entry.address));
  return addresses;
};

/**
 * @param {object} state A peer's /peer/state answer
 * @returns {boolean} The peer drains or shuts down (`draining` or `closing`): it takes no new sessions and ends soon
 */
export const isDrainingState = state => state?.draining === true || state?.closing === true;

/**
 * Asks one address for its state.
 *
 * @param {{address: string, port: number, incarnation: string, peerToken: string, timeoutMs?: number}} target
 * @returns {Promise<{ok: true, state: object} | {ok: false, kind: 'connect'|'timeout'|'status'|'invalid', code: string}>}
 *   kind connect: nobody listens there (the entry falls); timeout, status, invalid: somebody answered badly
 */
export const fetchPeerState = ({ address, port, incarnation, peerToken, timeoutMs = STATE_TIMEOUT_MS }) =>
  new Promise(resolve => {
    let connected = false;
    let settled = false;
    const settle = outcome => {
      if (settled) return;
      settled = true;
      clearTimeout(timer);
      resolve(outcome);
    };
    const request = http.request({
      host: address,
      port,
      path: PEER_STATE_PATH,
      method: 'GET',
      agent: false,
      headers: { [PEER_HEADER]: incarnation, ...(peerToken ? { [PEER_TOKEN_HEADER]: peerToken } : {}), Connection: 'close' },
    });
    // settles itself: after the answer's headers a destroyed request reports no error, so nobody else would
    const timer = setTimeout(() => {
      settle({ ok: false, kind: connected ? 'timeout' : 'connect', code: connected ? 'ETIMEDOUT' : 'ECONNECT_TIMEOUT' });
      request.destroy();
    }, timeoutMs);
    request.on('socket', socket => {
      if (socket.connecting) socket.once('connect', () => { connected = true; });
      else connected = true;
    });
    request.on('error', error => {
      const code = error.code ?? 'EUNKNOWN';
      if (!connected && CONNECT_ERRORS.has(code)) settle({ ok: false, kind: 'connect', code });
      else settle({ ok: false, kind: code === 'ETIMEDOUT' ? 'timeout' : 'status', code });
    });
    request.on('response', response => {
      const chunks = [];
      let size = 0;
      // a connection that breaks mid-body (no-op once `end` settled)
      const broken = () => settle({ ok: false, kind: 'status', code: 'EABORTED' });
      response.once('aborted', broken);
      response.once('error', broken);
      response.once('close', () => { if (!response.complete) broken(); });
      response.on('data', chunk => {
        size += chunk.length;
        if (size > 64 * 1024) request.destroy(Object.assign(new Error('state too large'), { code: 'ETOOLARGE' }));
        else chunks.push(chunk);
      });
      response.on('end', () => {
        if (response.statusCode !== 200) return settle({ ok: false, kind: 'status', code: `HTTP_${response.statusCode}` });
        try {
          const state = JSON.parse(Buffer.concat(chunks).toString('utf8'));
          if (!state || typeof state !== 'object' || !INCARNATION_PATTERN.test(state.incarnation ?? '')) return settle({ ok: false, kind: 'invalid', code: 'INVALID_STATE' });
          settle({ ok: true, state });
        } catch {
          settle({ ok: false, kind: 'invalid', code: 'INVALID_STATE' });
        }
      });
    });
    request.end();
  });

/**
 * @param {{serviceName: string, port: number, incarnation: string, peerToken?: string, log: Function,
 *   lookup?: (name: string) => Promise<string[]>, ownAddresses?: () => Set<string>,
 *   fetchState?: (address: string) => ReturnType<typeof fetchPeerState>, now?: () => number,
 *   roundIntervalMs?: number, rediscoveryGapMs?: number, maxPeers?: number}} setup
 *   port: the peer port of every pod (the target of every request this table leads to)
 */
export function createPeers({
  serviceName, port, incarnation, peerToken = '', log,
  lookup = async name => (await dns.lookup(name, { all: true })).map(entry => normalizeAddress(entry.address)),
  ownAddresses = localAddresses,
  fetchState = address => fetchPeerState({ address, port, incarnation, peerToken }),
  now = Date.now, roundIntervalMs = ROUND_INTERVAL_MS, rediscoveryGapMs = REDISCOVERY_GAP_MS, maxPeers = MAX_PEERS,
  lookupTimeoutMs = LOOKUP_TIMEOUT_MS, firstRoundLimitMs = FIRST_ROUND_LIMIT_MS, setTimer = setTimeout,
}) {
  /** @type {Map<string, {incarnation: string, address: string, lastSeenAt: number, state: object|null}>} */
  const table = new Map();
  /** address → error code of its last failed query: a failure is logged once, not every round */
  const failing = new Map();
  let running = null;
  let waitingForGap = null;
  let lastRoundStartedAt = -Infinity;
  let stats = { seen: 0, reachable: 0, checkedAt: null, drainingPeers: [], unreachablePeers: [] };
  /**
   * address → {incarnation, endedRounds} of a peer whose latest answer said `draining` (or `closing`): while that
   * address refuses connections (nobody listens: kind `connect`), for at most ENDED_DRAINING_ROUNDS rounds, the pod
   * ended after its drain (a rollout, a scale-down) and is no unreachable peer. Any other failure (401, a bad state, a
   * timeout: maybe a new pod on the reused address) forgets it.
   */
  const drainingByAddress = new Map();
  let hasRun = false;
  let timer = null;

  const addEntry = (peerIncarnation, address, state) => {
    if (peerIncarnation === incarnation || table.has(peerIncarnation)) return false;
    if (table.size >= maxPeers) {
      log('warn', 'peer table full', { maxPeers });
      return false;
    }
    table.set(peerIncarnation, { incarnation: peerIncarnation, address, lastSeenAt: now(), state });
    log('info', 'peer added', { peer: peerIncarnation, address });
    return true;
  };

  const dropEntry = (entry, why) => {
    if (table.get(entry.incarnation) !== entry) return;
    table.delete(entry.incarnation);
    log('info', 'peer removed', { peer: entry.incarnation, address: entry.address, why });
  };

  const noteFailure = (address, outcome) => {
    if (failing.get(address) === outcome.code) return;
    failing.set(address, outcome.code);
    log('warn', 'peer unreachable', { address, code: outcome.code });
  };

  /**
   * Applies one answer of `address` to the table.
   *
   * @param {string} address
   * @param {object} outcome of fetchState
   * @param {string|null} expected an address another peer told: entered only when it names this incarnation
   * @returns {object|null} the state on success
   */
  const apply = (address, outcome, expected = null) => {
    const holders = [...table.values()].filter(entry => entry.address === address);
    if (!outcome.ok) {
      noteFailure(address, outcome);
      if (outcome.kind === 'connect') for (const entry of holders) dropEntry(entry, outcome.code);
      // a peer that did not answer the latest round is no candidate for a placement
      else for (const entry of holders) entry.state = null;
      return null;
    }
    failing.delete(address);
    const named = outcome.state.incarnation;
    for (const entry of holders) if (entry.incarnation !== named) dropEntry(entry, 'the address names another incarnation');
    if (named === incarnation || (expected !== null && named !== expected)) return outcome.state;
    const entry = table.get(named);
    if (entry && entry.address === address) {
      entry.lastSeenAt = now();
      entry.state = outcome.state;
    } else if (!entry) {
      addEntry(named, address, outcome.state);
    }
    return outcome.state;
  };

  const serviceAddresses = async () => {
    let timer = null;
    try {
      return await Promise.race([
        lookup(serviceName),
        new Promise((resolve, reject) => { timer = setTimeout(() => reject(Object.assign(new Error('lookup timeout'), { code: 'ELOOKUP_TIMEOUT' })), lookupTimeoutMs); }),
      ]);
    } catch (error) {
      log('warn', 'peer service not resolvable', { peerService: serviceName, code: error.code ?? String(error.message ?? error) });
      return [];
    } finally {
      clearTimeout(timer);
    }
  };

  const runRound = async () => {
    lastRoundStartedAt = now();
    const own = ownAddresses();
    const asked = new Set();
    let reachable = 0;
    const drainingPeers = [];
    const unreachablePeers = [];
    const ask = async (addresses, expectedOf = () => null) => {
      const fresh = [...new Set(addresses)].filter(address => !own.has(address) && !asked.has(address));
      for (const address of fresh) asked.add(address);
      const states = await Promise.all(fresh.map(async address => {
        const knownIncarnation = [...table.values()].find(entry => entry.address === address)?.incarnation ?? expectedOf(address);
        const outcome = await fetchState(address);
        const state = apply(address, outcome, expectedOf(address));
        if (state && state.incarnation !== incarnation) {
          reachable++;
          if (isDrainingState(state)) {
            drainingByAddress.set(address, { incarnation: state.incarnation, endedRounds: 0 });
            drainingPeers.push({ incarnation: state.incarnation, address, ended: false });
          } else {
            drainingByAddress.delete(address);
          }
        } else if (!state) {
          const drained = drainingByAddress.get(address);
          if (drained && outcome?.kind === 'connect' && drained.endedRounds < ENDED_DRAINING_ROUNDS) {
            drained.endedRounds++;
            drainingPeers.push({ incarnation: drained.incarnation, address, ended: true });
          } else {
            drainingByAddress.delete(address);
            unreachablePeers.push({ incarnation: knownIncarnation ?? null, address, code: outcome?.code ?? 'EUNKNOWN' });
          }
        }
        return state;
      }));
      return states.filter(Boolean);
    };
    const states = await ask([...(await serviceAddresses()), ...[...table.values()].map(entry => entry.address)]);
    // addresses other peers know, asked once by this pod itself; their own lists wait for the next round
    const told = states.flatMap(state => (Array.isArray(state.peers) ? state.peers : []))
      .filter(peer => peer && typeof peer.address === 'string' && net.isIP(normalizeAddress(peer.address)) !== 0 && INCARNATION_PATTERN.test(peer.incarnation ?? '')
        && peer.incarnation !== incarnation && !table.has(peer.incarnation));
    const expected = new Map(told.map(peer => [normalizeAddress(peer.address), peer.incarnation]));
    await ask([...expected.keys()], address => expected.get(address));
    stats = { seen: asked.size, reachable, checkedAt: new Date(now()).toISOString(), drainingPeers, unreachablePeers };
    for (const address of failing.keys()) if (!asked.has(address)) failing.delete(address);
    for (const address of drainingByAddress.keys()) if (!asked.has(address)) drainingByAddress.delete(address);
  };

  /** One round over the service's addresses and the table's; a call during a round shares it. */
  const round = () => {
    if (!running) {
      running = runRound()
        .catch(error => log('error', 'peer round failed', { error: String(error.message ?? error).split('\n')[0] }))
        .finally(() => { running = null; });
    }
    return running;
  };

  return {
    serviceName,
    port,
    get hasRun() {
      return hasRun;
    },

    /**
     * The first round (before the pod reports ready), then one every ROUND_INTERVAL_MS. The first round counts as run
     * when it ends or after FIRST_ROUND_LIMIT_MS, whatever it found: afterwards no peer changes the pod's readiness.
     */
    async start() {
      let limitTimer = null;
      await Promise.race([round(), new Promise(resolve => { limitTimer = setTimeout(resolve, firstRoundLimitMs); })]);
      clearTimeout(limitTimer);
      hasRun = true;
      timer = setInterval(() => void round(), roundIntervalMs);
      timer.unref();
    },

    stop() {
      clearInterval(timer);
    },

    round,

    /**
     * A new discovery after a miss: concurrent misses share a running round, at most one starts per gap (a miss
     * within the gap waits for its end, about 1 s at most).
     *
     * @returns {Promise<void>}
     */
    rediscover() {
      if (running) return running;
      const remainingMs = lastRoundStartedAt + rediscoveryGapMs - now();
      if (remainingMs <= 0) return round();
      // within the gap: wait for its end and run the round then (a pod that just started is not podGone yet);
      // concurrent misses share the wait and the round
      waitingForGap ??= new Promise(resolve => setTimer(resolve, remainingMs)).then(() => {
        waitingForGap = null;
        return round();
      });
      return waitingForGap;
    },

    /**
     * @param {string} peerIncarnation
     * @returns {{incarnation: string, address: string, lastSeenAt: number, state: object|null}|null}
     */
    find(peerIncarnation) {
      return table.get(peerIncarnation) ?? null;
    },

    /**
     * The entry of an incarnation, after one shared rediscovery when it is not known.
     *
     * @param {string} peerIncarnation
     */
    async resolve(peerIncarnation) {
      if (table.has(peerIncarnation)) return table.get(peerIncarnation);
      await this.rediscover();
      return table.get(peerIncarnation) ?? null;
    },

    /**
     * Self-registration of a peer that asked /peer/state: its socket address, unless the incarnation has a live entry.
     *
     * @param {string|undefined} peerIncarnation The X-Render-Peer header
     * @param {string|undefined} socketAddress
     * @returns {boolean} Whether an entry was made
     */
    register(peerIncarnation, socketAddress) {
      if (typeof peerIncarnation !== 'string' || !INCARNATION_PATTERN.test(peerIncarnation) || !socketAddress) return false;
      return addEntry(peerIncarnation, normalizeAddress(socketAddress), null);
    },

    /**
     * Drops an entry after a forward found nobody at its address, or another incarnation.
     *
     * @param {string} peerIncarnation
     * @param {string} why
     */
    drop(peerIncarnation, why) {
      const entry = table.get(peerIncarnation);
      if (entry) dropEntry(entry, why);
    },

    /** @returns {Array<{incarnation: string, address: string, lastSeenAt: number, state: object|null}>} */
    entries() {
      return [...table.values()];
    },

    /** @returns {Array<{incarnation: string, address: string}>} What /peer/state tells others */
    told() {
      return [...table.values()].map(entry => ({ incarnation: entry.incarnation, address: entry.address }));
    },

    /**
     * The last round: `seen` the addresses asked, `reachable` those that answered validly (draining ones included),
     * `drainingPeers` the peers that answered `draining` (`ended: false`) or stopped answering after they had
     * (`ended: true`: a pod that ended after its drain), `unreachablePeers` every other address that did not answer
     * validly (`incarnation` when known, the error `code`). A draining peer is never unreachable.
     *
     * @returns {{seen: number, reachable: number, checkedAt: string|null,
     *   drainingPeers: Array<{incarnation: string, address: string, ended: boolean}>,
     *   unreachablePeers: Array<{incarnation: string|null, address: string, code: string}>}}
     */
    stats() {
      return { ...stats, drainingPeers: stats.drainingPeers.map(peer => ({ ...peer })), unreachablePeers: stats.unreachablePeers.map(peer => ({ ...peer })) };
    },
  };
}
