// The limits of the renderer that a deployment may change (environment) and a caller may lower per request (never
// raise): one place, so /healthz and the session's `limits` name the values in force. Every value has a default; an
// unset, empty or invalid variable keeps it. What stays fixed (no setting): the address guard on every hop, http(s)
// only, no typing into password, PIN, TAN, IBAN or card fields or payment frames, declined cookie banners, foreign
// bytes stored and never executed, the decoder limits, service workers blocked (their requests would pass the guard)
// and the 64 KB JSON request body.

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
 * @param {string} name
 * @param {string} fallback
 * @param {string[]} choices
 * @param {Record<string, string|undefined>} env
 * @returns {string} One of the choices from the environment, else the fallback
 */
export const choiceFromEnv = (name, fallback, choices, env = process.env) => {
  const value = (env[name] ?? '').trim();
  return choices.includes(value) ? value : fallback;
};

/**
 * @param {string} name
 * @param {string[]} fallback
 * @param {string[]} allowed
 * @param {Record<string, string|undefined>} env
 * @returns {string[]} The comma-separated allowed values of the variable ("none" = empty), else the fallback
 */
export const listFromEnv = (name, fallback, allowed, env = process.env) => {
  const raw = (env[name] ?? '').trim();
  if (raw === '') return fallback;
  if (raw === 'none') return [];
  const values = [...new Set(raw.split(',').map(value => value.trim()).filter(value => allowed.includes(value)))];
  return values.length ? values : fallback;
};

/** The session actions with a deadline of their own (`RENDER_DEADLINE_<ACTION>_MS`). */
export const ACTION_DEADLINE_DEFAULTS_MS = {
  navigate: 45_000, analyse: 60_000, tabs: 45_000, screenshot: 40_000, files: 60_000, act: 45_000,
  pageSnapshot: 180_000, assets: 60_000, saveAssets: 60_000, logo: 60_000, upload: 30_000, pictures: 60_000, markPictures: 60_000,
};

/** The tallest page a deployment may set (`RENDER_SCREENSHOT_MAX_HEIGHT`): a 1920 px wide page this tall is ~230 MB of pixels. */
export const SCREENSHOT_MAX_HEIGHT_CEILING = 30_000;

/** The longest wait for a window value a deployment may set (`RENDER_WINDOW_VALUE_TIMEOUT_MS`). */
export const WINDOW_VALUE_TIMEOUT_CEILING_MS = 30_000;

/** The largest window value a deployment may set (`RENDER_WINDOW_VALUE_MAX_BYTES`): it travels inside the JSON answer. */
export const WINDOW_VALUE_MAX_BYTES_CEILING = 1_048_576;

/** Permissions a deployment may grant every session (`RENDER_SESSION_PERMISSIONS`). */
export const GRANTABLE_PERMISSIONS = ['geolocation', 'notifications', 'clipboard-read', 'clipboard-write'];

/** @param {string} action */
const deadlineVariable = action => `RENDER_DEADLINE_${action.replace(/([A-Z])/g, '_$1').toUpperCase()}_MS`;

/**
 * @param {Record<string, string|undefined>} env
 */
