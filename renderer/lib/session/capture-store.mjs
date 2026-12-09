// The bytes a session made or read for its caller, held until the caller has taken them with the `files` action. Fixed
// size per session (RENDER_CAPTURE_STORE_BYTES) over every capture together: a file that does not fit is not held.
// Captures have a kind:
//   - `page` (the `capture` analysis, `pageSnapshot`): a new one replaces the last page capture;
//   - `save` (`saveAssets`, the logo candidates and the chosen logo): a new one replaces the last save;
//   - `download` (a file a click downloaded): one capture per download, kept until its file was delivered once.
// Closing the session drops everything.
import crypto from 'node:crypto';
import { SETTINGS, integerFromEnv } from '../settings.mjs';

/** Bytes one session's captures may hold together. */
export const CAPTURE_STORE_BYTES = integerFromEnv('RENDER_CAPTURE_STORE_BYTES', 96_000_000);

/** Raw bytes of one `files` answer (a single larger file goes alone). */
export const FILES_PACKET_BYTES = SETTINGS.filesPacketBytes;

/** Kinds of which only the newest capture is kept. */
const REPLACED_KINDS = new Set(['page', 'save']);

export class CaptureStore {
  /**
   * @param {number} maxBytes
   */
  constructor(maxBytes = CAPTURE_STORE_BYTES) {
    this.maxBytes = maxBytes;
    /** @type {Map<string, {kind: string, files: Map<string, Buffer>}>} */
    this.captures = new Map();
    this.captureId = null;
    this.heldBytes = 0;
    this.sequence = 0;
  }

  /**
   * Starts a new capture; one of kind `page` or `save` replaces the last one of its kind.
   *
   * @param {'page'|'save'|'download'} kind
   * @returns {string} The new capture id
   */
  begin(kind = 'page') {
    if (REPLACED_KINDS.has(kind)) {
      for (const [captureId, capture] of this.captures) if (capture.kind === kind) this.dropCapture(captureId);
    }
    const captureId = `c${++this.sequence}`;
    this.captures.set(captureId, { kind, files: new Map() });
    if (kind === 'page') this.captureId = captureId;
    return captureId;
  }

  /** @returns {number} Bytes still free in the store */
  get freeBytes() {
    return Math.max(0, this.maxBytes - this.heldBytes);
  }

  /**
   * @param {string} fileId
   * @param {Buffer} bytes
   * @param {string|null} captureId The capture to hold it in (default: the last page capture)
   * @returns {{held: boolean, size: number, sha256: string}}
   */
  hold(fileId, bytes, captureId = null) {
    const sha256 = crypto.createHash('sha256').update(bytes).digest('hex');
    const capture = this.captures.get(captureId ?? this.captureId);
    if (!capture || this.heldBytes + bytes.length > this.maxBytes) return { held: false, size: bytes.length, sha256 };
    capture.files.set(fileId, bytes);
    this.heldBytes += bytes.length;
    return { held: true, size: bytes.length, sha256 };
  }

  /**
   * The next packet of the asked files: at most FILES_PACKET_BYTES, at least one file. A download's file is released
   * once delivered.
   *
   * @param {string} captureId
   * @param {string[]} fileIds
   * @returns {{reason: string, files?: {fileId: string, size: number, content: string}[], remaining?: string[], missing?: string[]}}
   */
  packet(captureId, fileIds) {
    const capture = this.captures.get(captureId);
    if (!capture) return { reason: 'CAPTURE_GONE' };
    const files = [];
    const remaining = [];
    const missing = [];
    let packetBytes = 0;
    for (const fileId of fileIds) {
      const bytes = capture.files.get(fileId);
      if (!bytes) {
        missing.push(fileId);
        continue;
      }
      if (files.length > 0 && packetBytes + bytes.length > FILES_PACKET_BYTES) {
        remaining.push(fileId);
        continue;
      }
      files.push({ fileId, size: bytes.length, content: bytes.toString('base64') });
      packetBytes += bytes.length;
    }
    if (capture.kind === 'download') {
      for (const file of files) {
        capture.files.delete(file.fileId);
        this.heldBytes -= file.size;
      }
      if (capture.files.size === 0) this.captures.delete(captureId);
    }
    return { reason: 'OK', files, remaining, missing };
  }

  /**
   * @param {string} captureId
   */
  dropCapture(captureId) {
    const capture = this.captures.get(captureId);
    if (!capture) return;
    for (const bytes of capture.files.values()) this.heldBytes -= bytes.length;
    this.captures.delete(captureId);
    if (this.captureId === captureId) this.captureId = null;
  }

  drop() {
    this.captures.clear();
    this.heldBytes = 0;
    this.captureId = null;
  }
}
