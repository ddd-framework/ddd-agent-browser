// readWindowValue (lib/window-value.mjs) against a stand-in page: the functions it sends run here on a fake `window`,
// so wait, size cap, serialisation and a page that never answers are checked without Chrome.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { findWindowValueNameRefusal, readWindowValue, WINDOW_VALUE_REASONS } from '../lib/window-value.mjs';

/** Evaluates the sent function on `fakeWindow` as the page would (the function reads the global `window`). */
const pageWith = fakeWindow => async (code, argument) => {
  const previous = globalThis.window;
  globalThis.window = fakeWindow;
  try {
    return code(argument);
  } finally {
    globalThis.window = previous;
  }
};

test('window value: a value the page sets later is read as JSON; the wait ends as soon as it is defined', async () => {
  const fakeWindow = {};
  setTimeout(() => { fakeWindow.pageMetrics = { heights: [1200, 3400], ready: true, label: 'Größe' }; }, 250);
  const answer = await readWindowValue(pageWith(fakeWindow), { name: 'pageMetrics', timeoutMs: 3000, maxBytes: 1000 });
  assert.equal(answer.reason, WINDOW_VALUE_REASONS.OK);
  assert.deepEqual(JSON.parse(answer.json), { heights: [1200, 3400], ready: true, label: 'Größe' });
  assert.equal(answer.bytes, Buffer.byteLength(answer.json));
  assert.ok(answer.waitedMs >= 200 && answer.waitedMs < 2000, `waited ${answer.waitedMs} ms`);
});

test('window value: never set ends as WINDOW_VALUE_NOT_SET after the timeout, not as an empty result', async () => {
  const startedAt = Date.now();
  const answer = await readWindowValue(pageWith({}), { name: 'pageMetrics', timeoutMs: 400, maxBytes: 1000 });
  assert.equal(answer.reason, WINDOW_VALUE_REASONS.NOT_SET);
  assert.equal(answer.json, undefined);
  assert.ok(Date.now() - startedAt >= 400 && Date.now() - startedAt < 1500);
});

test('window value: over the size cap is TOO_LARGE (bytes counted in UTF-8); a function, a cycle or a BigInt is NOT_SERIALIZABLE', async () => {
  assert.equal((await readWindowValue(pageWith({ big: 'x'.repeat(2000) }), { name: 'big', timeoutMs: 500, maxBytes: 1000 })).reason, WINDOW_VALUE_REASONS.TOO_LARGE);
  // 400 three-byte characters: 402 UTF-16 units of JSON pass the page's check, 1202 UTF-8 bytes do not
  assert.equal((await readWindowValue(pageWith({ wide: '€'.repeat(400) }), { name: 'wide', timeoutMs: 500, maxBytes: 1000 })).reason, WINDOW_VALUE_REASONS.TOO_LARGE);
  const cyclic = {};
  cyclic.self = cyclic;
  for (const value of [() => 1, cyclic, 10n, Symbol('s')]) {
    assert.equal((await readWindowValue(pageWith({ value }), { name: 'value', timeoutMs: 500, maxBytes: 1000 })).reason, WINDOW_VALUE_REASONS.NOT_SERIALIZABLE);
  }
  assert.equal((await readWindowValue(pageWith({ value: null }), { name: 'value', timeoutMs: 500, maxBytes: 1000 })).json, 'null', 'null is a value');
});

test('window value: a page whose JSON.stringify lies gets its text checked here; a page that never answers ends as TIMEOUT', async () => {
  const liar = async (code, argument) => (code.name === 'serialiseInPage' ? { state: 'OK', json: '{not json' } : true);
  assert.equal((await readWindowValue(liar, { name: 'm', timeoutMs: 500, maxBytes: 1000 })).reason, WINDOW_VALUE_REASONS.NOT_SERIALIZABLE);
  const oversized = async code => (code.name === 'serialiseInPage' ? { state: 'OK', json: JSON.stringify('x'.repeat(5000)) } : true);
  assert.equal((await readWindowValue(oversized, { name: 'm', timeoutMs: 500, maxBytes: 1000 })).reason, WINDOW_VALUE_REASONS.TOO_LARGE);
  const blocked = () => new Promise(() => {});
  const startedAt = Date.now();
  const answer = await readWindowValue(blocked, { name: 'm', timeoutMs: 200, maxBytes: 1000 });
  assert.equal(answer.reason, WINDOW_VALUE_REASONS.TIMEOUT);
  assert.ok(Date.now() - startedAt < 3000, 'bounded by the wait, not by the page');
});

test('window value names: identifiers only', () => {
  assert.equal(findWindowValueNameRefusal('pageMetrics'), null);
  assert.equal(findWindowValueNameRefusal('_x$'), null);
  for (const refused of ['window.x', 'x[0]', 'x()', '1x', 'x-y', '', 'x'.repeat(65), 'constructor', null]) {
    assert.notEqual(findWindowValueNameRefusal(refused), null, String(refused));
  }
});
