// The byte and length caps of the renderer that a deployment may change (environment) and a caller may lower per
// request (never raise): one place, so /healthz and the session's `limits` name the values in force.

/**
 * @param {string} name
 * @param {number} fallback
 * @param {Record<string, string|undefined>} env
 * @returns {number} A whole number above 0 from the environment, else the fallback
 */
export const integerFromEnv = (name, fallback, env = process.env) => {
  const value = Number.parseInt(env[name] ?? '', 10);
  return Number.isFinite(value) && value > 0 ? value : fallback;
};

/**
 * @param {Record<string, string|undefined>} env
 * @returns {{assetMaxFileBytes: number, maxTypedChars: number, downloadMaxBytes: number, downloadSessionBytes: number}}
 */
export const readSettings = (env = process.env) => ({
  // one file of an asset export, the logo export or a saved asset (the guarded fetch and the network buffer)
  assetMaxFileBytes: integerFromEnv('RENDER_ASSET_MAX_FILE_BYTES', 25_000_000, env),
  // one text the model types
  maxTypedChars: integerFromEnv('RENDER_MAX_TYPED_CHARS', 200, env),
  // one file a click downloads (50 MiB)
  downloadMaxBytes: integerFromEnv('RENDER_DOWNLOAD_MAX_BYTES', 52_428_800, env),
  // every click download of one session together
  downloadSessionBytes: integerFromEnv('RENDER_DOWNLOAD_SESSION_BYTES', 150_000_000, env),
});

/** The settings of this process. */
export const SETTINGS = readSettings();

/**
 * A cap a caller asked for, never above the deployment's.
 *
 * @param {number|null|undefined} requested
 * @param {number} deploymentCap
 * @returns {number}
 */
export const capRequested = (requested, deploymentCap) => (Number.isInteger(requested) && requested > 0 ? Math.min(requested, deploymentCap) : deploymentCap);
