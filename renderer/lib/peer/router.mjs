// Where a session request on the public port runs: here, on the pod that holds the session, or (a create) on a pod
// with room. decideRoute() is a pure function over what the request names and what this pod knows; the internal port
// never routes (server.mjs answers there locally), which keeps a forwarded request from travelling on.

/** The session routes a key binds to a pod; open and navigate without a key create a session. */
export const isCreate = (action, sessionKey) => action === 'open' || (action === 'navigate' && !sessionKey);

/**
 * @param {{action: string, sessionKey: string|null, incarnation: string|null, ownIncarnation: string, peerMode: boolean,
 *   peerKnown: boolean, rediscovered: boolean, hasLocalRoom: boolean, draining: boolean}} facts
 *   incarnation: of the parsed key (null for a key that misses the pattern); peerKnown: the peer table holds it;
 *   rediscovered: a new discovery already ran for this request
 * @returns {{route: 'local'} | {route: 'forward'} | {route: 'rediscover'} | {route: 'place'} | {route: 'gone', cause: 'unknown'|'podGone'}}
 */
export const decideRoute = ({ action, sessionKey, incarnation, ownIncarnation, peerMode, peerKnown, rediscovered, hasLocalRoom, draining }) => {
  if (isCreate(action, sessionKey)) {
    if (hasLocalRoom && !draining) return { route: 'local' };
    // without peers the local manager answers 429 as before (a single pod is never draining)
    return peerMode ? { route: 'place' } : { route: 'local' };
  }
  if (sessionKey === null) return { route: 'local' };
  if (incarnation === null) return { route: 'gone', cause: 'unknown' };
  if (incarnation === ownIncarnation) return { route: 'local' };
  if (!peerMode) return { route: 'gone', cause: 'podGone' };
  if (peerKnown) return { route: 'forward' };
  return rediscovered ? { route: 'gone', cause: 'podGone' } : { route: 'rediscover' };
};

/**
 * Pods that may take a create of the class: ready, not draining, room left; most room first, ties in random order.
 *
 * @param {Array<{incarnation: string, address: string, state: object|null}>} entries
 * @param {string} callerClass
 * @param {() => number} random
 * @returns {Array<{incarnation: string, address: string, state: object, free: number}>}
 */
export const rankCandidates = (entries, callerClass, random = Math.random) =>
  entries
    .filter(entry => entry.state && entry.state.ready === true && entry.state.draining !== true)
    .map(entry => ({ ...entry, free: Number(entry.state.cap?.[callerClass] ?? 0) - Number(entry.state.open?.[callerClass] ?? 0), tie: random() }))
    .filter(entry => Number.isFinite(entry.free) && entry.free > 0)
    .sort((left, right) => right.free - left.free || left.tie - right.tie)
    .map(({ tie, ...entry }) => entry);

/** Answers of a candidate after which the next one is tried. */
export const TRY_NEXT_STATUSES = new Set([401, 429, 503]);

/**
 * Places a create: one fresh round, then the candidates in order, each at most once.
 *
 * @param {{round: () => Promise<void>, entries: () => Array<object>, callerClass: string, signal: AbortSignal,
 *   tryCandidate: (candidate: object) => Promise<'next'|'placed'|'timeout'|'aborted'>, random?: () => number}} setup
 *   signal: the caller's connection, made before this call (a caller that hung up during the round gets no session);
 *   tryCandidate: 'next' after 429, 503, 401 or no connection, otherwise how the answer went to the caller
 * @returns {Promise<{result: 'placed'|'full'|'timeout'|'aborted', placed: object|null, candidates: number}>}
 */
export const placeOnPeers = async ({ round, entries, callerClass, signal, tryCandidate, random = Math.random }) => {
  await round();
  if (signal.aborted) return { result: 'aborted', placed: null, candidates: 0 };
  const candidates = rankCandidates(entries(), callerClass, random);
  for (const candidate of candidates) {
    const outcome = await tryCandidate(candidate);
    if (outcome !== 'next') return { result: outcome, placed: outcome === 'placed' ? candidate : null, candidates: candidates.length };
  }
  return { result: 'full', placed: null, candidates: candidates.length };
};
