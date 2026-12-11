// Unit tests of the page capture's pure parts and the capture store, and of the streaming fetch against a local
// server (the guard is given a lookup that calls the server public). `npm test`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import http from 'node:http';
import {
  decodeDataUrl, expandParts, fileNameOfUrl, isContentImage, mergeCandidates, normalizeFileUrl, pickLargestCandidate,
  screenshotPartClips,
} from '../lib/analysis/capture-select.mjs';
import { CaptureStore, FILES_PACKET_BYTES } from '../lib/session/capture-store.mjs';

test('the largest srcset candidate wins: width over density, the src without srcset', () => {
  assert.equal(pickLargestCandidate('https://a.test/480.jpg 480w, https://a.test/1600.jpg 1600w, https://a.test/960.jpg 960w', 'https://a.test/480.jpg'), 'https://a.test/1600.jpg');
  assert.equal(pickLargestCandidate('https://a.test/1x.png 1x, https://a.test/3x.png 3x, https://a.test/2x.png 2x', null), 'https://a.test/3x.png');
  assert.equal(pickLargestCandidate('https://a.test/small.png 2x, https://a.test/wide.png 300w', null), 'https://a.test/wide.png');
  assert.equal(pickLargestCandidate('', 'https://a.test/src.png'), 'https://a.test/src.png');
  assert.equal(pickLargestCandidate(null, null), null);
});

test('content pictures need a rendered shorter edge of 64 px: a logo strip is none, a gallery thumbnail is one', () => {
  assert.equal(isContentImage(180, 48), false);
  assert.equal(isContentImage(80, 80), true);
  assert.equal(isContentImage(64, 1000), true);
  assert.equal(isContentImage(0, 0), false);
});

test('parts: all means every part plus scripts and other files', () => {
  assert.deepEqual(expandParts(['text', 'images']), { text: true, html: false, images: true, screenshots: false, logo: false, stylesheets: false, fonts: false, media: false, scripts: false, other: false });
  assert.equal(Object.values(expandParts(['all'])).every(Boolean), true);
});

test('one entry per URL: the strongest role, every use, the first alt text, fragments dropped', () => {
  const merged = mergeCandidates([
    { url: 'https://a.test/x.jpg#top', role: 'socialPreview', usedAs: 'og:image' },
    { url: 'https://a.test/x.jpg', role: 'image', usedAs: 'img', renderedWidth: 300, renderedHeight: 200, alt: null },
    { url: 'https://a.test/x.jpg', role: 'background', usedAs: 'background', renderedWidth: 900, renderedHeight: 300, alt: 'Rad' },
    { url: 'javascript:alert(1)', role: 'image' },
    { url: 'https://a.test/y.png', role: 'icon', usedAs: 'icon' },
  ]);
  assert.equal(merged.length, 2);
  assert.equal(merged[0].url, 'https://a.test/x.jpg');
  assert.equal(merged[0].role, 'image');
  assert.deepEqual(merged[0].usedAs, ['og:image', 'img', 'background']);
  assert.equal(merged[0].renderedWidth, 900);
  assert.equal(merged[0].alt, 'Rad');
  assert.equal(normalizeFileUrl('ftp://a.test/x'), null);
});

test('file names are safe and fall back for data and folder URLs', () => {
  assert.equal(fileNameOfUrl('https://a.test/assets/Größe Bild.JPG?x=1', 'image'), 'Grosse-Bild.JPG');
  assert.equal(fileNameOfUrl('https://a.test/', 'image'), 'image');
  assert.equal(fileNameOfUrl('data:image/png;base64,AAAA', 'icon'), 'icon');
  assert.equal(fileNameOfUrl('https://a.test/../../etc/passwd', 'x'), 'passwd');
});

test('screenshot parts of 2000 px cover the whole page', () => {
  assert.deepEqual(screenshotPartClips(4500), [{ y: 0, height: 2000 }, { y: 2000, height: 2000 }, { y: 4000, height: 500 }]);
  assert.deepEqual(screenshotPartClips(0), []);
});

test('data URLs decode as base64 and as text', () => {
  assert.equal(decodeDataUrl('data:image/png;base64,aGFsbG8=').bytes.toString(), 'hallo');
  assert.equal(decodeDataUrl('data:image/svg+xml;charset=utf-8,%3Csvg%3E').bytes.toString(), '<svg>');
  assert.equal(decodeDataUrl('data:image/svg+xml;charset=utf-8,%3Csvg%3E').mimeType, 'image/svg+xml');
  assert.equal(decodeDataUrl('not a data url'), null);
});

