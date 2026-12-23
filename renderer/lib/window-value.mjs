// A named value the page writes into a window property (`readWindowValue` of the stateless route): the renderer waits
// until `window[<name>]` is defined, then returns it as JSON text with the image of the same load. Only a property NAME
// comes from the caller, never code: the name is checked against an identifier pattern and read through a fixed
// function. Everything the page returns is foreign: the page may have replaced JSON, setTimeout or the getter, so the
// deadline is kept on this side (each evaluation raced against a timer), the text is parsed and written again here,
// and its size is checked twice (in the page before it travels, here before it is answered).

/** A property name: an identifier of letters, digits, `_` and `$`, not starting with a digit; no dots, brackets or code. */
export const WINDOW_VALUE_NAME_PATTERN = /^[A-Za-z_$][A-Za-z0-9_$]*$/;

/** The longest property name. */
export const WINDOW_VALUE_NAME_MAX_LENGTH = 64;

/** Names that reach the prototype chain or the window's own machinery instead of a page value. */
export const RESERVED_WINDOW_VALUE_NAMES = new Set(['__proto__', 'prototype', 'constructor', 'window', 'self', 'globalThis', 'top', 'parent', 'frames', 'document', 'opener']);

export const WINDOW_VALUE_REASONS = {
  OK: 'OK',
  // the property stayed undefined until the wait ended
  NOT_SET: 'WINDOW_VALUE_NOT_SET',
  // its JSON text is larger than the cap
  TOO_LARGE: 'WINDOW_VALUE_TOO_LARGE',
  // JSON.stringify gave no text (a function, a symbol), threw (a cycle, a BigInt) or gave no JSON
  NOT_SERIALIZABLE: 'WINDOW_VALUE_NOT_SERIALIZABLE',
  // the page did not answer an evaluation in time (a blocked main thread)
  TIMEOUT: 'WINDOW_VALUE_TIMEOUT',
};

/** How often the property is looked for while it is undefined. */
export const WINDOW_VALUE_POLL_MS = 100;

/** The longest one evaluation in the page may take before the read ends as TIMEOUT. */
export const WINDOW_VALUE_EVALUATION_TIMEOUT_MS = 5000;

/**
 * @param {unknown} name
 * @returns {string|null} why the name is refused, null when it is a valid property name
 */
export const findWindowValueNameRefusal = name => {
  if (typeof name !== 'string') return 'readWindowValue must be a property name (a string)';
  if (name.length === 0 || name.length > WINDOW_VALUE_NAME_MAX_LENGTH) return `readWindowValue must have 1 to ${WINDOW_VALUE_NAME_MAX_LENGTH} characters`;
  if (!WINDOW_VALUE_NAME_PATTERN.test(name)) return 'readWindowValue must be one property name of letters, digits, _ and $ (no dots, brackets or code)';
  if (RESERVED_WINDOW_VALUE_NAMES.has(name)) return `readWindowValue cannot name ${name}`;
  return null;
};

const sleep = milliseconds => new Promise(resolve => setTimeout(resolve, milliseconds));

/** A marker for an evaluation that did not answer in time. */
const EVALUATION_TIMED_OUT = Symbol('evaluation timed out');

/**
 * @param {Promise<any>} evaluation
 * @param {number} timeoutMs
 * @returns {Promise<any>} the evaluation's answer, or EVALUATION_TIMED_OUT
 */
const raceEvaluation = async (evaluation, timeoutMs) => {
  let timer = null;
  const timeout = new Promise(resolve => { timer = setTimeout(() => resolve(EVALUATION_TIMED_OUT), timeoutMs); });
  try {
    return await Promise.race([evaluation, timeout]);
  } finally {
    clearTimeout(timer);
  }
};

/** In the page: whether the property is defined (a throwing getter counts as defined: the serialisation then names it). */
const isDefinedInPage = name => {
  try {
    return window[name] !== undefined;
  } catch {
    return true;
  }
};

