// Drain on SIGTERM (peer mode only): the pod keeps serving its open sessions until none is open and no request is
// running, or until the drain timeout, and only then closes. running → draining → closing; a second signal closes at
// once. The module only decides WHEN to close; the server closes the sessions, the listeners and the process.

/**
 * @param {{
 *   timeoutMs: number,                 RENDER_DRAIN_TIMEOUT_SECONDS × 1000
 *   countOpen: () => number,           open sessions of this pod (every caller class)
 *   countInFlight: () => number,       requests running on this pod (both listeners)
 *   now?: () => number,
 *   pollMs?: number,
 *   setTimer?: Function,
 *   clearTimer?: Function,
 * }} setup
 * @returns {{readonly state: 'running'|'draining'|'closing', begin: () => Promise<'empty'|'timeout'|'forced'>, force: () => Promise<'empty'|'timeout'|'forced'>}}
 */
export function createDrain({ timeoutMs, countOpen, countInFlight, now = Date.now, pollMs = 250, setTimer = setTimeout, clearTimer = clearTimeout }) {
  if (!Number.isFinite(timeoutMs) || timeoutMs < 0) throw new Error(`the drain timeout must be a number of milliseconds, not ${timeoutMs}`);
  if (typeof countOpen !== 'function' || typeof countInFlight !== 'function') throw new Error('createDrain needs countOpen and countInFlight');
  let state = 'running';
  let deadline = null;
  let timer = null;
  let settle = null;
  let ended = null;

  const finish = outcome => {
    if (state === 'closing') return;
    state = 'closing';
    if (timer !== null) clearTimer(timer);
    timer = null;
    settle(outcome);
  };

  const check = () => {
    timer = null;
    if (state !== 'draining') return;
    if (countOpen() === 0 && countInFlight() === 0) return finish('empty');
    if (now() >= deadline) return finish('timeout');
    timer = setTimer(check, pollMs);
  };

  const ensurePromise = () => {
    if (ended === null) ended = new Promise(resolve => { settle = resolve; });
    return ended;
  };

  return {
    get state() {
      return state;
    },
    /** running → draining; the promise settles when the pod should close. A second call answers the same promise. */
    begin() {
      const promise = ensurePromise();
      if (state !== 'running') return promise;
      state = 'draining';
      deadline = now() + timeoutMs;
      check();
      return promise;
    },
    /** The second signal: settles the promise at once with 'forced' (also before begin()). */
    force() {
      const promise = ensurePromise();
      finish('forced');
      return promise;
    },
  };
}
