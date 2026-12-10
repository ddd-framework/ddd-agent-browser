// Validation of the session routes' bodies: every field has a type, a range or a fixed set of values. Nothing a caller
// sends reaches the page as code: actions are enums, elements are refs from the last snapshot.
import { ASSET_KINDS } from '../analysis/assets.mjs';
import { CAPTURE_PARTS, DEFAULT_CAPTURE_PARTS, IMAGE_SELECTIONS } from '../analysis/capture-select.mjs';
import { ASSET_LIST_KINDS, ASSET_SAVE_FORMS, DEFAULT_ASSET_PAGE_SIZE, MAX_ASSET_PAGE_SIZE } from '../analysis/asset-list.mjs';
import { MAX_LOGO_CANDIDATES } from '../analysis/logo-select.mjs';
import { DEFAULT_MIN_SIZE, DEFAULT_PICTURE_KINDS, MAX_MARKED_PICTURES, MAX_MIN_SIZE, OCCURRENCE_ID_PATTERN, PICTURE_KINDS, PICTURE_MODES } from '../analysis/picture-context.mjs';
import { MAX_SESSION_KEY_CHARS, SESSION_KEY_PATTERN } from '../peer/session-key.mjs';
import { SETTINGS } from '../settings.mjs';

export const SESSION_ACTIONS = ['open', 'navigate', 'snapshot', 'act', 'screenshot', 'tabs', 'analyse', 'files', 'log', 'close', 'pageSnapshot', 'assets', 'saveAssets', 'logo', 'upload', 'pictures', 'markPictures'];
export const ACT_KINDS = ['click', 'type', 'select', 'press', 'scroll'];
export const KEYS = ['Enter', 'Tab', 'Shift+Tab', 'Escape', 'ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight', 'PageUp', 'PageDown', 'Home', 'End', 'Backspace', 'Delete', 'Space'];
/** One typed text: RENDER_MAX_TYPED_CHARS (200), named in the session's `limits`. */
export const MAX_TYPED_CHARS = SETTINGS.maxTypedChars;

const badRequest = message => Object.assign(new Error(message), { statusCode: 400 });

const choice = (body, field, fallback, choices) => {
  const value = body[field] ?? fallback;
  if (!choices.includes(value)) throw badRequest(`${field} must be one of ${choices.join(', ')}`);
  return value;
};
const integer = (body, field, fallback, minimum, maximum) => {
  const value = body[field] ?? fallback;
  if (value === null) return null;
  if (!Number.isInteger(value) || value < minimum || value > maximum) throw badRequest(`${field} must be a whole number between ${minimum} and ${maximum}`);
  return value;
};
const bool = (body, field, fallback) => {
  const value = body[field] ?? fallback;
  if (typeof value !== 'boolean') throw badRequest(`${field} must be true or false`);
  return value;
};
const optionalString = (body, field, maximum, pattern = null) => {
  const value = body[field];
  if (value === undefined || value === null || value === '') return null;
  if (typeof value !== 'string' || value.length > maximum || (pattern && !pattern.test(value))) throw badRequest(`${field} is not valid`);
  return value;
};

const RELEASE_TOKEN = /^[0-9a-f]{32}$/;
const REF = /^(f\d{1,4})?e\d{1,6}$/;
const TAB = /^t\d{1,4}$/;
const CAPTURE_ID = /^c\d{1,9}$/;
const FILE_ID = /^f\d{1,7}$/;
/** An asset id, or the id of one place of a picture (`a5#2`, from the picture list) */
const ASSET_ID = OCCURRENCE_ID_PATTERN;
const UPLOAD_ID = /^u\d{1,6}$/;
const BASE64 = /^[A-Za-z0-9+/]*={0,2}$/;
/** The bytes one upload call carries (base64 inside the 64 KB JSON body). */
export const UPLOAD_CHUNK_BYTES = 45_000;

/** A byte cap a request may ask for: a whole number of at least 1, or absent (the renderer's cap). */
const byteCap = (body, field) => integer(body, field, null, 1, Number.MAX_SAFE_INTEGER);

const url = (body, field, required) => {
  const value = body[field];
  if (value === undefined || value === null || value === '') {
    if (required) throw badRequest(`${field} is required`);
    return null;
  }
  if (typeof value !== 'string' || value.length > 2048) throw badRequest(`${field} must be a URL of at most 2048 characters`);
  let parsed;
  try {
    parsed = new URL(value);
  } catch {
    throw badRequest(`${field} is not a URL`);
  }
  if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') throw badRequest(`${field} must be http or https`);
  return parsed.href;
};

