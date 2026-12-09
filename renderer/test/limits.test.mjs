// Unit tests of the configurable limits (lib/settings.mjs: each from the environment, today's value or the new default
// otherwise) and of file uploads into a page's file chooser (a session opened with allowFileUploads; refused and named
// otherwise). `npm test`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { ACTION_DEADLINE_DEFAULTS_MS, GRANTABLE_PERMISSIONS, readSettings, settingsView } from '../lib/settings.mjs';
import { UPLOAD_CHUNK_BYTES, validateSessionRequest } from '../lib/session/requests.mjs';
import { BrowserSession } from '../lib/session/session.mjs';

const KEY = '0123456789abcdef.0123456789abcdef0123456789abcdef';

test('limits: new defaults for tabs, navigations, transfer and snapshot length; the rest keeps its former value', () => {
  const settings = readSettings({});
  assert.equal(settings.sessionMaxTabs, 6);
  assert.equal(settings.sessionMaxNavigations, 200);
  assert.equal(settings.sessionMaxTransferBytes, 500_000_000);
  assert.equal(settings.snapshotMaxChars, 60_000);
  assert.equal(settings.snapshotDefaultChars, 6000);
  assert.equal(settings.sessionMaxQueuedActions, 3);
  assert.equal(settings.sessionMaxRedirectHops, 5);
  assert.equal(settings.screenshotMaxBytes, 15_000_000);
  assert.equal(settings.pageMaxTransferBytes, 20_000_000);
  assert.equal(settings.screenshotMaxHeight, 20_000);
  assert.equal(settings.sessionViewportMaxWidth, 1920);
  assert.equal(settings.sessionViewportMaxHeight, 2000);
  assert.equal(settings.pageViewportMaxHeight, 8000);
  assert.equal(settings.pageMaxDensity, 3);
  assert.equal(settings.elementActionTimeoutMs, 10_000);
  assert.equal(settings.consentBudgetMs, 4000);
  assert.equal(settings.captureDeadlineMs, 180_000);
  assert.deepEqual(settings.actionDeadlinesMs, ACTION_DEADLINE_DEFAULTS_MS);
  assert.equal(settings.selectMaxValues, 20);
  assert.equal(settings.inspectMaxProperties, 40);
  assert.equal(settings.filesMaxIds, 5000);
  assert.equal(settings.saveAssetsMaxIds, 20);
  assert.equal(settings.assetExportMaxStylesheets, 30);
  assert.equal(settings.assetExportMaxFontFiles, 12);
  assert.equal(settings.assetExportMaxBytes, 60_000_000);
  assert.equal(settings.logoMaxOriginalBytes, 2_000_000);
  assert.equal(settings.filesPacketBytes, 8_000_000);
  assert.equal(settings.sessionDialogs, 'dismiss');
  assert.deepEqual(settings.sessionPermissions, []);
  assert.deepEqual(settings.screenshotFormats, ['png', 'jpeg']);
  assert.equal(settings.uploadMaxBytes, 10_485_760);
  assert.equal(settingsView(settings).maxTabs, 6, '/healthz names the limits in force');
});

test('limits: each from its variable; invalid values keep the default; permissions only from the allow-list', () => {
  const settings = readSettings({
    RENDER_SESSION_MAX_TABS: '3', RENDER_SNAPSHOT_MAX_CHARS: '20000', RENDER_DEADLINE_PAGE_SNAPSHOT_MS: '240000',
    RENDER_SESSION_DIALOGS: 'accept', RENDER_SESSION_PERMISSIONS: 'geolocation, camera, clipboard-read',
    RENDER_SCREENSHOT_FORMATS: 'jpeg', RENDER_SESSION_MAX_NAVIGATIONS: '-4', RENDER_PAGE_MAX_DENSITY: 'two',
  });
  assert.equal(settings.sessionMaxTabs, 3);
  assert.equal(settings.snapshotMaxChars, 20_000);
  assert.equal(settings.actionDeadlinesMs.pageSnapshot, 240_000);
  assert.equal(settings.actionDeadlinesMs.navigate, 45_000);
  assert.equal(settings.sessionDialogs, 'accept');
  assert.deepEqual(settings.sessionPermissions, ['geolocation', 'clipboard-read'], 'camera is not grantable');
  assert.ok(!GRANTABLE_PERMISSIONS.includes('camera'));
  assert.deepEqual(settings.screenshotFormats, ['jpeg']);
  assert.equal(settings.sessionMaxNavigations, 200);
  assert.equal(settings.pageMaxDensity, 3);
  assert.deepEqual(readSettings({ RENDER_SESSION_PERMISSIONS: 'none' }).sessionPermissions, []);
});

test('a snapshot may ask for up to RENDER_SNAPSHOT_MAX_CHARS characters', () => {
  assert.equal(validateSessionRequest('snapshot', { sessionKey: KEY, maxChars: 60_000 }).maxChars, 60_000);
  assert.equal(validateSessionRequest('snapshot', { sessionKey: KEY }).maxChars, 6000);
  assert.throws(() => validateSessionRequest('snapshot', { sessionKey: KEY, maxChars: 60_001 }), /maxChars/);
});

