// Unit tests of the picture list parts that need no browser: the candidates, the entries per place (ids `a5`, `a5#2`,
// clones), where a text comes from, the area one marked page picture covers, the viewports of a capture and the request
// validation. The browser part runs in test/local/pictures.local.test.mjs and the integration test.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { AssetRegistry } from '../lib/analysis/asset-list.mjs';
import {
  MAX_PICTURE_AREA_HEIGHT, assetIdOfOccurrence, buildPictureEntries, selectMarkArea, selectPictureCandidates,
} from '../lib/analysis/picture-context.mjs';
import { planViewports } from '../lib/analysis/marked-picture.mjs';
import { validateSessionRequest } from '../lib/session/requests.mjs';

const KEY = '0123456789abcdef.0123456789abcdef0123456789abcdef';
const box = (y, height = 300, x = 0) => ({ x, y, width: 240, height });

test('candidates: the asked kinds whose shorter shown side reaches minSize', () => {
  const assets = [
    { kind: 'image', url: 'https://x.de/a.jpg', width: 240, height: 300 },
    { kind: 'image', url: 'https://x.de/logo.png', width: 160, height: 40 },
    { kind: 'background', url: 'https://x.de/b.jpg', width: 800, height: 200 },
    { kind: 'svg', url: null, width: 100, height: 100 },
    { kind: 'icon', url: 'https://x.de/favicon.ico' },
  ];
  const selected = selectPictureCandidates(assets, { kinds: ['image', 'background'], minSize: 80 });
  assert.deepEqual(selected.candidates.map(asset => asset.url), ['https://x.de/a.jpg', 'https://x.de/b.jpg']);
  assert.equal(selected.belowMinSize, 1);
  assert.equal(selectPictureCandidates(assets, { kinds: ['image', 'background', 'svg'], minSize: 30 }).candidates.length, 4);
  const shownSmall = [{ kind: 'image', url: 'https://x.de/t.jpg', width: 40, height: 50, naturalWidth: 800, naturalHeight: 1000 }];
  assert.equal(selectPictureCandidates(shownSmall, { kinds: ['image'], minSize: 48 }).candidates.length, 1, 'the natural size counts as well');
});

test('entries: one per place in page order; the same file elsewhere is a5#2; clones are one entry with uses', () => {
  const registry = new AssetRegistry().forNavigation(1);
  const candidates = [
    { kind: 'image', url: 'https://x.de/p.png', selector: 's1', width: 240, height: 120 },
    { kind: 'image', url: 'https://x.de/p.png', selector: 's2', width: 240, height: 120 },
    { kind: 'image', url: 'https://x.de/g.png', selector: 's3', width: 240, height: 300 },
    { kind: 'image', url: 'https://x.de/g.png', selector: 's4', width: 240, height: 300 },
  ];
  const pictures = [
    { index: 0, box: box(100), cardBox: box(100), context: { heading: 'Ringschloss' }, via: 'card', weak: false, attributes: {}, layers: 1, offScreen: false },
    { index: 1, box: box(100, 300, 260), cardBox: box(100), context: { heading: 'Kettenschloss' }, via: 'card', weak: false, attributes: {}, layers: 1, offScreen: false },
    { index: 2, box: box(900, 300, 600), cardBox: box(900), context: { text: 'Gina' }, via: 'card', weak: false, attributes: {}, layers: 2, layerIndexes: [1], offScreen: true },
    { index: 3, box: box(900), cardBox: box(900), context: { text: 'Gina' }, via: 'card', weak: false, attributes: {}, layers: 1, offScreen: false },
  ];
  const entries = buildPictureEntries(candidates, pictures, new Map([['https://x.de/p.png', { mimeType: 'image/png', status: 200, size: 10 }]]), registry);
  assert.deepEqual(entries.map(entry => entry.id), ['a1', 'a1#2', 'a2']);
  assert.equal(entries[2].uses, 2);
  assert.equal(entries[2].offScreen, false, 'an on-screen copy gives the box');
  assert.equal(entries[2].selector, 's4');
  assert.equal(entries[0].buffered, true);
  assert.equal(entries[2].buffered, false);
  assert.equal(entries[1].via, 'card');
  assert.deepEqual(entries[2].layerIds, ['a1'], 'a stack names its other layers');
  assert.equal(assetIdOfOccurrence('a1#2'), 'a1');
  assert.equal(registry.entry('a1').url, 'https://x.de/p.png', 'the registry knows the file for a save');
});

