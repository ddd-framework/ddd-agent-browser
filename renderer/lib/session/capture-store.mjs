// The bytes of a session's page capture, held until the caller has taken them with the `files` action. Fixed size per
// session (RENDER_CAPTURE_STORE_BYTES): a file that does not fit is not held, the caller fetches it by its URL. One
// capture per session at a time: a new capture replaces the last one, closing the session drops it.
import crypto from 'node:crypto';

const integerFromEnv = (name, fallback) => {
  const value = Number.parseInt(process.env[name] ?? '', 10);
  return Number.isFinite(value) && value > 0 ? value : fallback;
};

/** Bytes one session's capture may hold. */
export const CAPTURE_STORE_BYTES = integerFromEnv('RENDER_CAPTURE_STORE_BYTES', 96_000_000);

/** Raw bytes of one `files` answer (a single larger file goes alone). */
export const FILES_PACKET_BYTES = 8_000_000;

export class CaptureStore {
  /**
   * @param {number} maxBytes
   */
  constructor(maxBytes = CAPTURE_STORE_BYTES) {
    this.maxBytes = maxBytes;
    this.captureId = null;
    this.files = new Map();
    this.heldBytes = 0;
    this.sequence = 0;
  }

  /**
   * Drops the last capture and starts a new one.
   *
   * @returns {string} The new capture id
   */
  begin() {
    this.drop();
    this.captureId = `c${++this.sequence}`;
    return this.captureId;
  }

  /**
   * @param {string} fileId
   * @param {Buffer} bytes
   * @returns {{held: boolean, size: number, sha256: string}}
   */
  hold(fileId, bytes) {
    const sha256 = crypto.createHash('sha256').update(bytes).digest('hex');
    if (this.heldBytes + bytes.length > this.maxBytes) return { held: false, size: bytes.length, sha256 };
    this.files.set(fileId, bytes);
    this.heldBytes += bytes.length;
    return { held: true, size: bytes.length, sha256 };
  }

  /**
   * The next packet of the asked files: at most FILES_PACKET_BYTES, at least one file.
   *
   * @param {string} captureId
   * @param {string[]} fileIds
   * @returns {{reason: string, files?: {fileId: string, size: number, content: string}[], remaining?: string[], missing?: string[]}}
   */
  packet(captureId, fileIds) {
    if (captureId !== this.captureId) return { reason: 'CAPTURE_GONE' };
    const files = [];
    const remaining = [];
    const missing = [];
    let packetBytes = 0;
    for (const fileId of fileIds) {
      const bytes = this.files.get(fileId);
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
    return { reason: 'OK', files, remaining, missing };
  }

  drop() {
    this.files.clear();
    this.heldBytes = 0;
    this.captureId = null;
  }
}