test('capture store: fixed size, packets of at most 8 MB with at least one file, a new capture replaces the last', () => {
  const store = new CaptureStore(20_000_000);
  const first = store.begin();
  assert.equal(store.hold('f1', Buffer.alloc(5_000_000, 1)).held, true);
  assert.equal(store.hold('f2', Buffer.alloc(5_000_000, 2)).held, true);
  assert.equal(store.hold('f3', Buffer.alloc(9_000_000, 3)).held, true);
  const tooMuch = store.hold('f4', Buffer.alloc(2_000_000, 4));
  assert.equal(tooMuch.held, false);
  assert.match(tooMuch.sha256, /^[0-9a-f]{64}$/);
  const packet = store.packet(first, ['f1', 'f2', 'f3', 'f4']);
  assert.deepEqual(packet.files.map(file => file.fileId), ['f1']);
  assert.deepEqual(packet.remaining, ['f2', 'f3']);
  assert.deepEqual(packet.missing, ['f4']);
  assert.ok(packet.files[0].size <= FILES_PACKET_BYTES);
  assert.deepEqual(store.packet(first, ['f3']).files.map(file => file.fileId), ['f3'], 'a file over the packet size goes alone');
  const second = store.begin();
  assert.notEqual(second, first);
  assert.equal(store.packet(first, ['f1']).reason, 'CAPTURE_GONE');
  assert.equal(store.heldBytes, 0);
});

test('streaming fetch: the whole file, the rest from an offset (Range or skipped), redirects into private addresses refused', async () => {
  const { guardedStream } = await import('../lib/fetch.mjs');
  const { AddressGuard } = await import('../lib/guard.mjs');
  const body = Buffer.from(Array.from({ length: 300_000 }, (_, index) => index % 251));
  const server = http.createServer((request, response) => {
    if (request.url === '/to-private') {
      response.writeHead(302, { Location: 'http://169.254.169.254/latest/meta-data/' });
      response.end();
      return;
    }
    const range = request.url === '/ranged' ? String(request.headers.range ?? '').match(/^bytes=(\d+)-$/) : null;
    if (range) {
      const start = Number(range[1]);
      response.writeHead(206, { 'Content-Type': 'video/mp4', 'Content-Range': `bytes ${start}-${body.length - 1}/${body.length}`, 'Content-Length': body.length - start });
      response.end(body.subarray(start));
      return;
    }
    response.writeHead(200, { 'Content-Type': 'video/mp4', 'Content-Length': body.length });
    response.end(body);
  });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  const port = server.address().port;
  // the guard judges files.example public; the connect of the test goes to the local server
  const guard = new AddressGuard(async host => [{ address: host === 'files.example' ? '93.184.215.14' : '169.254.169.254', family: 4 }], { allowedPorts: null });
  const lookup = (hostname, options, callback) => (options.all ? callback(null, [{ address: '127.0.0.1', family: 4 }]) : callback(null, '127.0.0.1', 4));
  const read = async answer => {
    const chunks = [];
    for await (const chunk of answer.stream) chunks.push(chunk);
    return Buffer.concat(chunks);
  };
  try {
    const whole = await guardedStream(`http://files.example:${port}/plain`, { guard, lookup });
    assert.equal(whole.reason, 'OK');
    assert.equal(whole.totalSize, body.length);
    assert.deepEqual(await read(whole), body);
    const ranged = await guardedStream(`http://files.example:${port}/ranged`, { guard, lookup, offset: 100_000 });
    assert.equal(ranged.statusCode, 206);
    assert.equal(ranged.totalSize, body.length);
    assert.deepEqual(await read(ranged), body.subarray(100_000));
    const skipped = await guardedStream(`http://files.example:${port}/plain`, { guard, lookup, offset: 100_000 });
    assert.equal(skipped.statusCode, 200);
    assert.deepEqual(await read(skipped), body.subarray(100_000), 'a server without ranges: the first bytes are skipped');
    assert.equal((await guardedStream(`http://files.example:${port}/to-private`, { guard, lookup })).reason, 'BLOCKED');
    assert.equal((await guardedStream('http://169.254.169.254/latest/meta-data/', { guard, lookup })).reason, 'BLOCKED');
  } finally {
    server.close();
  }
});

