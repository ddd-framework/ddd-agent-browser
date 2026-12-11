// Prometheus metrics of the renderer in the text exposition format (GET /metrics on the internal port). Counters are
// kept here; gauges are read from their source when the page is rendered. No session key is ever a label.

/** The Content-Type of the rendered page (text exposition format 0.0.4). */
export const METRICS_CONTENT_TYPE = 'text/plain; version=0.0.4; charset=utf-8';

/** The help line of each metric the renderer exposes; a name not listed here gets a generic one. */
export const METRIC_HELP = {
  renderer_sessions_open: 'Open browser sessions of this pod per caller class',
  renderer_sessions_cap: 'Session cap of this pod per caller class (RENDER_MAX_SESSIONS_<CLASS>)',
  renderer_session_forwards_total: 'Session requests forwarded to the pod that holds the session, by result (ok, podGone, timeout, broken, brokenBody, aborted, peerTokenRefused)',
  renderer_session_placements_total: 'Session creates placed on another pod, by result (placed, full, timeout: the chosen pod did not answer in time, aborted: the caller hung up)',
  renderer_session_refusals_total: 'Session requests refused by this pod, by HTTP status code',
  renderer_peers_seen: 'Peer addresses the last round asked (until the next round it may count a pod that has just ended)',
  renderer_peers_reachable: 'Of those, the peers that answered /peer/state validly in the last round',
  renderer_draining: '1 while this pod drains after SIGTERM, else 0',
  renderer_chrome_sandbox: '1 when Chrome runs with its sandbox as read from its processes (no --no-sandbox, renderers under a seccomp-bpf filter of their own), else 0',
};

const METRIC_NAME = /^[a-zA-Z_:][a-zA-Z0-9_:]*$/;
const LABEL_NAME = /^[a-zA-Z_][a-zA-Z0-9_]*$/;

const escapeLabelValue = value => String(value).replace(/\\/g, '\\\\').replace(/"/g, '\\"').replace(/\n/g, '\\n');
const escapeHelp = text => String(text).replace(/\\/g, '\\\\').replace(/\n/g, '\\n');

const formatValue = value => {
  if (Number.isNaN(value)) return 'NaN';
  if (value === Infinity) return '+Inf';
  if (value === -Infinity) return '-Inf';
  return String(value);
};

const checkName = name => {
  if (typeof name !== 'string' || !METRIC_NAME.test(name)) throw new Error(`metric name ${JSON.stringify(name)} is not valid`);
};

/**
 * @param {Record<string, string|number>} labels
 * @returns {Array<[string, string]>} Label pairs sorted by name
 */
const normaliseLabels = labels => {
  if (labels === null || typeof labels !== 'object' || Array.isArray(labels)) throw new Error('labels must be an object');
  return Object.entries(labels)
    .map(([labelName, value]) => {
      if (!LABEL_NAME.test(labelName) || labelName.startsWith('__')) throw new Error(`label name ${JSON.stringify(labelName)} is not valid`);
      return [labelName, String(value)];
    })
    .sort(([left], [right]) => (left < right ? -1 : left > right ? 1 : 0));
};

const formatLabels = pairs => (pairs.length === 0 ? '' : `{${pairs.map(([labelName, value]) => `${labelName}="${escapeLabelValue(value)}"`).join(',')}}`);

/**
 * @returns {{
 *   count: (name: string, labels?: Record<string, string|number>, by?: number) => void,
 *   gauge: (name: string, read: () => number | Array<{labels: Record<string, string|number>, value: number}>) => void,
 *   render: () => string,
 * }}
 */
export function createMetrics() {
  /** @type {Map<string, {type: 'counter'|'gauge', series?: Map<string, {pairs: Array<[string, string]>, value: number}>, read?: Function}>} */
  const metrics = new Map();

  const register = (name, type) => {
    checkName(name);
    const existing = metrics.get(name);
    if (existing && existing.type !== type) throw new Error(`metric ${name} is already a ${existing.type}`);
    if (existing) return existing;
    const metric = { type };
    metrics.set(name, metric);
    return metric;
  };

  return {
    /**
     * Adds `by` (default 1) to the counter `name` with these labels; a counter name ends in _total. `by` = 0 declares
     * the series without changing it: call it at start for every known label combination, so a fresh pod shows 0
     * (alerts and rate() see the series before the first event).
     */
    count(name, labels = {}, by = 1) {
      if (typeof name === 'string' && !name.endsWith('_total')) throw new Error(`counter ${name} must end in _total`);
      if (typeof by !== 'number' || !Number.isFinite(by) || by < 0) throw new Error(`a counter only grows: ${by}`);
      const metric = register(name, 'counter');
      metric.series ??= new Map();
      const pairs = normaliseLabels(labels);
      const seriesKey = JSON.stringify(pairs);
      const series = metric.series.get(seriesKey);
      if (series) series.value += by;
      else metric.series.set(seriesKey, { pairs, value: by });
    },
    /** Registers the gauge `name`; `read` is called by render() and answers a number or labelled values. */
    gauge(name, read) {
      if (typeof read !== 'function') throw new Error(`gauge ${name} needs a read function`);
      const metric = register(name, 'gauge');
      metric.read = read;
    },
    /** The page: per metric `# HELP`, `# TYPE` and its samples, in the order the metrics were first used. */
    render() {
      const lines = [];
      for (const [name, metric] of metrics) {
        lines.push(`# HELP ${name} ${escapeHelp(METRIC_HELP[name] ?? `renderer metric ${name}`)}`);
        lines.push(`# TYPE ${name} ${metric.type}`);
        if (metric.type === 'counter') {
          for (const { pairs, value } of metric.series.values()) lines.push(`${name}${formatLabels(pairs)} ${formatValue(value)}`);
          continue;
        }
        const read = metric.read();
        const samples = typeof read === 'number' ? [{ labels: {}, value: read }] : read;
        if (!Array.isArray(samples)) throw new Error(`gauge ${name} answered neither a number nor a list`);
        for (const { labels, value } of samples) lines.push(`${name}${formatLabels(normaliseLabels(labels ?? {}))} ${formatValue(Number(value))}`);
      }
      return lines.length === 0 ? '' : lines.join('\n') + '\n';
    },
  };
}
