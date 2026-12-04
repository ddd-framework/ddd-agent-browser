// The Prometheus text format of GET /metrics: help and type lines, counters with labels, gauges read at render time,
// label escaping.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createMetrics, METRIC_HELP, METRICS_CONTENT_TYPE } from '../lib/metrics.mjs';

test('metrics: an empty registry renders an empty page', () => {
  assert.equal(createMetrics().render(), '');
  assert.match(METRICS_CONTENT_TYPE, /^text\/plain; version=0\.0\.4/);
});

test('metrics: counters with labels, HELP and TYPE once per metric', () => {
  const metrics = createMetrics();
  metrics.count('renderer_session_forwards_total', { result: 'ok' });
  metrics.count('renderer_session_forwards_total', { result: 'ok' });
  metrics.count('renderer_session_forwards_total', { result: 'podGone' }, 3);
  metrics.count('renderer_session_refusals_total', { code: 429 });
  assert.equal(metrics.render(), [
    `# HELP renderer_session_forwards_total ${METRIC_HELP.renderer_session_forwards_total}`,
    '# TYPE renderer_session_forwards_total counter',
    'renderer_session_forwards_total{result="ok"} 2',
    'renderer_session_forwards_total{result="podGone"} 3',
    `# HELP renderer_session_refusals_total ${METRIC_HELP.renderer_session_refusals_total}`,
    '# TYPE renderer_session_refusals_total counter',
    'renderer_session_refusals_total{code="429"} 1',
    '',
  ].join('\n'));
});

test('metrics: count(name, labels, 0) declares a series at start, so a fresh pod shows 0 before the first event', () => {
  const metrics = createMetrics();
  for (const result of ['placed', 'full', 'aborted']) metrics.count('renderer_session_placements_total', { result }, 0);
  metrics.count('renderer_session_refusals_total', { code: 429 }, 0);
  const fresh = metrics.render();
  assert.match(fresh, /^renderer_session_placements_total\{result="placed"\} 0$/m);
  assert.match(fresh, /^renderer_session_placements_total\{result="full"\} 0$/m);
  assert.match(fresh, /^renderer_session_placements_total\{result="aborted"\} 0$/m);
  assert.match(fresh, /^renderer_session_refusals_total\{code="429"\} 0$/m);
  metrics.count('renderer_session_placements_total', { result: 'placed' });
  metrics.count('renderer_session_placements_total', { result: 'placed' }, 0);
  assert.match(metrics.render(), /^renderer_session_placements_total\{result="placed"\} 1$/m, 'a later declaration never resets a counter');
});

test('metrics: one series per label set, labels in name order', () => {
  const metrics = createMetrics();
  metrics.count('renderer_test_total', { b: '2', a: '1' });
  metrics.count('renderer_test_total', { a: '1', b: '2' });
  metrics.count('renderer_test_total');
  const page = metrics.render();
  assert.match(page, /^# HELP renderer_test_total renderer metric renderer_test_total$/m);
  assert.match(page, /^renderer_test_total\{a="1",b="2"\} 2$/m);
  assert.match(page, /^renderer_test_total 1$/m);
});

test('metrics: gauges are read at every render, as a number or labelled values', () => {
  const metrics = createMetrics();
  let open = { prod: 2, dev: 0 };
  let reads = 0;
  metrics.gauge('renderer_sessions_open', () => {
    reads++;
    return Object.entries(open).map(([callerClass, value]) => ({ labels: { class: callerClass }, value }));
  });
  metrics.gauge('renderer_draining', () => 0);
  assert.equal(reads, 0, 'not read when registered');
  const first = metrics.render();
  assert.match(first, /^# TYPE renderer_sessions_open gauge$/m);
  assert.match(first, /^renderer_sessions_open\{class="prod"\} 2$/m);
  assert.match(first, /^renderer_sessions_open\{class="dev"\} 0$/m);
  assert.match(first, /^# TYPE renderer_draining gauge$/m);
  assert.match(first, /^renderer_draining 0$/m);
  open = { prod: 4 };
  const second = metrics.render();
  assert.equal(reads, 2);
  assert.match(second, /^renderer_sessions_open\{class="prod"\} 4$/m);
  assert.doesNotMatch(second, /class="dev"/);
});

test('metrics: a gauge without samples keeps its HELP and TYPE lines', () => {
  const metrics = createMetrics();
  metrics.gauge('renderer_sessions_cap', () => []);
  assert.equal(metrics.render(), `# HELP renderer_sessions_cap ${METRIC_HELP.renderer_sessions_cap}\n# TYPE renderer_sessions_cap gauge\n`);
});

test('metrics: label values are escaped (backslash, double quote, newline)', () => {
  const metrics = createMetrics();
  metrics.count('renderer_test_total', { reason: 'a\\b"c\nd' });
  assert.match(metrics.render(), /^renderer_test_total\{reason="a\\\\b\\"c\\nd"\} 1$/m);
});

test('metrics: special values, and wrong use is refused', () => {
  const metrics = createMetrics();
  metrics.gauge('renderer_test_value', () => Number.NaN);
  metrics.gauge('renderer_test_infinite', () => Infinity);
  const page = metrics.render();
  assert.match(page, /^renderer_test_value NaN$/m);
  assert.match(page, /^renderer_test_infinite \+Inf$/m);
  assert.throws(() => metrics.count('renderer_sessions'), /_total/);
  assert.throws(() => metrics.count('renderer_x_total', {}, -1), /only grows/);
  assert.throws(() => metrics.count('bad name_total'), /not valid/);
  assert.throws(() => metrics.count('renderer_x_total', { 'bad-label': '1' }), /not valid/);
  assert.throws(() => metrics.count('renderer_x_total', { __reserved: '1' }), /not valid/);
  assert.throws(() => metrics.gauge('renderer_test_value_total_x'), /read function/);
  metrics.count('renderer_twice_total');
  assert.throws(() => metrics.gauge('renderer_twice_total', () => 1), /already a counter/);
});

test('metrics: every metric of the renderer has a help line', () => {
  for (const name of ['renderer_sessions_open', 'renderer_sessions_cap', 'renderer_session_forwards_total', 'renderer_session_placements_total', 'renderer_session_refusals_total', 'renderer_peers_seen', 'renderer_peers_reachable', 'renderer_draining']) {
    assert.ok(METRIC_HELP[name], name);
  }
});