test('plain fetch (assets, logo): every redirect hop passes the guard; a hop into a private address is refused before it is asked', async () => {
  const { guardedFetch } = await import('../lib/fetch.mjs');
  const { AddressGuard } = await import('../lib/guard.mjs');
  const asked = [];
  const server = http.createServer((request, response) => {
    asked.push(`${request.headers.host?.split(':')[0]}${request.url}`);
    if (request.url === '/logo-moved') {
      response.writeHead(301, { Location: `http://cdn.example:${server.address().port}/logo.png` });
      response.end();
      return;
    }
    if (request.url === '/logo-internal') {
      response.writeHead(302, { Location: `http://metadata.internal.example:${server.address().port}/secret` });
      response.end();
      return;
    }
    response.writeHead(200, { 'Content-Type': 'image/png' });
    response.end(Buffer.from('png-bytes'));
  });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  const port = server.address().port;
  // files.example and cdn.example are public; metadata.internal.example answers a private address
  const guard = new AddressGuard(async host => [{ address: host === 'metadata.internal.example' ? '10.0.0.7' : '93.184.215.14', family: 4 }], { allowedPorts: null });
  const lookup = (hostname, options, callback) => (options.all ? callback(null, [{ address: '127.0.0.1', family: 4 }]) : callback(null, '127.0.0.1', 4));
  try {
    const moved = await guardedFetch(`http://files.example:${port}/logo-moved`, { guard, lookup });
    assert.equal(moved.reason, 'OK');
    assert.equal(moved.finalUrl, `http://cdn.example:${port}/logo.png`);
    const internal = await guardedFetch(`http://files.example:${port}/logo-internal`, { guard, lookup });
    assert.equal(internal.reason, 'BLOCKED');
    assert.equal(internal.finalUrl, `http://metadata.internal.example:${port}/secret`);
    assert.deepEqual(asked.filter(entry => entry.startsWith('metadata.internal.example')), [], 'the private hop was never asked');
  } finally {
    server.close();
  }
});


test('a fetch with a Referer computes it again on every redirect hop as Chrome does: the full page on its origin, the origin elsewhere, none on a downgrade', async () => {
  const { guardedFetch, guardedStream, headersForHop } = await import('../lib/fetch.mjs');
  const { AddressGuard } = await import('../lib/guard.mjs');
  const referers = [];
  const server = http.createServer((request, response) => {
    referers.push([`${request.headers.host?.split(':')[0]}${request.url}`, request.headers.referer ?? null]);
    if (request.url === '/report-moved') {
      response.writeHead(302, { Location: `http://cdn.example:${server.address().port}/report.pdf` });
      response.end();
      return;
    }
    response.writeHead(200, { 'Content-Type': 'application/pdf' });
    response.end(Buffer.from('%PDF-1.4'));
  });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  const port = server.address().port;
  const guard = new AddressGuard(async () => [{ address: '93.184.215.14', family: 4 }], { allowedPorts: null });
  const lookup = (hostname, options, callback) => (options.all ? callback(null, [{ address: '127.0.0.1', family: 4 }]) : callback(null, '127.0.0.1', 4));
  const page = `http://files.example:${port}/downloads/list?year=2026`;
  try {
    const fetched = await guardedFetch(`http://files.example:${port}/report-moved`, { guard, lookup, headers: { Referer: page } });
    assert.equal(fetched.reason, 'OK');
    const streamed = await guardedStream(`http://files.example:${port}/report-moved`, { guard, lookup, headers: { Referer: page } });
    assert.equal(streamed.reason, 'OK');
    streamed.stream.resume();
    assert.deepEqual(referers, [
      [`files.example/report-moved`, page],
      [`cdn.example/report.pdf`, `http://files.example:${port}/`],
      [`files.example/report-moved`, page],
      [`cdn.example/report.pdf`, `http://files.example:${port}/`],
    ], 'the redirect to another host gets the origin only, never the page address');
  } finally {
    server.close();
  }
  assert.deepEqual(headersForHop({ 'User-Agent': 'x', Referer: 'https://www.example.com/a?b=1' }, 'http://cdn.example.net/f.pdf'), { 'User-Agent': 'x' }, 'https to http: none');
  assert.deepEqual(headersForHop({ referer: 'https://www.example.com/a?b=1' }, 'https://www.example.com/f.pdf'), { Referer: 'https://www.example.com/a?b=1' });
  assert.deepEqual(headersForHop({ 'User-Agent': 'x' }, 'https://www.example.com/f.pdf'), { 'User-Agent': 'x' });
});
