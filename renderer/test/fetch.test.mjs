// Unit tests of the guarded fetch: the connect order of a host with A and AAAA records, the fallback to the next
// checked address, the cause of a failure, the repeat with the renderer's own User-Agent after a cut connection, and
// the byte cap of the download stream. `npm test`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import http from 'node:http';
import https from 'node:https';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { AddressGuard, createPublicOnlyLookup, orderAddressesForConnect } from '../lib/guard.mjs';
import { RENDERER_USER_AGENT, formatCause, guardedFetch, guardedStream, isCertificateError, withUserAgent } from '../lib/fetch.mjs';

const CHROME_USER_AGENT = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36';
/** The codes a connect to an address without a listener (or without an IPv6 stack) fails with */
const UNREACHABLE_CODES = ['ECONNREFUSED', 'EADDRNOTAVAIL', 'ENETUNREACH', 'EHOSTUNREACH', 'EAFNOSUPPORT'];

/** The guard judges every fixture host public; the connect of the test goes where `addresses` say */
// the test servers listen on a free port: the port rule (80 / 443) is the guard's own test (units.test.mjs)
const publicGuard = () => new AddressGuard(async () => [{ address: '93.184.215.14', family: 4 }], { allowedPorts: null });
const lookupOf = addresses => (hostname, options, callback) => (options.all ? callback(null, addresses) : callback(null, addresses[0].address, addresses[0].family));
/** A host name per test: the kept-alive connections of the global agent never mix two tests */
let hostCounter = 0;
const nextHost = () => `files${++hostCounter}.example`;

const startServer = async handler => {
  const server = http.createServer(handler);
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  return { server, port: server.address().port };
};
const readAll = async stream => {
  const chunks = [];
  for await (const chunk of stream) chunks.push(chunk);
  return Buffer.concat(chunks);
};

test('connect order: every address of a host checked, IPv4 before IPv6, a private one refuses the host', async () => {
  assert.deepEqual(orderAddressesForConnect([
    { address: '2a01:4f9:c010::1', family: 6 }, { address: '93.184.215.14', family: 4 }, { address: '2a01:4f9:c010::2', family: 6 }, { address: '93.184.215.15', family: 4 },
  ]).map(entry => entry.address), ['93.184.215.14', '93.184.215.15', '2a01:4f9:c010::1', '2a01:4f9:c010::2']);
  const asked = [];
  const lookup = createPublicOnlyLookup(async (hostname, options) => {
    asked.push(options);
    if (hostname === 'mixed.example') return [{ address: '2a01:4f9:c010::1', family: 6 }, { address: '10.0.0.5', family: 4 }];
    return [{ address: '2a01:4f9:c010::1', family: 6 }, { address: '93.184.215.14', family: 4 }];
  });
  const all = await new Promise(resolve => lookup('dual.example', { all: true, hints: 32 }, (error, addresses) => resolve({ error, addresses })));
  assert.equal(all.error, null);
  assert.deepEqual(all.addresses.map(entry => entry.family), [4, 6], 'IPv4 first, IPv6 kept as the next candidate');
  assert.equal(asked[0].all, true, 'every address is resolved and checked');
  assert.equal(asked[0].hints, 32, 'the caller\'s hints stay');
  const single = await new Promise(resolve => lookup('dual.example', {}, (error, address, family) => resolve({ error, address, family })));
  assert.deepEqual([single.address, single.family], ['93.184.215.14', 4], 'one address asked: the IPv4 one');
  const mixed = await new Promise(resolve => lookup('mixed.example', { all: true }, error => resolve(error)));
  assert.equal(mixed.code, 'EBLOCKED');
});

test('a host with an unreachable IPv6 and a reachable IPv4 address is fetched over IPv4; one without a reachable address names the cause', async () => {
  const { server, port } = await startServer((request, response) => {
    response.writeHead(200, { 'Content-Type': 'application/pdf' });
    response.end('%PDF-1.4');
  });
  try {
    // the resolver's order: IPv6 first (the pod has no IPv6 route; here ::1 has no listener on the port)
    const dualStack = lookupOf([{ address: '::1', family: 6 }, { address: '127.0.0.1', family: 4 }]);
    const fetched = await guardedFetch(`http://${nextHost()}:${port}/report.pdf`, { guard: publicGuard(), lookup: dualStack });
    assert.equal(fetched.reason, 'OK');
    assert.equal(String(fetched.body), '%PDF-1.4');
    const streamed = await guardedStream(`http://${nextHost()}:${port}/report.pdf`, { guard: publicGuard(), lookup: dualStack });
    assert.equal(streamed.reason, 'OK');
    assert.equal(String(await readAll(streamed.stream)), '%PDF-1.4');

    const ipv6Only = await guardedFetch(`http://${nextHost()}:${port}/report.pdf`, { guard: publicGuard(), lookup: lookupOf([{ address: '::1', family: 6 }]) });
    assert.equal(ipv6Only.reason, 'FETCH_FAILED');
    assert.equal(ipv6Only.cause.phase, 'connect');
    assert.ok(UNREACHABLE_CODES.includes(ipv6Only.cause.code), ipv6Only.cause.code);
    assert.equal(ipv6Only.cause.family, 'IPv6');
    assert.equal(ipv6Only.cause.address, '::1');
    assert.match(formatCause(ipv6Only.cause), /^connect [A-Z]+ IPv6 \[::1\]$/);
  } finally {
    server.close();
  }
  // nothing listens on port 9 of either address: every candidate tried, the last one named
  const nowhere = await guardedStream(`http://${nextHost()}:9/report.pdf`, { guard: publicGuard(), lookup: lookupOf([{ address: '::1', family: 6 }, { address: '127.0.0.1', family: 4 }]) });
  assert.equal(nowhere.reason, 'FETCH_FAILED');
  assert.equal(nowhere.cause.phase, 'connect');
  assert.ok(UNREACHABLE_CODES.includes(nowhere.cause.code), nowhere.cause.code);
});