/** In the page: the property as JSON text, refused in the page when its text is longer than the cap (in UTF-16 units). */
const serialiseInPage = ({ name, maxBytes }) => {
  let json;
  try {
    json = JSON.stringify(window[name]);
  } catch {
    return { state: 'NOT_SERIALIZABLE' };
  }
  if (typeof json !== 'string') return { state: 'NOT_SERIALIZABLE' };
  // UTF-8 never takes fewer bytes than UTF-16 units: a text longer than the cap in units is over it in bytes too
  if (json.length > maxBytes) return { state: 'TOO_LARGE', length: json.length };
  return { state: 'OK', json };
};

/**
 * Waits until `window[name]` is defined, then reads it as JSON.
 *
 * @param {(code: Function, argument: any) => Promise<any>} evaluateInPage evaluates in the page's main world (where the
 *   page's own scripts write)
 * @param {{name: string, timeoutMs: number, maxBytes: number, signal?: AbortSignal, now?: () => number}} options
 * @returns {Promise<{name: string, reason: string, json?: string, bytes?: number, waitedMs: number}>}
 */
export const readWindowValue = async (evaluateInPage, { name, timeoutMs, maxBytes, signal, now = Date.now }) => {
  const startedAt = now();
  const deadline = startedAt + timeoutMs;
  const answer = (reason, fields = {}) => ({ name, reason, ...fields, waitedMs: now() - startedAt });
  for (;;) {
    if (signal?.aborted) return answer(WINDOW_VALUE_REASONS.TIMEOUT);
    const remainingMs = Math.max(1, deadline - now());
    const defined = await raceEvaluation(evaluateInPage(isDefinedInPage, name).catch(() => false), Math.min(WINDOW_VALUE_EVALUATION_TIMEOUT_MS, remainingMs + 1000));
    if (defined === EVALUATION_TIMED_OUT) return answer(WINDOW_VALUE_REASONS.TIMEOUT);
    if (defined === true) break;
    if (now() >= deadline) return answer(WINDOW_VALUE_REASONS.NOT_SET);
    await sleep(Math.min(WINDOW_VALUE_POLL_MS, Math.max(1, deadline - now())));
  }
  const serialised = await raceEvaluation(evaluateInPage(serialiseInPage, { name, maxBytes }).catch(() => ({ state: 'NOT_SERIALIZABLE' })), WINDOW_VALUE_EVALUATION_TIMEOUT_MS);
  if (serialised === EVALUATION_TIMED_OUT) return answer(WINDOW_VALUE_REASONS.TIMEOUT);
  if (!serialised || typeof serialised !== 'object') return answer(WINDOW_VALUE_REASONS.NOT_SERIALIZABLE);
  if (serialised.state === 'TOO_LARGE') return answer(WINDOW_VALUE_REASONS.TOO_LARGE, { maxBytes });
  if (serialised.state !== 'OK' || typeof serialised.json !== 'string') return answer(WINDOW_VALUE_REASONS.NOT_SERIALIZABLE);
  return normaliseWindowValueJson(serialised.json, maxBytes, answer);
};

/**
 * The page's JSON text parsed and written again here (a replaced JSON.stringify may return any text): valid JSON of at
 * most `maxBytes` UTF-8 bytes, else the reason.
 *
 * @param {string} pageJson
 * @param {number} maxBytes
 * @param {(reason: string, fields?: object) => object} answer
 */
export const normaliseWindowValueJson = (pageJson, maxBytes, answer) => {
  if (pageJson.length > maxBytes) return answer(WINDOW_VALUE_REASONS.TOO_LARGE, { maxBytes });
  let json;
  try {
    json = JSON.stringify(JSON.parse(pageJson));
  } catch {
    return answer(WINDOW_VALUE_REASONS.NOT_SERIALIZABLE);
  }
  if (typeof json !== 'string') return answer(WINDOW_VALUE_REASONS.NOT_SERIALIZABLE);
  const bytes = Buffer.byteLength(json, 'utf8');
  if (bytes > maxBytes) return answer(WINDOW_VALUE_REASONS.TOO_LARGE, { maxBytes });
  return answer(WINDOW_VALUE_REASONS.OK, { json, bytes });
};
