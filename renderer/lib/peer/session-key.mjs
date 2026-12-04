// Session keys carry the way to the pod that holds the session: `<incarnation>.<secret>`. The incarnation (64 bit, drawn
// at every process start) names the pod and keys the peer table; only the secret (128 bit) makes the key unguessable.
import crypto from 'node:crypto';

export const SESSION_KEY_PATTERN = /^[0-9a-f]{16}\.[0-9a-f]{32}$/;
export const INCARNATION_PATTERN = /^[0-9a-f]{16}$/;
/** Longer strings (or no string) are a malformed request (400); shorter ones that miss the pattern are just gone. */
export const MAX_SESSION_KEY_CHARS = 64;

/** @returns {string} 16 hex characters, new for every process */
export const createIncarnation = () => crypto.randomBytes(8).toString('hex');

/**
 * @param {string} incarnation The own incarnation
 * @returns {string}
 */
export const createSessionKey = incarnation => `${incarnation}.${crypto.randomBytes(16).toString('hex')}`;

/**
 * @param {string} sessionKey
 * @returns {string|null} The incarnation of a well-formed key
 */
export const incarnationOf = sessionKey => (typeof sessionKey === 'string' && SESSION_KEY_PATTERN.test(sessionKey) ? sessionKey.slice(0, 16) : null);

/**
 * Reads only the `sessionKey` of a request body, so a pod can route a request it does not execute.
 *
 * @param {any} body The parsed JSON body
 * @returns {{sessionKey: string|null, incarnation: string|null}} sessionKey null: none sent; incarnation null with a
 *   sessionKey: the key cannot belong to any session
 * @throws {Error} statusCode 400 when sessionKey is no string or longer than 64 characters
 */
export const parseSessionKey = body => {
  if (!body || typeof body !== 'object' || Array.isArray(body)) throw Object.assign(new Error('send a JSON object'), { statusCode: 400 });
  const value = body.sessionKey;
  if (value === undefined || value === null || value === '') return { sessionKey: null, incarnation: null };
  if (typeof value !== 'string' || value.length > MAX_SESSION_KEY_CHARS) throw Object.assign(new Error('sessionKey is not valid'), { statusCode: 400 });
  return { sessionKey: value, incarnation: incarnationOf(value) };
};