test('a server that cuts the connection after a browser User-Agent gets the request once more under the renderer\'s own name; no User-Agent sends that name', async () => {
  const userAgents = [];
  const { server, port } = await startServer((request, response) => {
    userAgents.push(request.headers['user-agent'] ?? null);
    if (request.headers['user-agent'] !== RENDERER_USER_AGENT) {
      request.socket.destroy();
      return;
    }
    response.writeHead(200, { 'Content-Type': 'application/octet-stream', 'Content-Length': 4 });
    response.end('data');
  });
  const lookup = lookupOf([{ address: '127.0.0.1', family: 4 }]);
  try {
    const fetched = await guardedFetch(`http://${nextHost()}:${port}/file.bin`, { guard: publicGuard(), lookup, headers: { 'User-Agent': CHROME_USER_AGENT } });
    assert.equal(fetched.reason, 'OK');
    assert.equal(fetched.userAgentRepeated, true);
    assert.deepEqual(userAgents, [CHROME_USER_AGENT, RENDERER_USER_AGENT]);
    userAgents.length = 0;
    const streamed = await guardedStream(`http://${nextHost()}:${port}/file.bin`, { guard: publicGuard(), lookup });
    assert.equal(streamed.reason, 'OK');
    assert.equal(String(await readAll(streamed.stream)), 'data');
    assert.deepEqual(userAgents, [RENDERER_USER_AGENT], 'without a User-Agent the renderer names itself, no repeat');
  } finally {
    server.close();
  }
  assert.deepEqual(withUserAgent({ 'user-agent': '' }), { 'User-Agent': RENDERER_USER_AGENT }, 'an empty one counts as none');
  assert.deepEqual(withUserAgent({ 'user-agent': 'x', Accept: '*/*' }), { 'User-Agent': 'x', Accept: '*/*' });
});

test('a server that cuts every request: FETCH_FAILED in the http phase after one repeat', async () => {
  let requests = 0;
  const { server, port } = await startServer(request => {
    requests++;
    request.socket.destroy();
  });
  try {
    const fetched = await guardedFetch(`http://${nextHost()}:${port}/file.bin`, { guard: publicGuard(), lookup: lookupOf([{ address: '127.0.0.1', family: 4 }]), headers: { 'User-Agent': CHROME_USER_AGENT } });
    assert.equal(fetched.reason, 'FETCH_FAILED');
    assert.equal(fetched.cause.phase, 'http');
    assert.equal(fetched.cause.code, 'ECONNRESET');
    assert.equal(fetched.cause.address, '127.0.0.1');
    assert.equal(fetched.cause.family, 'IPv4');
    assert.equal(requests, 2, 'one repeat, never more');
  } finally {
    server.close();
  }
});

