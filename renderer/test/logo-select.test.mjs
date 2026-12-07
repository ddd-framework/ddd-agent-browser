import { test } from 'node:test';
import assert from 'node:assert/strict';
import { decideLogoOriginal, findDeclaredLogoCandidates, isUsableDeclaredLogo, MAX_ORIGINAL_LOGO_BYTES, readImageFacts } from '../lib/analysis/logo-select.mjs';
import { ANIMATED_ICON_GIF, gifWithFrames, jpegHeader, LARGE_LOGO_PNG, LOGO_PNG, solidPng, webpHeader } from './fixtures/logo-pictures.mjs';

test('readImageFacts: format, size and animation from the headers', () => {
  assert.deepEqual(readImageFacts(LOGO_PNG), { format: 'png', width: 160, height: 40, animated: false });
  assert.deepEqual(readImageFacts(solidPng(20, 10, [0, 0, 0], { animated: true })), { format: 'png', width: 20, height: 10, animated: true });
  assert.deepEqual(readImageFacts(ANIMATED_ICON_GIF), { format: 'gif', width: 48, height: 48, animated: true });
  assert.deepEqual(readImageFacts(gifWithFrames(1, { width: 300, height: 100 })), { format: 'gif', width: 300, height: 100, animated: false });
  assert.deepEqual(readImageFacts(jpegHeader(800, 200)), { format: 'jpeg', width: 800, height: 200, animated: false });
  assert.deepEqual(readImageFacts(webpHeader(640, 160)), { format: 'webp', width: 640, height: 160, animated: false });
  assert.equal(readImageFacts(webpHeader(64, 64, { animated: true })).animated, true);
  assert.equal(readImageFacts(Buffer.from('<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"></svg>')).format, 'svg');
  assert.equal(readImageFacts(Buffer.from('<!doctype html><html></html>')).format, null);
  assert.equal(readImageFacts(Buffer.alloc(2)).format, null);
});

const shown = { renderedWidth: 160, renderedHeight: 40, scale: 2 };

test('decideLogoOriginal: an animated GIF next to the logo is never kept as a second logo', () => {
  const decision = decideLogoOriginal({ imageFacts: readImageFacts(ANIMATED_ICON_GIF), byteLength: 865_000, drawnFromBytes: true, ...shown });
  assert.deepEqual(decision, { keep: false, reason: 'ANIMATED' });
});

test('decideLogoOriginal: the served file is kept only as a larger rendition of the drawn logo', () => {
  assert.deepEqual(decideLogoOriginal({ imageFacts: readImageFacts(LARGE_LOGO_PNG), byteLength: LARGE_LOGO_PNG.length, drawnFromBytes: true, ...shown }), { keep: true, reason: 'KEPT' });
  assert.equal(decideLogoOriginal({ imageFacts: readImageFacts(LOGO_PNG), byteLength: LOGO_PNG.length, drawnFromBytes: true, ...shown }).reason, 'NOT_LARGER');
  assert.equal(decideLogoOriginal({ imageFacts: readImageFacts(LARGE_LOGO_PNG), byteLength: LARGE_LOGO_PNG.length, drawnFromBytes: false, ...shown }).reason, 'NOT_DRAWN_FROM_BYTES');
  assert.equal(decideLogoOriginal({ imageFacts: readImageFacts(solidPng(640, 640, [0, 0, 0])), byteLength: 2000, drawnFromBytes: true, ...shown }).reason, 'OTHER_ASPECT_RATIO');
  assert.equal(decideLogoOriginal({ imageFacts: readImageFacts(LARGE_LOGO_PNG), byteLength: MAX_ORIGINAL_LOGO_BYTES + 1, drawnFromBytes: true, ...shown }).reason, 'TOO_LARGE');
  assert.equal(decideLogoOriginal({ imageFacts: readImageFacts(Buffer.from('<svg></svg>')), byteLength: 11, drawnFromBytes: true, ...shown }).reason, 'NOT_RASTER');
  assert.equal(decideLogoOriginal({ imageFacts: readImageFacts(LARGE_LOGO_PNG), byteLength: LARGE_LOGO_PNG.length, drawnFromBytes: true, renderedWidth: null, renderedHeight: null }).reason, 'UNKNOWN_SIZE');
});

test('findDeclaredLogoCandidates: schema.org, then og:logo, then the largest apple-touch-icon; http(s) only, no repeats', () => {
  const candidates = findDeclaredLogoCandidates({
    jsonLdLogo: 'https://www.example.com/brand/logo.svg',
    ogLogo: 'https://www.example.com/brand/logo.svg',
    icons: [
      { rel: 'icon', url: 'https://www.example.com/favicon.ico', sizes: null },
      { rel: 'apple-touch-icon', url: 'https://www.example.com/touch-120.png', sizes: '120x120' },
      { rel: 'apple-touch-icon', url: 'https://www.example.com/touch-180.png', sizes: '180x180' },
    ],
  });
  assert.deepEqual(candidates, [
    { source: 'schema.org', url: 'https://www.example.com/brand/logo.svg' },
    { source: 'apple-touch-icon', url: 'https://www.example.com/touch-180.png' },
  ]);
  assert.deepEqual(findDeclaredLogoCandidates({ jsonLdLogo: 'data:image/png;base64,AAAA', icons: [] }), []);
});

test('isUsableDeclaredLogo: an SVG or a still raster picture within the cap', () => {
  assert.equal(isUsableDeclaredLogo(readImageFacts(LOGO_PNG), LOGO_PNG.length), true);
  assert.equal(isUsableDeclaredLogo(readImageFacts(Buffer.from('<svg xmlns="http://www.w3.org/2000/svg"/>')), 40), true);
  assert.equal(isUsableDeclaredLogo(readImageFacts(ANIMATED_ICON_GIF), ANIMATED_ICON_GIF.length), false);
  assert.equal(isUsableDeclaredLogo(readImageFacts(Buffer.from('<html></html>')), 13), false);
});