const openOptions = body => ({
  device: choice(body, 'device', 'desktop', ['desktop', 'mobile']),
  viewportWidth: integer(body, 'viewportWidth', body.device === 'mobile' ? 390 : 1280, 320, SETTINGS.sessionViewportMaxWidth),
  viewportHeight: integer(body, 'viewportHeight', body.device === 'mobile' ? 844 : 800, 320, SETTINGS.sessionViewportMaxHeight),
  cookieBanners: choice(body, 'cookieBanners', 'reject', ['reject', 'hide', 'off']),
  acceptClickDownloads: bool(body, 'acceptClickDownloads', false),
  maxDownloadBytes: byteCap(body, 'maxDownloadBytes'),
  allowFileUploads: bool(body, 'allowFileUploads', false),
});

/**
 * @param {string} action One of SESSION_ACTIONS
 * @param {any} body
 * @returns {object} The normalized request
 */
export const validateSessionRequest = (action, body) => {
  if (!body || typeof body !== 'object' || Array.isArray(body)) throw badRequest('send a JSON object');
  // a key of the right type that misses the pattern is answered SESSION_GONE by the caller of this function (it
  // checks SESSION_KEY_PATTERN before), so here it only has to be a string
  const sessionKey = optionalString(body, 'sessionKey', MAX_SESSION_KEY_CHARS);
  const needsKey = !(action === 'open' || action === 'navigate');
  if (needsKey && !sessionKey) throw badRequest('sessionKey is required');
  if (sessionKey && !SESSION_KEY_PATTERN.test(sessionKey)) throw badRequest('sessionKey is not valid');
  const base = { sessionKey, tab: optionalString(body, 'tab', 6, TAB) };
  switch (action) {
    case 'open':
      return { ...base, ...openOptions(body) };
    case 'navigate':
      return { ...base, ...(sessionKey ? {} : openOptions(body)), url: url(body, 'url', true), newTab: bool(body, 'newTab', false) };
    case 'snapshot':
      return {
        ...base,
        mode: choice(body, 'mode', 'outline', ['outline', 'interactive', 'text']),
        ref: optionalString(body, 'ref', 12, REF),
        find: optionalString(body, 'find', 100) ?? '',
        cursor: integer(body, 'cursor', 0, 0, 1_000_000),
        maxChars: integer(body, 'maxChars', Math.min(SETTINGS.snapshotDefaultChars, SETTINGS.snapshotMaxChars), 500, SETTINGS.snapshotMaxChars),
      };
    case 'act': {
      const kind = choice(body, 'action', null, ACT_KINDS);
      const request = { ...base, action: kind, ref: optionalString(body, 'ref', 12, REF), releaseToken: optionalString(body, 'releaseToken', 32, RELEASE_TOKEN), uploadIds: null };
      if (body.uploadIds !== undefined && body.uploadIds !== null) {
        const uploadIds = body.uploadIds;
        if (kind !== 'click') throw badRequest('uploadIds only go with a click');
        if (!Array.isArray(uploadIds) || uploadIds.length === 0 || uploadIds.length > SETTINGS.uploadMaxFilesPerClick || uploadIds.some(id => typeof id !== 'string' || !UPLOAD_ID.test(id))) throw badRequest(`uploadIds must be 1–${SETTINGS.uploadMaxFilesPerClick} upload ids (u1)`);
        request.uploadIds = [...new Set(uploadIds)];
      }
      if ((kind === 'click' || kind === 'type' || kind === 'select') && !request.ref) throw badRequest(`ref is required for ${kind}`);
      // a click that should download a file: the answer waits for the download to start (a waiting page) and takes a
      // file the click's navigation answered (a PDF the browser shows) as the download
      request.expectDownload = bool(body, 'expectDownload', false);
      if (request.expectDownload && kind !== 'click') throw badRequest('expectDownload only goes with a click');
      if (kind === 'type') {
        if (typeof body.text !== 'string') throw badRequest('text is required for type');
        if (body.text.length > MAX_TYPED_CHARS) throw badRequest(`text must be at most ${MAX_TYPED_CHARS} characters`);
        request.text = body.text;
        request.submit = bool(body, 'submit', false);
      }
      if (kind === 'select') {
        const values = body.values;
        if (!Array.isArray(values) || values.length === 0 || values.length > SETTINGS.selectMaxValues || values.some(value => typeof value !== 'string' || value.length > 200)) throw badRequest(`values must be 1–${SETTINGS.selectMaxValues} option values or labels`);
        request.values = values;
      }
      if (kind === 'press') request.key = choice(body, 'key', null, KEYS);
      if (kind === 'scroll') {
        request.direction = request.ref ? null : choice(body, 'direction', 'down', ['up', 'down', 'top', 'bottom']);
      }
      return request;
    }
    case 'screenshot': {
      const target = choice(body, 'target', 'viewport', ['viewport', 'element', 'fullPage']);
      const request = {
        ...base,
        target,
        ref: optionalString(body, 'ref', 12, REF),
        fromY: integer(body, 'fromY', 0, 0, 200_000),
        height: integer(body, 'height', SETTINGS.screenshotMaxHeight, 100, SETTINGS.screenshotMaxHeight),
        format: choice(body, 'format', SETTINGS.screenshotFormats[0], SETTINGS.screenshotFormats),
        quality: integer(body, 'quality', 80, 0, 100),
        marks: null,
      };
      if (target === 'element' && !request.ref) throw badRequest('ref is required for an element screenshot');
      if (body.marks !== undefined && body.marks !== null) {
        const marks = body.marks;
        if (!Array.isArray(marks) || marks.length === 0 || marks.length > MAX_MARKED_PICTURES || marks.some(mark => typeof mark !== 'string' || !(OCCURRENCE_ID_PATTERN.test(mark) || REF.test(mark)))) throw badRequest(`marks must be 1–${MAX_MARKED_PICTURES} picture ids (a12, a12#2) or refs (e3)`);
        if (target === 'element') throw badRequest('marks go with a viewport or fullPage screenshot');
        request.marks = [...new Set(marks)];
      }
      return request;
    }
    case 'tabs': {
      const tabsAction = choice(body, 'action', 'list', ['list', 'open', 'select', 'close']);
      if ((tabsAction === 'select' || tabsAction === 'close') && !base.tab) throw badRequest(`tab is required for ${tabsAction}`);
      return { ...base, action: tabsAction, url: tabsAction === 'open' ? url(body, 'url', false) : null };
    }
    case 'analyse': {
      const name = choice(body, 'name', null, ['design', 'inspect', 'assets', 'capture']);
      const request = { ...base, name, ref: optionalString(body, 'ref', 12, REF), maxFileBytes: byteCap(body, 'maxFileBytes') };
      if (name === 'inspect' && !request.ref) throw badRequest('ref is required for inspect');
      if (name === 'inspect') {
        const properties = body.properties ?? [];
        if (!Array.isArray(properties) || properties.length > SETTINGS.inspectMaxProperties || properties.some(property => typeof property !== 'string' || !/^-{0,2}[a-z][a-z0-9-]{0,60}$/.test(property))) throw badRequest(`properties must be at most ${SETTINGS.inspectMaxProperties} CSS property names`);
        request.properties = properties;
      }
      if (name === 'assets') {
        const kinds = body.kinds ?? ['stylesheets', 'logo', 'screenshots'];
        if (!Array.isArray(kinds) || kinds.length === 0 || kinds.some(kind => !ASSET_KINDS.includes(kind))) throw badRequest(`kinds must be a list of ${ASSET_KINDS.join(', ')}`);
        request.kinds = [...new Set(kinds)];
      }
      if (name === 'capture') {
        const parts = body.parts ?? DEFAULT_CAPTURE_PARTS;
        if (!Array.isArray(parts) || parts.length === 0 || parts.some(part => !CAPTURE_PARTS.includes(part))) throw badRequest(`parts must be a list of ${CAPTURE_PARTS.join(', ')}`);
        request.parts = [...new Set(parts)];
        request.images = choice(body, 'images', 'content', IMAGE_SELECTIONS);
      }
      return request;
    }
    case 'files': {
      const captureId = optionalString(body, 'captureId', 10, CAPTURE_ID);
      if (!captureId) throw badRequest('captureId is required');
      const fileIds = body.fileIds;
      if (!Array.isArray(fileIds) || fileIds.length === 0 || fileIds.length > SETTINGS.filesMaxIds || fileIds.some(fileId => typeof fileId !== 'string' || !FILE_ID.test(fileId))) throw badRequest('fileIds must be a list of file ids of the capture');
      return { ...base, captureId, fileIds: [...new Set(fileIds)] };
    }
    case 'pageSnapshot':
      return { ...base, maxBytes: byteCap(body, 'maxBytes') };
    case 'assets': {
      const kinds = body.kinds ?? null;
      if (kinds !== null && (!Array.isArray(kinds) || kinds.some(kind => !ASSET_LIST_KINDS.includes(kind)))) throw badRequest(`kinds must be a list of ${ASSET_LIST_KINDS.join(', ')}`);
      return { ...base, kinds: kinds ? [...new Set(kinds)] : null, cursor: integer(body, 'cursor', 0, 0, 1_000_000), limit: integer(body, 'limit', DEFAULT_ASSET_PAGE_SIZE, 1, MAX_ASSET_PAGE_SIZE) };
    }
    case 'saveAssets': {
      const ids = body.ids ?? null;
      if (ids !== null && (!Array.isArray(ids) || ids.length === 0 || ids.length > SETTINGS.saveAssetsMaxIds || ids.some(id => typeof id !== 'string' || !ASSET_ID.test(id)))) throw badRequest(`ids must be 1–${SETTINGS.saveAssetsMaxIds} asset ids (a12)`);
      const request = { ...base, ids: ids ? [...new Set(ids)] : null, ref: optionalString(body, 'ref', 12, REF), form: choice(body, 'form', 'source', ASSET_SAVE_FORMS), maxFileBytes: byteCap(body, 'maxFileBytes') };
      if (!request.ids && !request.ref) throw badRequest('ids or ref is required');
      return request;
    }
    case 'pictures': {
      const kinds = body.kinds ?? DEFAULT_PICTURE_KINDS;
      if (!Array.isArray(kinds) || kinds.length === 0 || kinds.some(kind => !PICTURE_KINDS.includes(kind))) throw badRequest(`kinds must be a list of ${PICTURE_KINDS.join(', ')}`);
      return { ...base, kinds: [...new Set(kinds)], minSize: integer(body, 'minSize', DEFAULT_MIN_SIZE, 0, MAX_MIN_SIZE), ref: optionalString(body, 'ref', 12, REF) };
    }
    case 'markPictures': {
      const ids = body.ids;
      if (!Array.isArray(ids) || ids.length === 0 || ids.length > MAX_MARKED_PICTURES || ids.some(id => typeof id !== 'string' || !OCCURRENCE_ID_PATTERN.test(id))) throw badRequest(`ids must be 1–${MAX_MARKED_PICTURES} picture ids (a12, a12#2)`);
      return { ...base, ids: [...new Set(ids)], picture: choice(body, 'picture', 'sheet', PICTURE_MODES) };
    }
    case 'logo':
      return { ...base, ref: optionalString(body, 'ref', 12, REF), candidate: integer(body, 'candidate', null, 1, MAX_LOGO_CANDIDATES), maxFileBytes: byteCap(body, 'maxFileBytes') };
    case 'upload': {
      const content = body.content;
      if (typeof content !== 'string' || !BASE64.test(content) || content.length > Math.ceil(UPLOAD_CHUNK_BYTES / 3) * 4) throw badRequest(`content must be base64 of at most ${UPLOAD_CHUNK_BYTES} bytes`);
      const uploadId = optionalString(body, 'uploadId', 8, UPLOAD_ID);
      const request = { ...base, uploadId, content, offset: integer(body, 'offset', 0, 0, Number.MAX_SAFE_INTEGER), final: bool(body, 'final', true) };
      if (!uploadId) {
        if (request.offset !== 0) throw badRequest('the first part of an upload starts at offset 0');
        request.name = optionalString(body, 'name', 200);
        if (!request.name || /[\\/\u0000-\u001f\u007f]/.test(request.name)) throw badRequest('name is required: a file name without a path or control characters');
        request.mimeType = optionalString(body, 'mimeType', 100, /^[a-z0-9][a-z0-9!#$&^_.+-]*\/[a-z0-9][a-z0-9!#$&^_.+-]*$/i) ?? 'application/octet-stream';
      }
      return request;
    }
    case 'log':
      return { ...base, since: integer(body, 'since', 0, 0, 1_000_000_000) };
    case 'close':
      return base;
    default:
      throw badRequest(`unknown action ${action}`);
  }
};