test('upload requests: a named first part, later parts by id and offset, at most one chunk, ids only on a click', () => {
  const first = validateSessionRequest('upload', { sessionKey: KEY, name: 'antrag.pdf', mimeType: 'application/pdf', content: 'JVBERg==', final: false });
  assert.equal(first.name, 'antrag.pdf');
  assert.equal(first.final, false);
  const next = validateSessionRequest('upload', { sessionKey: KEY, uploadId: 'u1', offset: 4, content: 'eA==' });
  assert.equal(next.uploadId, 'u1');
  assert.throws(() => validateSessionRequest('upload', { sessionKey: KEY, name: 'a/b.pdf', content: '' }), /name/);
  assert.throws(() => validateSessionRequest('upload', { sessionKey: KEY, name: 'x.pdf', content: 'A'.repeat(Math.ceil(UPLOAD_CHUNK_BYTES / 3) * 4 + 4) }), /content/);
  assert.throws(() => validateSessionRequest('upload', { sessionKey: KEY, name: 'x.pdf', content: 'not base64!' }), /content/);
  assert.deepEqual(validateSessionRequest('act', { sessionKey: KEY, action: 'click', ref: 'e3', uploadIds: ['u1', 'u1'] }).uploadIds, ['u1']);
  assert.throws(() => validateSessionRequest('act', { sessionKey: KEY, action: 'type', ref: 'e3', text: 'abc', uploadIds: ['u1'] }), /only go with a click/);
  assert.equal(validateSessionRequest('open', {}).allowFileUploads, false, 'off unless the host says so');
});

const newSession = allowFileUploads => new BrowserSession({ key: KEY, callerClass: 'PROD', browser: null, options: { allowFileUploads }, log: () => {} });

test('uploads: refused and named in a session without allowFileUploads; nothing is stored', () => {
  const session = newSession(false);
  const answer = session.uploadAction({ uploadId: null, name: 'a.pdf', mimeType: 'application/pdf', content: 'JVBERg==', offset: 0, final: true });
  assert.equal(answer.reason, 'UPLOADS_OFF');
  assert.equal(session.uploads.size, 0);
  assert.equal(session.uploadRefusal(['u1']).reason, 'UPLOADS_OFF');
  assert.equal(session.limitsView().allowFileUploads, false);
});

test('uploads: parts join at their offset; the chooser of the click gets the bytes and the name counts as typed text', async () => {
  const session = newSession(true);
  const first = session.uploadAction({ uploadId: null, name: 'antrag.pdf', mimeType: 'application/pdf', content: Buffer.from('%PDF').toString('base64'), offset: 0, final: false });
  assert.equal(first.reason, 'OK');
  assert.equal(first.uploadId, 'u1');
  assert.equal(session.uploadRefusal(['u1']).reason, 'UPLOAD_UNKNOWN', 'not complete yet');
  assert.equal(session.uploadAction({ uploadId: 'u1', content: 'eA==', offset: 3, final: true }).reason, 'UPLOAD_OFFSET');
  assert.equal(session.uploadAction({ uploadId: 'u1', content: Buffer.from('-1.4').toString('base64'), offset: 4, final: true }).complete, true);
  assert.equal(session.uploadRefusal(['u1']), null);

  let chosenFiles = null;
  const chooser = { isMultiple: () => false, setFiles: async files => { chosenFiles = files; } };
  session.uploadsForClick = [session.uploads.get('u1')];
  const filled = await session.onFileChooser('t1', chooser);
  assert.equal(filled.state, 'filled');
  assert.equal(chosenFiles[0].buffer.toString(), '%PDF-1.4');
  assert.equal(chosenFiles[0].name, 'antrag.pdf');
  assert.ok(session.typedTexts.has('antrag.pdf'), 'a request carrying the file name needs the operator\'s yes');

  session.uploadsForClick = null;
  const refused = await session.onFileChooser('t1', chooser);
  assert.equal(refused.state, 'refused');
  assert.equal(refused.reason, 'NO_FILES');
});

test('paused requests: a handler that throws never leaves the request paused; the request stage fails closed, a response at its headers goes on', async () => {
  const logged = [];
  const session = new BrowserSession({ key: KEY, callerClass: 'PROD', browser: null, options: {}, log: (level, message, fields) => logged.push({ level, message, fields }) });
  session.onRequestPaused = async () => { throw new Error('broken\nsecond line'); };
  const sent = [];
  const tab = { cdp: { send: async (method, params) => { sent.push([method, params]); } } };
  await session.settlePausedRequest(tab, { requestId: 'r1', request: { url: 'https://example.com/' } });
  await session.settlePausedRequest(tab, { requestId: 'r2', request: { url: 'https://example.com/a.bin' }, responseStatusCode: 200, responseHeaders: [] });
  assert.deepEqual(sent, [['Fetch.failRequest', { requestId: 'r1', errorReason: 'BlockedByClient' }], ['Fetch.continueRequest', { requestId: 'r2' }]]);
  assert.deepEqual(logged.map(entry => [entry.level, entry.message, entry.fields.stage, entry.fields.error]), [['warn', 'paused request not handled', 'request', 'broken'], ['warn', 'paused request not handled', 'response', 'broken']]);

  // a CDP layer that is gone: settled quietly
  const goneTab = { cdp: { send: async () => { throw new Error('Target closed'); } } };
  await session.settlePausedRequest(goneTab, { requestId: 'r3', request: { url: 'https://example.com/' } });
});
