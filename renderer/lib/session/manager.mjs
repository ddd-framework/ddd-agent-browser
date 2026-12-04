// The open sessions of the process, filed under the caller class that opened them: a key is found only together with
// its class, so one caller (a dev workspace) can never address another's (production) session. Limits per class, idle
// close, maximum age. Keys start with the incarnation of this process (lib/peer/session-key.mjs).
import { BrowserSession, SESSION_LIMITS } from './session.mjs';
import { createSessionKey } from '../peer/session-key.mjs';

const TOMBSTONE_MS = 60 * 60_000;
const MINIMUM_IDLE_SECONDS = 30;
const IDLE_WITH_CONSENT_SECONDS = 900;

const secondsFromEnv = (env, name, fallback) => {
  const raw = env[name];
  if (raw === undefined || raw === '') return fallback;
  if (!/^\d+$/.test(raw.trim())) throw new Error(`${name} must be a whole number of seconds, not ${JSON.stringify(raw)}`);
  return Number.parseInt(raw, 10);
};

/**
 * The session times from RENDER_SESSION_IDLE_SECONDS (300, at least 30) and RENDER_SESSION_MAX_SECONDS (1800, at
 * least the idle time). With a pending release the idle time is max(idle, 900 s).
 *
 * @param {Record<string, string|undefined>} env
 * @returns {object} SESSION_LIMITS with the times of the environment
 * @throws {Error} A value out of range stops the start (no silent correction)
 */
export const sessionLimitsFromEnv = (env = process.env) => {
  const idleSeconds = secondsFromEnv(env, 'RENDER_SESSION_IDLE_SECONDS', SESSION_LIMITS.idleMs / 1000);
  const maxSeconds = secondsFromEnv(env, 'RENDER_SESSION_MAX_SECONDS', SESSION_LIMITS.maxAgeMs / 1000);
  if (idleSeconds < MINIMUM_IDLE_SECONDS) throw new Error(`RENDER_SESSION_IDLE_SECONDS must be at least ${MINIMUM_IDLE_SECONDS}, not ${idleSeconds}`);
  if (maxSeconds < idleSeconds) throw new Error(`RENDER_SESSION_MAX_SECONDS (${maxSeconds}) must be at least RENDER_SESSION_IDLE_SECONDS (${idleSeconds})`);
  return {
    ...SESSION_LIMITS,
    idleMs: idleSeconds * 1000,
    idleWithConsentMs: Math.max(idleSeconds, IDLE_WITH_CONSENT_SECONDS) * 1000,
    maxAgeMs: maxSeconds * 1000,
  };
};

export class SessionManager {
  /**
   * @param {{incarnation: string, getBrowser: () => import('playwright-core').Browser, maxSessionsFor: (callerClass: string) => number, log: Function, limits?: object, createSession?: (setup: object) => BrowserSession}} setup
   *   createSession: the session factory (tests start the server with a stand-in that needs no Chrome)
   */
  constructor({ incarnation, getBrowser, maxSessionsFor, log, limits = SESSION_LIMITS, createSession = setup => new BrowserSession(setup) }) {
    this.incarnation = incarnation;
    this.createSession = createSession;
    this.getBrowser = getBrowser;
    this.maxSessionsFor = maxSessionsFor;
    this.log = log;
    this.limits = limits;
    this.sessions = new Map();
    this.tombstones = new Map();
    this.sweeper = setInterval(() => void this.sweep(), 15_000);
    this.sweeper.unref();
  }

  static id(callerClass, key) {
    return `${callerClass}\n${key}`;
  }

  countFor(callerClass) {
    let count = 0;
    for (const session of this.sessions.values()) if (session.callerClass === callerClass && !session.isClosed) count++;
    return count;
  }

  /**
   * @param {string} callerClass
   * @returns {boolean}
   */
  hasRoomFor(callerClass) {
    return this.countFor(callerClass) < this.maxSessionsFor(callerClass);
  }

  /** @returns {number} Open sessions of every class */
  countOpen() {
    let count = 0;
    for (const session of this.sessions.values()) if (!session.isClosed) count++;
    return count;
  }

  /**
   * @param {string} callerClass
   * @param {object} options device, viewport, cookieBanners
   * @returns {Promise<BrowserSession>}
   */
  async open(callerClass, options) {
    // check and entry run before the first await: two creates racing for the last place cannot both get it
    if (!this.hasRoomFor(callerClass)) {
      const maximum = this.maxSessionsFor(callerClass);
      throw Object.assign(new Error(`all ${maximum} sessions of this caller are open; close one or retry later`), { statusCode: 429, retryAfter: 60 });
    }
    const maximum = this.maxSessionsFor(callerClass);
    const key = createSessionKey(this.incarnation);
    const session = this.createSession({ key, callerClass, browser: this.getBrowser(), options, log: this.log, limits: this.limits });
    const id = SessionManager.id(callerClass, key);
    this.sessions.set(id, session);
    try {
      await session.start();
    } catch (error) {
      this.sessions.delete(id);
      await session.close('startFailed');
      throw error;
    }
    this.log('info', 'session opened', { callerClass, open: this.countFor(callerClass), maximum });
    return session;
  }

  /**
   * @param {string} callerClass
   * @param {string} key
   * @returns {{session: BrowserSession|null, cause: string|null}}
   */
  get(callerClass, key) {
    const id = SessionManager.id(callerClass, key);
    const session = this.sessions.get(id);
    if (session && !session.isClosed) return { session, cause: null };
    if (session) this.forget(id, session.closed?.cause ?? 'closed');
    return { session: null, cause: this.tombstones.get(id)?.cause ?? null };
  }

  forget(id, cause) {
    this.sessions.delete(id);
    this.tombstones.set(id, { cause, at: Date.now() });
  }

  async closeSession(session, cause) {
    await session.close(cause);
    this.forget(SessionManager.id(session.callerClass, session.key), cause);
  }

  async sweep(now = Date.now()) {
    for (const [id, session] of this.sessions) {
      if (session.isClosed) {
        this.forget(id, session.closed.cause);
        continue;
      }
      if (session.queued > 0) continue;
      const idleLimit = session.consentPending ? this.limits.idleWithConsentMs : this.limits.idleMs;
      if (now - session.createdAt > this.limits.maxAgeMs) await this.closeSession(session, 'maxAge');
      else if (now - session.lastActivity > idleLimit) await this.closeSession(session, 'idle');
    }
    for (const [id, tombstone] of this.tombstones) if (now - tombstone.at > TOMBSTONE_MS) this.tombstones.delete(id);
  }

  async closeAll(cause) {
    for (const session of this.sessions.values()) await session.close(cause);
    this.sessions.clear();
    clearInterval(this.sweeper);
  }

  /**
   * @returns {Record<string, number>} Open sessions per caller class
   */
  openByClass() {
    const counts = {};
    for (const session of this.sessions.values()) if (!session.isClosed) counts[session.callerClass] = (counts[session.callerClass] ?? 0) + 1;
    return counts;
  }
}
