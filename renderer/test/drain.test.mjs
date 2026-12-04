// The drain after SIGTERM as a state machine with an injected clock and timer: no browser, no real time.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createDrain } from '../lib/peer/drain.mjs';

/** A clock and a timer queue the test advances by hand. */
const buildFakeTime = () => {
  let currentMs = 0;
  let nextTimerId = 1;
  const timers = new Map();
  return {
    now: () => currentMs,
    setTimer: (callback, delayMs) => {
      const timerId = nextTimerId++;
      timers.set(timerId, { callback, dueAt: currentMs + delayMs });
      return timerId;
    },
    clearTimer: timerId => void timers.delete(timerId),
    pendingTimers: () => timers.size,
    /** Moves the clock forward and fires every timer that falls due, in order. */
    advance(byMs) {
      const targetMs = currentMs + byMs;
      for (;;) {
        const due = [...timers.entries()].filter(([, timer]) => timer.dueAt <= targetMs).sort(([, left], [, right]) => left.dueAt - right.dueAt)[0];
        if (!due) break;
        const [timerId, timer] = due;
        timers.delete(timerId);
        currentMs = timer.dueAt;
        timer.callback();
      }
      currentMs = targetMs;
    },
  };
};

/** The outcome of a promise after the pending microtasks ran, null while it is still open. */
const settledWith = async promise => {
  let outcome = null;
  promise.then(value => { outcome = value; });
  await Promise.resolve();
  await Promise.resolve();
  return outcome;
};

test('drain: starts running, begin() moves to draining, ends empty once no session is open and no request runs', async () => {
  const fakeTime = buildFakeTime();
  let open = 2;
  let inFlight = 1;
  const drain = createDrain({ timeoutMs: 600_000, countOpen: () => open, countInFlight: () => inFlight, now: fakeTime.now, pollMs: 250, setTimer: fakeTime.setTimer, clearTimer: fakeTime.clearTimer });
  assert.equal(drain.state, 'running');
  const ended = drain.begin();
  assert.equal(drain.state, 'draining');
  fakeTime.advance(1000);
  assert.equal(await settledWith(ended), null);
  open = 0;
  fakeTime.advance(250);
  assert.equal(drain.state, 'draining', 'a request still runs');
  assert.equal(await settledWith(ended), null);
  inFlight = 0;
  fakeTime.advance(250);
  assert.equal(drain.state, 'closing');
  assert.equal(await ended, 'empty');
  assert.equal(fakeTime.pendingTimers(), 0, 'no poll left behind');
});

test('drain: a pod without sessions and requests closes at once', async () => {
  const fakeTime = buildFakeTime();
  const drain = createDrain({ timeoutMs: 600_000, countOpen: () => 0, countInFlight: () => 0, now: fakeTime.now, setTimer: fakeTime.setTimer, clearTimer: fakeTime.clearTimer });
  const ended = drain.begin();
  assert.equal(drain.state, 'closing');
  assert.equal(await ended, 'empty');
  assert.equal(fakeTime.pendingTimers(), 0);
});

test('drain: ends at the timeout while sessions stay open', async () => {
  const fakeTime = buildFakeTime();
  const drain = createDrain({ timeoutMs: 10_000, countOpen: () => 3, countInFlight: () => 0, now: fakeTime.now, pollMs: 250, setTimer: fakeTime.setTimer, clearTimer: fakeTime.clearTimer });
  const ended = drain.begin();
  fakeTime.advance(9_750);
  assert.equal(drain.state, 'draining');
  assert.equal(await settledWith(ended), null);
  fakeTime.advance(250);
  assert.equal(drain.state, 'closing');
  assert.equal(await ended, 'timeout');
  assert.equal(fakeTime.pendingTimers(), 0);
});

test('drain: a second signal closes at once with forced', async () => {
  const fakeTime = buildFakeTime();
  const drain = createDrain({ timeoutMs: 600_000, countOpen: () => 1, countInFlight: () => 0, now: fakeTime.now, setTimer: fakeTime.setTimer, clearTimer: fakeTime.clearTimer });
  const ended = drain.begin();
  fakeTime.advance(5_000);
  const forced = drain.force();
  assert.equal(forced, ended, 'force() answers the same promise');
  assert.equal(drain.state, 'closing');
  assert.equal(await ended, 'forced');
  assert.equal(fakeTime.pendingTimers(), 0, 'the poll is cleared');
  drain.force();
  assert.equal(await ended, 'forced', 'settled once');
});

test('drain: a second begin() answers the same promise and does not restart the deadline', async () => {
  const fakeTime = buildFakeTime();
  const drain = createDrain({ timeoutMs: 1_000, countOpen: () => 1, countInFlight: () => 0, now: fakeTime.now, pollMs: 100, setTimer: fakeTime.setTimer, clearTimer: fakeTime.clearTimer });
  const first = drain.begin();
  fakeTime.advance(600);
  const second = drain.begin();
  assert.equal(second, first);
  fakeTime.advance(400);
  assert.equal(await first, 'timeout');
  assert.equal(drain.begin(), first, 'also after the end');
});

test('drain: force() before begin() closes with forced', async () => {
  const drain = createDrain({ timeoutMs: 1_000, countOpen: () => 1, countInFlight: () => 1 });
  const ended = drain.force();
  assert.equal(drain.state, 'closing');
  assert.equal(await ended, 'forced');
  assert.equal(drain.begin(), ended);
});

test('drain: refuses a setup without counters or with a bad timeout', () => {
  assert.throws(() => createDrain({ timeoutMs: -1, countOpen: () => 0, countInFlight: () => 0 }), /timeout/);
  assert.throws(() => createDrain({ timeoutMs: Number.NaN, countOpen: () => 0, countInFlight: () => 0 }), /timeout/);
  assert.throws(() => createDrain({ timeoutMs: 1000, countOpen: () => 0 }), /countInFlight/);
});