test('download stream cap: an announced size over the cap is refused before the body, a stream without a size stops at the cap, a file under the cap streams whole', async () => {
  const sent = { announced: 0 };
  const body = Buffer.alloc(300_000, 7);
  const { server, port } = await startServer((request, response) => {
    if (request.url === '/announced') {
      response.writeHead(200, { 'Content-Type': 'application/octet-stream', 'Content-Length': 100 * 1024 * 1024 });
      // the first part only: a client that reads the body would wait for the rest
      response.write(Buffer.alloc(64 * 1024), () => { sent.announced += 64 * 1024; });
      return;
    }
    if (request.url === '/ranged') {
      const start = Number(String(request.headers.range ?? '').match(/^bytes=(\d+)-$/)?.[1] ?? 0);
      response.writeHead(206, { 'Content-Range': `bytes ${start}-${body.length - 1}/${body.length}`, 'Content-Length': body.length - start });
      response.end(body.subarray(start));
      return;
    }
    if (request.url === '/chunked') {
      // no Content-Length: chunked, more than the cap
      response.writeHead(200, { 'Content-Type': 'application/octet-stream' });
      let left = 20;
      const writeMore = () => {
        while (left > 0 && !response.destroyed) {
          left--;
          if (!response.write(body.subarray(0, 50_000))) return response.once('drain', writeMore);
        }
        if (!response.destroyed) response.end();
      };
      writeMore();
      return;
    }
    response.writeHead(200, { 'Content-Type': 'application/octet-stream', 'Content-Length': body.length });
    response.end(body);
  });
  const guard = publicGuard();
  const lookup = lookupOf([{ address: '127.0.0.1', family: 4 }]);
  try {
    const announced = await guardedStream(`http://${nextHost()}:${port}/announced`, { guard, lookup, maxBytes: 1_000_000 });
    assert.equal(announced.reason, 'TOO_LARGE');
    assert.equal(announced.totalSize, 100 * 1024 * 1024);
    assert.equal(announced.maxBytes, 1_000_000);
    assert.equal(announced.stream, undefined, 'no body handed on');

    const chunked = await guardedStream(`http://${nextHost()}:${port}/chunked`, { guard, lookup, maxBytes: 120_000 });
    assert.equal(chunked.reason, 'OK');
    assert.equal(chunked.totalSize, null);
    const delivered = await readAll(chunked.stream);
    assert.equal(delivered.length, 120_000, 'the bytes up to the cap, not one more');
    assert.equal(chunked.isOverCap(), true);

    const under = await guardedStream(`http://${nextHost()}:${port}/whole`, { guard, lookup, maxBytes: body.length });
    assert.equal(under.reason, 'OK');
    assert.deepEqual(await readAll(under.stream), body);
    assert.equal(under.isOverCap(), false, 'a file exactly at the cap is whole');

    const chunkedUnder = await guardedStream(`http://${nextHost()}:${port}/chunked`, { guard, lookup, maxBytes: 1_000_000 });
    assert.equal((await readAll(chunkedUnder.stream)).length, 1_000_000);
    assert.equal(chunkedUnder.isOverCap(), false);

    const rangedOver = await guardedStream(`http://${nextHost()}:${port}/ranged`, { guard, lookup, offset: 100_000, maxBytes: 200_000 });
    assert.equal(rangedOver.reason, 'TOO_LARGE', 'the total of the Content-Range counts, not the rest');
    assert.equal(rangedOver.totalSize, body.length);
    assert.equal((await guardedStream(`http://${nextHost()}:${port}/ranged`, { guard, lookup, offset: 300_001, maxBytes: 300_000 })).reason, 'TOO_LARGE', 'an offset past the cap');
  } finally {
    server.closeAllConnections();
    server.close();
  }
});

/** A self-signed certificate for 127.0.0.1, made with openssl for the test; null where openssl is missing */
const makeSelfSignedCertificate = () => {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'renderer-tls-'));
  try {
    execFileSync('openssl', ['req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1', '-subj', '/CN=127.0.0.1',
      '-keyout', path.join(directory, 'key.pem'), '-out', path.join(directory, 'cert.pem')], { stdio: 'ignore' });
    return { key: fs.readFileSync(path.join(directory, 'key.pem')), cert: fs.readFileSync(path.join(directory, 'cert.pem')) };
  } catch {
    return null;
  } finally {
    fs.rmSync(directory, { recursive: true, force: true });
  }
};

test('a server whose certificate does not verify is refused TLS_INVALID with its cause, by the fetch and the stream', async t => {
  const certificate = makeSelfSignedCertificate();
  if (certificate === null) {
    t.skip('openssl is not available');
    return;
  }
  let requests = 0;
  const server = https.createServer(certificate, (request, response) => { requests++; response.end('secret'); });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  const { port } = server.address();
  try {
    const fetched = await guardedFetch(`https://${nextHost()}:${port}/file.bin`, { guard: publicGuard(), lookup: lookupOf([{ address: '127.0.0.1', family: 4 }]) });
    assert.equal(fetched.reason, 'TLS_INVALID');
    assert.equal(fetched.body, undefined, 'no byte of the body');
    assert.equal(fetched.cause.phase, 'tls');
    assert.ok(isCertificateError({ code: fetched.cause.code }), `a certificate code: ${fetched.cause.code}`);
    const streamed = await guardedStream(`https://${nextHost()}:${port}/file.bin`, { guard: publicGuard(), lookup: lookupOf([{ address: '127.0.0.1', family: 4 }]) });
    assert.equal(streamed.reason, 'TLS_INVALID');
    assert.equal(streamed.stream, undefined);
    assert.equal(requests, 0, 'the request never reached the server');
  } finally {
    server.close();
  }
});

test('certificate errors are recognised by their code; other errors are not', () => {
  for (const code of ['CERT_HAS_EXPIRED', 'DEPTH_ZERO_SELF_SIGNED_CERT', 'UNABLE_TO_VERIFY_LEAF_SIGNATURE', 'ERR_TLS_CERT_ALTNAME_INVALID', 'SELF_SIGNED_CERT_IN_CHAIN']) {
    assert.equal(isCertificateError({ code }), true, code);
  }
  for (const code of ['ECONNRESET', 'ETIMEDOUT', 'EPROTO', undefined]) {
    assert.equal(isCertificateError({ code }), false, String(code));
  }
});