export const readSettings = (env = process.env) => ({
  // ---- files and bytes
  // one file of an asset export, the logo export or a saved asset (the guarded fetch and the network buffer)
  assetMaxFileBytes: integerFromEnv('RENDER_ASSET_MAX_FILE_BYTES', 25_000_000, env),
  // the asset export (`analyse assets`): stylesheets, font files and all files together
  assetExportMaxStylesheets: integerFromEnv('RENDER_ASSET_EXPORT_MAX_STYLESHEETS', 30, env),
  assetExportMaxFontFiles: integerFromEnv('RENDER_ASSET_EXPORT_MAX_FONT_FILES', 12, env),
  assetExportMaxBytes: integerFromEnv('RENDER_ASSET_EXPORT_MAX_BYTES', 60_000_000, env),
  // the original of a logo and a declared logo (schema.org, og:logo)
  logoMaxOriginalBytes: integerFromEnv('RENDER_LOGO_MAX_ORIGINAL_BYTES', 2_000_000, env),
  logoMaxDeclaredBytes: integerFromEnv('RENDER_LOGO_MAX_DECLARED_BYTES', 2_000_000, env),
  // one answer of the `files` route
  filesPacketBytes: integerFromEnv('RENDER_FILES_PACKET_BYTES', 8_000_000, env),
  // one screenshot (session and stateless)
  screenshotMaxBytes: integerFromEnv('RENDER_SCREENSHOT_MAX_BYTES', 15_000_000, env),
  // the picture list's own time budget inside its deadline (lazy scrolling stops early when it runs short)
  picturesBudgetMs: integerFromEnv('RENDER_PICTURES_BUDGET_MS', 45_000, env),
  // the formats a screenshot may have (png, jpeg)
  screenshotFormats: listFromEnv('RENDER_SCREENSHOT_FORMATS', ['png', 'jpeg'], ['png', 'jpeg'], env),
  // what one stateless page may load
  pageMaxTransferBytes: integerFromEnv('RENDER_PAGE_MAX_TRANSFER_BYTES', 20_000_000, env),
  // ---- typing, downloads, uploads
  // one text the model types
  maxTypedChars: integerFromEnv('RENDER_MAX_TYPED_CHARS', 200, env),
  // one file a click downloads (50 MiB)
  downloadMaxBytes: integerFromEnv('RENDER_DOWNLOAD_MAX_BYTES', 52_428_800, env),
  // every click download of one session together
  downloadSessionBytes: integerFromEnv('RENDER_DOWNLOAD_SESSION_BYTES', 150_000_000, env),
  // how long a click waits for its download to finish
  downloadWaitMs: integerFromEnv('RENDER_DOWNLOAD_WAIT_MS', 30_000, env),
  // how long a click with expectDownload waits for its download to start (a waiting page), capped by the act deadline
  clickDownloadWaitMs: integerFromEnv('RENDER_CLICK_DOWNLOAD_WAIT_MS', 15_000, env),
  // one file handed to a page's file chooser (only in a session opened with allowFileUploads)
  uploadMaxBytes: integerFromEnv('RENDER_UPLOAD_MAX_BYTES', 10_485_760, env),
  // every upload of one session together, and the files one click may choose
  uploadSessionBytes: integerFromEnv('RENDER_UPLOAD_SESSION_BYTES', 52_428_800, env),
  uploadMaxFilesPerClick: integerFromEnv('RENDER_UPLOAD_MAX_FILES_PER_CLICK', 5, env),
  // ---- the session
  sessionMaxTabs: integerFromEnv('RENDER_SESSION_MAX_TABS', 6, env),
  sessionMaxNavigations: integerFromEnv('RENDER_SESSION_MAX_NAVIGATIONS', 200, env),
  sessionMaxTransferBytes: integerFromEnv('RENDER_SESSION_MAX_TRANSFER_BYTES', 500_000_000, env),
  sessionMaxRedirectHops: integerFromEnv('RENDER_SESSION_MAX_REDIRECT_HOPS', 5, env),
  sessionMaxQueuedActions: integerFromEnv('RENDER_SESSION_MAX_QUEUED_ACTIONS', 3, env),
  sessionMaxEvents: integerFromEnv('RENDER_SESSION_MAX_EVENTS', 1000, env),
  sessionNavigationGapMs: integerFromEnv('RENDER_SESSION_NAVIGATION_GAP_MS', 1000, env),
  sessionReleaseTtlMs: integerFromEnv('RENDER_SESSION_RELEASE_TTL_SECONDS', 900, env) * 1000,
  // a JavaScript dialog (alert, confirm, prompt): dismissed or accepted (a submission it starts still needs consent)
  sessionDialogs: choiceFromEnv('RENDER_SESSION_DIALOGS', 'dismiss', ['dismiss', 'accept'], env),
  sessionPermissions: listFromEnv('RENDER_SESSION_PERMISSIONS', [], GRANTABLE_PERMISSIONS, env),
  // ---- views and sizes
  // the longest text snapshot a caller may ask for (`maxChars`), and the default
  snapshotMaxChars: integerFromEnv('RENDER_SNAPSHOT_MAX_CHARS', 60_000, env),
  snapshotDefaultChars: integerFromEnv('RENDER_SNAPSHOT_DEFAULT_CHARS', 6000, env),
  // the session viewport a caller may ask for
  sessionViewportMaxWidth: integerFromEnv('RENDER_SESSION_VIEWPORT_MAX_WIDTH', 1920, env),
  sessionViewportMaxHeight: integerFromEnv('RENDER_SESSION_VIEWPORT_MAX_HEIGHT', 2000, env),
  // the height of one screenshot (session) and of a stateless page (maxPageHeight)
  screenshotMaxHeight: Math.min(integerFromEnv('RENDER_SCREENSHOT_MAX_HEIGHT', 20_000, env), SCREENSHOT_MAX_HEIGHT_CEILING),
  // the stateless route's `readWindowValue`: how long the renderer waits for the property, and its largest JSON text
  // (UTF-8 bytes); a request's readWindowValueTimeoutMs / readWindowValueMaxBytes may ask for less
  windowValueTimeoutMs: Math.min(integerFromEnv('RENDER_WINDOW_VALUE_TIMEOUT_MS', 10_000, env), WINDOW_VALUE_TIMEOUT_CEILING_MS),
  windowValueMaxBytes: Math.min(integerFromEnv('RENDER_WINDOW_VALUE_MAX_BYTES', 262_144, env), WINDOW_VALUE_MAX_BYTES_CEILING),
  // the stateless route: viewport and density a caller may ask for
  pageViewportMaxWidth: integerFromEnv('RENDER_PAGE_VIEWPORT_MAX_WIDTH', 1920, env),
  pageViewportMaxHeight: integerFromEnv('RENDER_PAGE_VIEWPORT_MAX_HEIGHT', 8000, env),
  pageMaxDensity: integerFromEnv('RENDER_PAGE_MAX_DENSITY', 3, env),
  // ---- counts of one request
  selectMaxValues: integerFromEnv('RENDER_SELECT_MAX_VALUES', 20, env),
  inspectMaxProperties: integerFromEnv('RENDER_INSPECT_MAX_PROPERTIES', 40, env),
  filesMaxIds: integerFromEnv('RENDER_FILES_MAX_IDS', 5000, env),
  saveAssetsMaxIds: integerFromEnv('RENDER_SAVE_ASSETS_MAX_IDS', 20, env),
  // ---- time
  // one element action (click, fill, select) and the cookie banner after a navigation
  elementActionTimeoutMs: integerFromEnv('RENDER_ELEMENT_ACTION_TIMEOUT_MS', 10_000, env),
  consentBudgetMs: integerFromEnv('RENDER_CONSENT_BUDGET_MS', 4000, env),
  networkIdleMs: integerFromEnv('RENDER_NETWORK_IDLE_MS', 500, env),
  // a page capture (analyse capture) scrolls the whole page
  captureDeadlineMs: integerFromEnv('RENDER_DEADLINE_CAPTURE_MS', 180_000, env),
  // the deadline of each session action
  actionDeadlinesMs: Object.fromEntries(Object.entries(ACTION_DEADLINE_DEFAULTS_MS)
    .map(([action, fallback]) => [action, integerFromEnv(deadlineVariable(action), fallback, env)])),
  // the whole file of one download stream (`POST /browser/fetch`); a request's `maxBytes` may ask for less (50 MiB)
  fetchMaxBytes: integerFromEnv('RENDER_FETCH_MAX_BYTES', 52_428_800, env),
  // the guarded fetch of single files (assets, logo)
  fetchTimeoutMs: integerFromEnv('RENDER_FETCH_TIMEOUT_MS', 20_000, env),
  fetchMaxRedirects: integerFromEnv('RENDER_FETCH_MAX_REDIRECTS', 5, env),
});