test('mark area: cards joined until the area passes its height; off-screen pictures are listed, not marked', () => {
  const entry = (id, y, extra = {}) => ({ id, box: box(y), cardBox: { x: 0, y, width: 240, height: 380 }, offScreen: false, ...extra });
  const { marked, area } = selectMarkArea([entry('a1', 1000), entry('a2', 1000), entry('a3', 2000, { offScreen: true }), entry('a4', 4000), entry('a5', 9000)], { picture: 'page' });
  assert.deepEqual(marked.map(item => item.inPicture), [true, true, false, true, false]);
  assert.equal(area.fromY, 960);
  assert.equal(area.toY, 4000 + 380 + 40);
  const tall = selectMarkArea([entry('a1', 0, { box: { x: 0, y: 0, width: 240, height: 9000 }, cardBox: { x: 0, y: 0, width: 240, height: 9000 } })], { picture: 'page' });
  assert.equal(tall.area.toY - tall.area.fromY, MAX_PICTURE_AREA_HEIGHT, 'one picture taller than the area is cut');
  const sheet = selectMarkArea(Array.from({ length: 50 }, (_, index) => entry(`a${index + 1}`, index * 10, { offScreen: index === 0 })), { picture: 'sheet' });
  assert.equal(sheet.marked.filter(item => item.inPicture).length, 48);
  assert.equal(sheet.marked[0].inPicture, true, 'a sheet shows off-screen pictures');
  assert.equal(sheet.area, null);
  const crop = selectMarkArea(Array.from({ length: 14 }, (_, index) => entry(`a${index + 1}`, index * 10, { offScreen: index === 0 })), { picture: 'crop' });
  assert.equal(crop.marked.filter(item => item.inPicture).length, 12);
  assert.equal(crop.marked[0].inPicture, false, 'a crop needs the picture on the page');
});

test('viewports: each starts where the last ended; the last one stops at the page end', () => {
  assert.deepEqual(planViewports({ fromY: 100, toY: 2000, viewportHeight: 800, pageHeight: 5000 }), [100, 900, 1700]);
  assert.deepEqual(planViewports({ fromY: 4500, toY: 5000, viewportHeight: 800, pageHeight: 5000 }), [4200]);
  assert.deepEqual(planViewports({ fromY: 0, toY: 300, viewportHeight: 800, pageHeight: 300 }), [0]);
});

test('requests: pictures and markPictures are validated; saves take the id of a picture place', () => {
  const pictures = validateSessionRequest('pictures', { sessionKey: KEY });
  assert.deepEqual([pictures.kinds, pictures.minSize, pictures.ref], [['image', 'background'], 48, null]);
  assert.deepEqual(validateSessionRequest('pictures', { sessionKey: KEY, kinds: ['svg'], minSize: 0, ref: 'e4' }).kinds, ['svg']);
  assert.throws(() => validateSessionRequest('pictures', { sessionKey: KEY, kinds: ['icon'] }), /kinds/);
  assert.throws(() => validateSessionRequest('pictures', { sessionKey: KEY, minSize: 5000 }), /minSize/);
  const mark = validateSessionRequest('markPictures', { sessionKey: KEY, ids: ['a3', 'a3#2', 'a3'] });
  assert.deepEqual([mark.ids, mark.picture], [['a3', 'a3#2'], 'sheet']);
  assert.equal(validateSessionRequest('markPictures', { sessionKey: KEY, ids: ['a1'], picture: 'crop' }).picture, 'crop');
  assert.throws(() => validateSessionRequest('markPictures', { sessionKey: KEY, ids: [] }), /ids/);
  assert.throws(() => validateSessionRequest('markPictures', { sessionKey: KEY, ids: ['a1#x'] }), /ids/);
  assert.throws(() => validateSessionRequest('markPictures', { sessionKey: KEY, ids: ['a1'], picture: 'none' }), /picture/);
  assert.deepEqual(validateSessionRequest('saveAssets', { sessionKey: KEY, ids: ['a3#2'] }).ids, ['a3#2']);
  assert.deepEqual(validateSessionRequest('screenshot', { sessionKey: KEY, marks: ['a3#2', 'e5'] }).marks, ['a3#2', 'e5']);
  assert.equal(validateSessionRequest('screenshot', { sessionKey: KEY }).marks, null);
  assert.throws(() => validateSessionRequest('screenshot', { sessionKey: KEY, target: 'element', ref: 'e3', marks: ['a1'] }), /marks/);
  assert.throws(() => validateSessionRequest('screenshot', { sessionKey: KEY, marks: ['x'] }), /marks/);
});
