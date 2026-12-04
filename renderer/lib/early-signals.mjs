// SIGTERM and SIGINT from the first moment of the process. The image's entrypoint loads this module with
// `node --import` (before node reads server.mjs and its modules: about 30 ms after the exec instead of about 150 ms), and
// server.mjs imports it first as well (the same module instance; `node server.mjs` alone works the same way, only later).
// In the container node is PID 1, and the kernel drops a signal that PID 1 has no handler for: without these listeners
// a SIGTERM during the start would be lost, and the pod would run (and take sessions) until the orchestrator kills it at
// the end of the grace period.
//
// A signal that arrives before the server takes over is remembered; takeOverSignals() hands it to the server's handler
// as if it arrived then (in order, so two early signals are a second signal too).

const SIGNALS = ['SIGTERM', 'SIGINT'];

/** @type {((signal: string) => void)|null} */
let handler = null;
/** @type {string[]} */
const received = [];

const receive = signal => {
  if (handler) handler(signal);
  else received.push(signal);
};
for (const signal of SIGNALS) process.on(signal, receive);

/**
 * From now on every SIGTERM / SIGINT goes to `next`; the signals that arrived before are handed to it at once.
 *
 * @param {(signal: string) => void} next
 */
export const takeOverSignals = next => {
  if (typeof next !== 'function') throw new Error('takeOverSignals needs a handler');
  if (handler) throw new Error('the signals were already taken over');
  handler = next;
  for (const signal of received.splice(0)) next(signal);
};