/** The settings of this process. */
export const SETTINGS = readSettings();

/**
 * The limits in force, as /healthz names them.
 *
 * @param {ReturnType<typeof readSettings>} settings
 */
export const settingsView = (settings = SETTINGS) => ({
  assetMaxFileBytes: settings.assetMaxFileBytes,
  maxTypedChars: settings.maxTypedChars,
  downloadMaxBytes: settings.downloadMaxBytes,
  downloadSessionBytes: settings.downloadSessionBytes,
  fetchMaxBytes: settings.fetchMaxBytes,
  uploadMaxBytes: settings.uploadMaxBytes,
  uploadSessionBytes: settings.uploadSessionBytes,
  uploadMaxFilesPerClick: settings.uploadMaxFilesPerClick,
  maxTabs: settings.sessionMaxTabs,
  maxNavigations: settings.sessionMaxNavigations,
  maxTransferBytes: settings.sessionMaxTransferBytes,
  snapshotMaxChars: settings.snapshotMaxChars,
  screenshotMaxBytes: settings.screenshotMaxBytes,
  screenshotFormats: settings.screenshotFormats,
  filesPacketBytes: settings.filesPacketBytes,
  screenshotMaxHeight: settings.screenshotMaxHeight,
  windowValueTimeoutMs: settings.windowValueTimeoutMs,
  windowValueMaxBytes: settings.windowValueMaxBytes,
});

/**
 * A cap a caller asked for, never above the deployment's.
 *
 * @param {number|null|undefined} requested
 * @param {number} deploymentCap
 * @returns {number}
 */
export const capRequested = (requested, deploymentCap) => (Number.isInteger(requested) && requested > 0 ? Math.min(requested, deploymentCap) : deploymentCap);
