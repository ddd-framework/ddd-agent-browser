// The render job as the calling application sends it (already validated there); checked again here so a wrong caller
// gets a 400 instead of a strange render.
import { SETTINGS } from './settings.mjs';
import { findWindowValueNameRefusal } from './window-value.mjs';
import { OWN_PAGE_TOKEN_MAX_LENGTH } from './own-page.mjs';

const badRequest = message => Object.assign(new Error(message), { statusCode: 400 });

const integerInRange = (body, field, fallback, minimum, maximum) => {
  const value = body[field] ?? fallback;
  if (!Number.isInteger(value) || value < minimum || value > maximum) throw badRequest(`${field} must be a whole number between ${minimum} and ${maximum}`);
  return value;
};

const numberInRange = (body, field, fallback, minimum, maximum) => {
  const value = body[field] ?? fallback;
  if (typeof value !== 'number' || !Number.isFinite(value) || value < minimum || value > maximum) throw badRequest(`${field} must be a number between ${minimum} and ${maximum}`);
  return value;
};

const booleanField = (body, field, fallback) => {
  const value = body[field] ?? fallback;
  if (typeof value !== 'boolean') throw badRequest(`${field} must be true or false`);
  return value;
};

const choiceField = (body, field, fallback, choices) => {
  const value = body[field] ?? fallback;
  if (!choices.includes(value)) throw badRequest(`${field} must be one of ${choices.join(', ')}`);
  return value;
};

/**
 * @param {any} body The JSON body
 * @returns {object} The normalized job
 */
export const validateScreenshotJob = body => {
  if (!body || typeof body !== 'object' || Array.isArray(body)) throw badRequest('send a JSON object');
  if (typeof body.url !== 'string' || body.url === '' || body.url.length > 2048) throw badRequest('url is required (at most 2048 characters)');
  // only http(s) at intake: no file:, data:, javascript:, chrome:, ws: or view-source: page is ever opened
  let parsedUrl;
  try {
    parsedUrl = new URL(body.url);
  } catch {
    throw badRequest('url is not a URL');
  }
  if (parsedUrl.protocol !== 'http:' && parsedUrl.protocol !== 'https:') throw badRequest('url must be http or https');
  const job = {
    url: parsedUrl.href,
    device: choiceField(body, 'device', 'desktop', ['desktop', 'mobile']),
    viewportWidth: integerInRange(body, 'viewportWidth', 1024, 320, SETTINGS.pageViewportMaxWidth),
    viewportHeight: integerInRange(body, 'viewportHeight', 768, 320, SETTINGS.pageViewportMaxHeight),
    fullPage: booleanField(body, 'fullPage', false),
    maxPageHeight: integerInRange(body, 'maxPageHeight', Math.min(20000, SETTINGS.screenshotMaxHeight), 1000, SETTINGS.screenshotMaxHeight),
    format: choiceField(body, 'format', SETTINGS.screenshotFormats[0], SETTINGS.screenshotFormats),
    quality: integerInRange(body, 'quality', 80, 0, 100),
    density: integerInRange(body, 'density', 1, 1, SETTINGS.pageMaxDensity),
    waitUntil: choiceField(body, 'waitUntil', 'domcontentloaded', ['domcontentloaded', 'load', 'networkidle0', 'networkidle2']),
    minWaitSeconds: numberInRange(body, 'minWaitSeconds', 2, 0, 10),
    domTimeoutSeconds: integerInRange(body, 'domTimeoutSeconds', 20, 5, 45),
    javascriptEnabled: booleanField(body, 'javascriptEnabled', true),
    redirectEnabled: booleanField(body, 'redirectEnabled', true),
    maxRedirectHops: integerInRange(body, 'maxRedirectHops', 5, 0, 10),
    omitBackground: booleanField(body, 'omitBackground', false),
    cookieBanners: choiceField(body, 'cookieBanners', 'reject', ['reject', 'hide', 'off']),
    // measurement only (measure/measure.mjs): auto = Chrome, Camoufox once after a challenge
    engine: choiceField(body, 'engine', 'auto', ['auto', 'chrome', 'camoufox']),
    waitForSelector: null,
    // a window property read from the same load as the image (lib/window-value.mjs): its name only, never code
    readWindowValue: null,
    readWindowValueTimeoutMs: SETTINGS.windowValueTimeoutMs,
    readWindowValueMaxBytes: SETTINGS.windowValueMaxBytes,
    // an own page of the host on a non-public host (lib/own-page.mjs): the backend's signed purpose token
    ownPageToken: null,
  };
  if (body.readWindowValue !== undefined && body.readWindowValue !== null) {
    const refusal = findWindowValueNameRefusal(body.readWindowValue);
    if (refusal !== null) throw badRequest(refusal);
    job.readWindowValue = body.readWindowValue;
  }
  // a caller may ask for less than the deployment's wait and size, never for more
  job.readWindowValueTimeoutMs = integerInRange(body, 'readWindowValueTimeoutMs', SETTINGS.windowValueTimeoutMs, 100, SETTINGS.windowValueTimeoutMs);
  job.readWindowValueMaxBytes = integerInRange(body, 'readWindowValueMaxBytes', SETTINGS.windowValueMaxBytes, 1, SETTINGS.windowValueMaxBytes);
  if (body.ownPageToken !== undefined && body.ownPageToken !== null) {
    if (typeof body.ownPageToken !== 'string' || body.ownPageToken === '' || body.ownPageToken.length > OWN_PAGE_TOKEN_MAX_LENGTH) {
      throw badRequest(`ownPageToken must be a token of at most ${OWN_PAGE_TOKEN_MAX_LENGTH} characters`);
    }
    job.ownPageToken = body.ownPageToken;
    // an own page renders in Chrome only (Camoufox has no per-hop guard)
    if (job.engine === 'camoufox') throw badRequest('ownPageToken renders in Chrome only (engine auto or chrome)');
  }
  if (body.waitForSelector !== undefined && body.waitForSelector !== null) {
    if (typeof body.waitForSelector !== 'string' || body.waitForSelector.length > 200) throw badRequest('waitForSelector must be a CSS selector of at most 200 characters');
    job.waitForSelector = body.waitForSelector;
  }
  return job;
};
