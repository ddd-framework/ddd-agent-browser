// Who may read the renderer's own state: GET /metrics (peer port) and the detail of GET /healthz.
//
// /metrics: with RENDER_METRICS_TOKEN set, only a request carrying `Authorization: Bearer <token>` (Prometheus:
// `authorization: {credentials: …}` of the scrape job); without it, only a request from inside the pod (loopback: a
// sidecar, `kubectl exec … curl localhost:8081/metrics`). The metrics name the caller classes and the session load.
//
// /healthz: probes and the PHP deploy check read it without a token, so its public part says only what a caller needs
// (status, contract and Chrome version, role, features, limits, the pod and peer fields); the per-class fields
// (`sessions`, `caps`) and the Chrome sandbox state only reach a caller with a valid X-Render-Token.
import crypto from 'node:crypto';

/** The header Prometheus sends its credentials in */
export const METRICS_AUTHORIZATION_SCHEME = 'Bearer';

/**
 * @param {string|undefined|null} remoteAddress `request.socket.remoteAddress`
 * @returns {boolean} Whether the request came over loopback (from inside the pod)
 */
export const isLoopbackAddress = remoteAddress => {
  const address = String(remoteAddress ?? '').toLowerCase();
  return address === '::1' || /^127\.\d+\.\d+\.\d+$/.test(address) || /^::ffff:127\.\d+\.\d+\.\d+$/.test(address);
};

const digestOf = value => crypto.createHash('sha256').update(String(value)).digest();

/**
 * @param {{token: string}} options token: RENDER_METRICS_TOKEN ('' = unset)
 * @returns {(request: import('node:http').IncomingMessage) => boolean} Whether the request may read /metrics
 */
export const createMetricsAccess = ({ token }) => {
  const tokenDigest = token ? digestOf(token) : null;
  return request => {
    if (!tokenDigest) return isLoopbackAddress(request.socket?.remoteAddress);
    const header = request.headers?.authorization;
    const presented = typeof header === 'string' && header.startsWith(`${METRICS_AUTHORIZATION_SCHEME} `) ? header.slice(METRICS_AUTHORIZATION_SCHEME.length + 1).trim() : '';
    return crypto.timingSafeEqual(digestOf(presented), tokenDigest);
  };
};

/** The /healthz fields only an authenticated caller sees (they name caller classes, the sandbox, proxy and memory state). */
export const PRIVATE_HEALTH_FIELDS = ['sessions', 'caps', 'chromeSandbox', 'chromeSandboxState', 'chromeSandboxRequired', 'egressProxy', 'rendererCaps', 'rendererOomScore'];

/**
 * @param {object} health The full /healthz answer
 * @param {boolean} authenticated Whether the caller presented a valid X-Render-Token
 * @returns {object} The answer for this caller
 */
export const healthViewFor = (health, authenticated) => {
  if (authenticated) return health;
  const view = { ...health };
  for (const field of PRIVATE_HEALTH_FIELDS) delete view[field];
  return view;
};
